<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Maintains a user's identities from a central directory on each login.
 */
class identity_from_directory extends rcube_plugin
{
    public $task = 'login';

    private $rc;
    private $ldap;
    private $search_fields = [];
    private $debug = false;


    /**
     * Plugin initialization. API hooks binding.
     */
    public function init()
    {
        $this->rc = rcmail::get_instance();

        // Triggered after a user successfully logged in
        // https://github.com/roundcube/roundcubemail/wiki/Plugin-Hooks#login_after
        // This plugin is using it to update / edit existing identities
        $this->add_hook('login_after', [$this, 'login_after']);
    }


    /**
     * 'login_after' hook handler, used to create or update the user identities
     */
    public function login_after($args)
    {
        $this->load_config('config.inc.php.dist'); // load the plugin's distribution config file as default
        $this->load_config(); // merge with local configuration file (which can overwrite any settings)
        if ($this->ldap) {
            return $args;
        }
        $this->debug = (bool) $this->rc->config->get('identity_from_directory_debug');

        $entry = $this->read_directory_entry();
        if ($entry === null) {
            return $args;
        }

        $handle_proxyaddresses = (bool) $this->rc->config->get('identity_from_directory_handle_proxyaddresses');
        $user_data = self::user_data($entry, $handle_proxyaddresses);
        if ($user_data['email'] === '') {
            $this->debug_log('The record for ' . $this->rc->user->data['username'] . ' has no email address in the field '
                . 'mapped as \'email\'; identities stay unchanged.');
            return $args;
        }

        [$addresses, $skipped] = self::collect_addresses($entry, $user_data['email'], $handle_proxyaddresses,
            (string) $this->rc->config->get('identity_from_directory_exclude_alias_regex'));
        foreach ($skipped as $message) {
            $this->debug_log($message);
        }

        $signature_settings = $this->signature_settings();
        $identities_existing = $this->rc->user->list_emails(); // list of all user emails (from identities), array with identity_id, name and email address
        $managed_identity_ids = [];
        foreach ($addresses as $email) {
            $identity_id = $this->save_identity($email, $user_data['email'] === $email, $user_data,
                $identities_existing, $signature_settings);
            if ($identity_id !== null) {
                $managed_identity_ids[] = $identity_id;
            }
        }

        $this->delete_unmanaged_identities($identities_existing, $managed_identity_ids);

        return $args;
    }


    /**
     * Search the directory for the user's entry.
     *
     * @return array|null The only matching record as returned by rcube_ldap;
     *                    null without a connection or without exactly one match.
     */
    private function read_directory_entry()
    {
        if (!$this->init_ldap(['mail_host' => $this->rc->user->data['mail_host']])) {
            return null;
        }

        // Search in the field names $this->init_ldap() resolved from the plugin's
        // $config['identity_from_directory_ldap']['search_fields'], not in '*': Roundcube
        // 1.6.6 and later read the 'search_fields' connection property as field names,
        // older versions as directory attributes. Explicit field names get mapped to the
        // fieldmap's attributes by every version.
        $results = $this->ldap->search($this->search_fields, $this->rc->user->data['username'], true);
        $count = count($results->records);
        if ($count === 1) {
            if ($this->debug) {
                $this->debug_log('Found a record for ' . $this->rc->user->data['username'] . ': '
                    . print_r($results->records[0], true));
            }
            return $results->records[0];
        }

        if ($count > 1) {
            $this->debug_log('Searching for ' . $this->rc->user->data['username']
                . ' returned more than one result; all were ignored as unambiguous assignment is not possible.');
        } else {
            $this->debug_log('Searching for ' . $this->rc->user->data['username'] . ' in ' . implode(', ', $this->search_fields)
                . ' returned no result; check base_dn, filter, search_fields and fieldmap.');
        }
        return null;
    }


    /**
     * Collect the data of a directory record for the identities and the
     * signature placeholders.
     *
     * 'name' and 'email' hold the first value of their field, the main
     * address in its Unicode form. The other fields keep their value as
     * returned by rcube_ldap, except the email fields, proxyAddresses when
     * handled as addresses, and internal keys such as _raw_attrib.
     *
     * @param array $record Directory record as returned by rcube_ldap.
     * @param bool $handle_proxyaddresses Whether proxyAddresses holds addresses.
     * @return array User data by field name.
     */
    public static function user_data($record, $handle_proxyaddresses)
    {
        $user_data = [
            'name' => self::first_value($record, 'name'),
            'email' => rcube_utils::idn_to_utf8(trim(self::first_value($record, 'email'))), // main address; IDN domains (no Punycode/ACE)
        ];
        foreach ($record as $key => $value) {
            $key = (string) $key;
            if (preg_match('/^email($|:)/i', $key)
                || ($handle_proxyaddresses && preg_match('/^proxyaddresses($|:)/i', $key))
                || strpos($key, '_') === 0
                || array_key_exists($key, $user_data)) {
                continue;
            }
            $user_data[$key] = $value;
        }
        return $user_data;
    }


    /**
     * Collect the addresses of a directory record.
     *
     * The main address comes first, then the further values of the email
     * fields (such as 'email:other') and, with $handle_proxyaddresses, the
     * smtp entries of proxyAddresses, in the order of the record. Each
     * address appears once, compared case-insensitively and with IDN domains
     * in Unicode; values without '@' or matching $exclude_alias_regex are
     * left out.
     *
     * @param array $record Directory record as returned by rcube_ldap.
     * @param string $main_email Main address (Unicode form).
     * @param bool $handle_proxyaddresses Whether proxyAddresses holds addresses.
     * @param string $exclude_alias_regex Regular expression for addresses to leave out, '' for none.
     * @return array List of addresses (Unicode form) and list of debug
     *               messages about left-out values.
     */
    public static function collect_addresses($record, $main_email, $handle_proxyaddresses, $exclude_alias_regex)
    {
        $addresses = [$main_email];
        $messages = [];
        foreach ($record as $key => $value) {
            $key = (string) $key;
            if (preg_match('/^email($|:)/i', $key)) {
                $candidates = [];
                foreach ((array) $value as $alias) {
                    $candidates[] = rcube_utils::idn_to_utf8(trim($alias));
                }
            } elseif ($handle_proxyaddresses && preg_match('/^proxyaddresses($|:)/i', $key)) {
                // rcube_ldap returns a string for one value and an array for several
                [$candidates, $ignored] = self::proxy_addresses($value);
                if (!empty($ignored)) {
                    $messages[] = 'Ignored proxyAddresses entries of a type other than smtp: ' . implode(', ', $ignored);
                }
                $candidates = array_map(['rcube_utils', 'idn_to_utf8'], $candidates);
            } else {
                continue;
            }

            foreach ($candidates as $alias) {
                if (empty($alias) || self::email_in_array($alias, $addresses)) {
                    continue;
                }
                if (strpos($alias, '@') === false || (!empty($exclude_alias_regex) && preg_match($exclude_alias_regex, $alias))) {
                    $messages[] = 'Excluded ' . $alias . ' from handling as it is an invalid email address or matching "'
                        . $exclude_alias_regex . '" (identity_from_directory_exclude_alias_regex).';
                    continue;
                }
                $addresses[] = $alias;
            }
        }
        return [$addresses, $messages];
    }


    /**
     * Read the signature settings.
     *
     * @return array Mode ('always', 'if_empty' or 'never'), template, format,
     *               washing, fallback values and the field names usable as
     *               placeholders.
     */
    private function signature_settings()
    {
        $mode = self::signature_mode(
            $this->rc->config->get('identity_from_directory_signature_mode'),
            $this->rc->config->get('identity_from_directory_update_signatures'));
        if ($mode === null) {
            $this->debug_log('Unknown value ' . var_export($this->rc->config->get('identity_from_directory_signature_mode'), true)
                . ' of identity_from_directory_signature_mode; signatures stay untouched.');
            $mode = 'never';
        }
        $use_html = (bool) $this->rc->config->get('identity_from_directory_use_html_signature');
        $ldap_config = (array) $this->rc->config->get('identity_from_directory_ldap');
        return [
            'mode' => $mode,
            'html' => $use_html,
            'wash' => (bool) $this->rc->config->get('identity_from_directory_wash_html_signature'),
            'template' => (string) $this->rc->config->get($use_html
                ? 'identity_from_directory_signature_template_html'
                : 'identity_from_directory_signature_template_plaintext'),
            'fallback_values' => (array) $this->rc->config->get('identity_from_directory_fallback_values'),
            'field_names' => array_keys($ldap_config['fieldmap']),
        ];
    }


    /**
     * Create or update the identity of an address.
     *
     * @param string $email Address of the identity (Unicode form).
     * @param bool $is_standard Whether the identity is the default one.
     * @param array $user_data User data, see user_data().
     * @param array $identities_existing Identities of the user before this login, from rcube_user::list_emails().
     * @param array $signature_settings See signature_settings().
     * @return mixed ID of the saved identity, null if it could not be saved.
     */
    private function save_identity($email, $is_standard, $user_data, $identities_existing, $signature_settings)
    {
        $identity_id = self::find_identity_id($email, $identities_existing); // often called 'iid' in other parts of RC sources
        $identity_record = self::identity_record($this->rc->user->ID, $this->rc->user->data['username'],
            $email, $is_standard, $user_data);

        // the current signature matters only to 'if_empty'; list_emails() has just
        // returned the identity, so get_identity() finds it
        $current_signature = '';
        if ($signature_settings['mode'] === 'if_empty' && $identity_id !== 0) {
            $identity_current = $this->rc->user->get_identity($identity_id);
            $current_signature = is_array($identity_current) ? (string) ($identity_current['signature'] ?? '') : '';
        }
        if (self::should_write_signature($signature_settings['mode'], $identity_id === 0, $current_signature)) {
            $identity_record = array_merge($identity_record,
                $this->signature_fields($email, $user_data, $identity_record, $signature_settings));
        }

        $plugin = $this->rc->plugins->exec_hook($identity_id === 0 ? 'identity_create' : 'identity_update', [
            'id' => $identity_id,
            'record' => $identity_record,
        ]);

        if (!$plugin['abort'] && !empty($plugin['record']['email'])) {
            if ($identity_id === 0) {
                $identity_id = $this->rc->user->insert_identity($plugin['record']);
            } else {
                $this->rc->user->update_identity($identity_id, $plugin['record']);
            }
        }

        if (empty($identity_id)) {
            $this->debug_log('The identity for user \'' . $this->rc->user->data['username'] . '\' '
                . 'could not be saved' . (!empty($plugin['message']) ? ' ( ' . $plugin['message'] . ' ): ' : ': ')
                . print_r($identity_record, true));
            return null;
        }
        return $identity_id;
    }


    /**
     * Find the existing identity of an address.
     *
     * The comparison ignores differences in capitalization and Punycode, so
     * an identity gets updated even if its address is spelled differently.
     *
     * @param string $email Address to look for.
     * @param array $identities_existing Identities as returned by rcube_user::list_emails().
     * @return mixed ID of the first matching identity, 0 if there is none.
     */
    public static function find_identity_id($email, $identities_existing)
    {
        foreach ($identities_existing as $identity_existing) {
            if (self::email_in_array($identity_existing['email'], [$email])) {
                return $identity_existing['identity_id'];
            }
        }
        return 0;
    }


    /**
     * Build the identity record of an address, without signature.
     *
     * The name falls back to the username, the organization stays empty
     * without directory data.
     *
     * @see https://github.com/roundcube/roundcubemail/blob/master/program/actions/settings/identity_save.php for available keys
     *
     * @param mixed $user_id Roundcube user ID.
     * @param string $username Roundcube username.
     * @param string $email Address of the identity.
     * @param bool $is_standard Whether the identity is the default one (there can only be one).
     * @param array $user_data User data, see user_data().
     * @return array Identity record by column name.
     */
    public static function identity_record($user_id, $username, $email, $is_standard, $user_data)
    {
        return [
            'user_id' => $user_id,
            'standard' => $is_standard ? 1 : 0,
            'name' => (!empty($user_data['name']) ? $user_data['name'] : $username),
            'email' => $email,
            'organization' => (array_key_exists('organization', $user_data) ? $user_data['organization'] : ''),
        ];
    }


    /**
     * Render the signature of an identity from the template.
     *
     * Placeholders get the values from the directory or
     * $config['identity_from_directory_fallback_values'], see
     * replace_placeholders(). HTML signatures get washed unless disabled
     * (XSS protection).
     *
     * @param string $email Address of the identity.
     * @param array $user_data User data, see user_data().
     * @param array $identity_record Identity record, see identity_record().
     * @param array $signature_settings See signature_settings().
     * @return array The identity columns 'html_signature' and 'signature'.
     */
    private function signature_fields($email, $user_data, $identity_record, $signature_settings)
    {
        $signature = self::replace_placeholders($signature_settings['template'], $signature_settings['field_names'],
            $email, $user_data, $signature_settings['fallback_values'], $identity_record);
        if ($signature_settings['html'] && $signature_settings['wash']) {
            $signature = rcmail_action_settings_index::wash_html($signature);
        }
        return [
            'html_signature' => $signature_settings['html'] ? 1 : 0,
            'signature' => $signature,
        ];
    }


    /**
     * Delete the identities this login did not maintain.
     *
     * Only with $config['identity_from_directory_delete_unmanaged'] and only
     * when this login maintained at least one identity, so the cleanup never
     * removes the last identity of a user. That includes the first login:
     * Roundcube creates one identity from the username then, which may carry
     * an address the directory does not know. Addresses matching
     * $config['identity_from_directory_exclude_delete_unmanaged_regex'] stay.
     *
     * @param array $identities_existing Identities of the user before this login, from rcube_user::list_emails().
     * @param array $managed_identity_ids IDs of the identities this login maintained.
     */
    private function delete_unmanaged_identities($identities_existing, $managed_identity_ids)
    {
        if (!$this->rc->config->get('identity_from_directory_delete_unmanaged') || empty($managed_identity_ids)) {
            return;
        }
        $exclude_delete_unmanaged_regex = (string) $this->rc->config->get('identity_from_directory_exclude_delete_unmanaged_regex');
        // IDs come as strings or integers, depending on the database driver
        $managed_identity_ids = array_map('strval', $managed_identity_ids);

        foreach ($identities_existing as $identity_existing) {
            if (in_array((string) $identity_existing['identity_id'], $managed_identity_ids, true)) {
                continue;
            }

            if (!empty($exclude_delete_unmanaged_regex) && preg_match($exclude_delete_unmanaged_regex, $identity_existing['email'])) {
                $this->debug_log('Excluded identity ' . $identity_existing['identity_id'] . ' of user '
                    . $this->rc->user->data['username'] . ' from automatic deletion even '
                    . 'though it is not managed by this plugin; its email address '
                    . $identity_existing['email'] . ' is matching "' . $exclude_delete_unmanaged_regex
                    . '" (identity_from_directory_exclude_delete_unmanaged_regex).');
                continue;
            }

            $this->debug_log('Deleting identity ' . $identity_existing['identity_id'] . ' with email address '
                . $identity_existing['email'] . ' because it is not managed by this plugin.');
            if (!$this->rc->user->delete_identity($identity_existing['identity_id'])) {
                $this->debug_log('Could not delete identity ' . $identity_existing['identity_id']
                    . ' with email address ' . $identity_existing['email']);
            }
        }
    }


    /**
     * Write a message to the plugin's debug log, if enabled.
     *
     * @param string $message Message.
     */
    private function debug_log($message)
    {
        if ($this->debug) {
            rcube::write_log('identity_from_directory', $message);
        }
    }


    /**
     * Search for an email address in an array of email addresses. The search
     * ignores differences in capitalization or Punycode/ACE.
     *
     * RFC 5321 (Simple Mail Transfer Protocol) section 2.3.11 leaves it up
     * to the host if the "local-part" in "local-part@domain" is case-
     * insensitively. De-facto, it gets handled case-insensitive by most
     * systems out there and users are expecting that Foo@example.com ==
     * foo@example.com quite often. This function also acts like this.
     *
     * @param string $needle Value to seek.
     * @param array $haystack Array to seek in.
     * @return bool
     */
    public static function email_in_array($needle, $haystack)
    {
        $haystack_new = [];
        foreach($haystack as $key => $value) {
            $haystack_new[$key] = mb_strtolower(rcube_utils::idn_to_utf8(trim($value)), 'UTF-8');
        }
        return in_array(mb_strtolower(rcube_utils::idn_to_utf8(trim($needle)), 'UTF-8'), $haystack_new);
    }


    /**
     * Determine the signature mode.
     *
     * A missing or empty identity_from_directory_signature_mode leaves the
     * decision to the deprecated identity_from_directory_update_signatures:
     * true means 'always', false 'never'.
     *
     * @param mixed $mode Value of identity_from_directory_signature_mode.
     * @param mixed $update_signatures Value of identity_from_directory_update_signatures.
     * @return string|null 'always', 'if_empty' or 'never'; null for an unknown mode.
     */
    public static function signature_mode($mode, $update_signatures)
    {
        if ($mode === null || (is_string($mode) && trim($mode) === '')) {
            return $update_signatures ? 'always' : 'never';
        }
        if (!is_string($mode)) {
            return null;
        }
        $mode = strtolower(trim($mode));
        return in_array($mode, ['always', 'if_empty', 'never'], true) ? $mode : null;
    }


    /**
     * Decide whether a login writes the signature of an identity.
     *
     * 'always' writes it at every login, 'if_empty' only for a new identity
     * or one without signature (only whitespace counts as none), 'never'
     * not at all.
     *
     * @param string $mode Signature mode, see signature_mode().
     * @param bool $is_new Whether the login creates the identity.
     * @param string $current_signature Current signature of an existing identity.
     * @return bool
     */
    public static function should_write_signature($mode, $is_new, $current_signature)
    {
        if ($mode === 'always') {
            return true;
        }
        if ($mode === 'if_empty') {
            return $is_new || trim((string) $current_signature) === '';
        }
        return false;
    }


    /**
     * Replace the placeholders of a signature template.
     *
     * Each field name is available as %name% (raw value), %name_html% (HTML
     * entities encoded) and %name_url% (URL encoded). The value of 'email' is
     * the address of the identity, so each alias identity gets its own
     * address. Other values come from the directory data, then from the
     * fallback values, then from the identity record. Placeholders without a
     * value stay as written. The URL value of 'phone' and 'fax' keeps only
     * "+" and digits for tel: URLs, the one of 'email' has the domain in
     * Punycode for mailto: URLs.
     *
     * @param string $template Signature template.
     * @param array $field_names Field names (fieldmap keys).
     * @param string $email Address of the identity.
     * @param array $user_data Directory data of the user, by field name.
     * @param array $fallback_values Fallback values, by field name.
     * @param array $identity_record Identity record, by column name.
     * @return string Signature.
     */
    public static function replace_placeholders($template, $field_names, $email, $user_data, $fallback_values, $identity_record)
    {
        $signature = $template;
        foreach ($field_names as $placeholder) {
            $replace_raw = '';
            if ($placeholder === 'email') {
                // Use the correct email address (alias) of the corresponding identity for
                // the %email%, %email_html% and %email_url% placeholders instead of the
                // single mapped value returned by the directory (which should be stored in
                // $user_data['email']). Otherwise, the same single email address value would
                // be used for all of the user's identities (even the one of alias addresses).
                $replace_raw = (string) $email;
            } elseif (array_key_exists($placeholder, $user_data) && ((string) $user_data[$placeholder] !== '')) {
                $replace_raw = (string) $user_data[$placeholder];
            } elseif (array_key_exists($placeholder, $fallback_values) && ((string) $fallback_values[$placeholder] !== '')) {
                $replace_raw = (string) $fallback_values[$placeholder];
            } elseif (array_key_exists($placeholder, $identity_record) && ((string) $identity_record[$placeholder] !== '')) {
                $replace_raw = (string) $identity_record[$placeholder];
            } else {
                continue;
            }

            $replace_html = '';
            $replace_html = htmlspecialchars($replace_raw, \ENT_NOQUOTES, RCUBE_CHARSET);

            $replace_url = '';
            if ($placeholder === 'phone' || $placeholder === 'fax') {
                // strip some chars for "tel://" URL usage
                $replace_url = urlencode(preg_replace('/[^+0-9]+/', '', $replace_raw));
            } elseif ($placeholder === 'email') {
                // use Punycode/ACE for "mailto://" URL usage
                $replace_url = urlencode(rcube_utils::idn_to_ascii($replace_raw));
            } else {
                $replace_url = urlencode($replace_raw);
            }

            $signature = str_replace([ '%'. $placeholder . '%',
                                       '%'. $placeholder . '_html%',
                                       '%'. $placeholder . '_url%' ],
                                     [ $replace_raw,
                                       $replace_html,
                                       $replace_url ], $signature);
        }
        return $signature;
    }


    /**
     * Return the first value of a field of a directory record.
     *
     * rcube_ldap returns a string for a single value and an array for
     * several; a field without value is missing from the record.
     *
     * @param array $record Directory record as returned by rcube_ldap.
     * @param string $field Field name (fieldmap key).
     * @return string First value, or an empty string if there is none.
     */
    public static function first_value($record, $field)
    {
        if (!array_key_exists($field, $record)) {
            return '';
        }
        $value = $record[$field];
        if (is_array($value)) {
            $value = empty($value) ? '' : reset($value);
        }
        return (is_string($value) || is_int($value) || is_float($value)) ? (string) $value : '';
    }


    /**
     * Split proxyAddresses values into mail addresses and other entries.
     *
     * Active Directory stores one "type:address" per value. Only the type
     * smtp holds a mail address, in any case: "SMTP:" marks the primary and
     * "smtp:" a secondary address. Other types such as "SIP:", "X500:" or
     * "X400:", and values without a type, are no mail addresses.
     *
     * @param string|array $values One value or a list of values.
     * @return array List of the mail addresses (without the type) and list of
     *               the other, ignored values.
     */
    public static function proxy_addresses($values)
    {
        $addresses = [];
        $ignored = [];
        foreach ((array) $values as $value) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            if (preg_match('/^smtp:(.+)$/is', $value, $matches) && trim($matches[1]) !== '') {
                $addresses[] = trim($matches[1]);
            } else {
                $ignored[] = $value;
            }
        }
        return [$addresses, $ignored];
    }


    /**
     * Return the configured search fields as a list.
     *
     * One search field may be given as a string, as Roundcube's own LDAP
     * address book settings allow. Only a missing or empty setting selects
     * the default fields 'email' and 'username'.
     *
     * @param mixed $search_fields Value of the 'search_fields' setting, null if missing.
     * @return array List of search fields.
     */
    public static function configured_search_fields($search_fields)
    {
        if (is_string($search_fields)) {
            $search_fields = trim($search_fields) === '' ? [] : [trim($search_fields)];
        }
        if (!is_array($search_fields) || empty($search_fields)) {
            return ['email', 'username'];
        }
        return array_values($search_fields);
    }


    /**
     * Resolve search fields into field names (fieldmap keys without subtype).
     *
     * A search field may be a field name (e.g. 'email') or a directory
     * attribute the fieldmap maps (e.g. 'mail', case-insensitive), which
     * resolves to its field name. Roundcube 1.6.6 and later read the
     * 'search_fields' property as field names, older versions as directory
     * attributes, so configurations written for either keep working.
     *
     * @param array $search_fields Configured search fields.
     * @param array $fieldmap Field names (keys) and directory attributes (values).
     * @return array Field names and the search fields matching nothing.
     */
    public static function search_field_names($search_fields, $fieldmap)
    {
        $names = [];
        $unknown = [];
        foreach ((array) $search_fields as $search_field) {
            $name = null;
            foreach ($fieldmap as $key => $attribute) {
                if (explode(':', $key)[0] === $search_field) {
                    $name = $search_field;
                    break;
                }
            }
            if ($name === null) {
                foreach ($fieldmap as $key => $attribute) {
                    if (strcasecmp(explode(':', (string) $attribute)[0], $search_field) === 0) {
                        $name = explode(':', $key)[0];
                        break;
                    }
                }
            }
            if ($name === null) {
                $unknown[] = $search_field;
            } elseif (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        return [$names, $unknown];
    }


    /**
     * Initialize LDAP backend connection
     */
    private function init_ldap($args)
    {
        // check if connection is already initialized / nothing to do
        if ($this->ldap) {
            return $this->ldap->ready;
        }

        // Get config and set some fallback / default values; login_after() has
        // loaded it already. See this plugin's config.inc.php.dist for a detailed
        // description of the settings.
        $debug_ldap = (bool) $this->rc->config->get('ldap_debug');
        $mail_domain = (string) $this->rc->config->mail_domain($args['mail_host']);

        $ldap_config = (array) $this->rc->config->get('identity_from_directory_ldap');
        if (!array_key_exists('searchonly', $ldap_config)) {
            $ldap_config['searchonly'] = true;
        }
        $ldap_config['search_fields'] = self::configured_search_fields(
            array_key_exists('search_fields', $ldap_config) ? $ldap_config['search_fields'] : null);
        if (empty($ldap_config) ||
            empty($ldap_config['search_fields']) ||
            empty($ldap_config['fieldmap'])) {
            $this->debug_log('The plugin config seems to be invalid, please check $config[\'identity_from_directory_ldap\'].');
            return false;
        }
        if (!array_key_exists('name', $ldap_config['fieldmap']) ||
            !array_key_exists('email', $ldap_config['fieldmap']) ||
            !array_key_exists('organization', $ldap_config['fieldmap'])) {
            $this->debug_log('The plugin config seems to be invalid, please check $config[\'identity_from_directory_ldap\'][\'fieldmap\'].');
            return false;
        }

        // add mapping for the "proxyAddresses" attribute (which stores email aliases when using Active Directory)
        $ad_handle_proxyaddresses = $this->rc->config->get('identity_from_directory_handle_proxyaddresses');
        if ($ad_handle_proxyaddresses) {
            $ldap_config['fieldmap']['proxyaddresses'] = 'proxyAddresses';
        }

        // resolve the search fields into field names (fieldmap keys)
        [$this->search_fields, $unknown_search_fields] = self::search_field_names($ldap_config['search_fields'], $ldap_config['fieldmap']);
        if (!empty($unknown_search_fields)) {
            $this->debug_log('Ignoring search_fields without a fieldmap entry: ' . implode(', ', $unknown_search_fields)
                . '; please check $config[\'identity_from_directory_ldap\'].');
        }
        if (empty($this->search_fields)) {
            $this->debug_log('No usable search_fields, please check $config[\'identity_from_directory_ldap\'].');
            return false;
        }

        // connect to the directory
        $this->ldap = new identity_from_directory_ldap_backend($ldap_config, $debug_ldap, $mail_domain, $this->search_fields);
        return $this->ldap->ready;
    }
}


/**
 * Utilize Roundcube's dedicated model class to access an LDAP-like address directory
 *
 * @link https://github.com/roundcube/roundcubemail/blob/master/program/lib/Roundcube/rcube_ldap.php
 */
class identity_from_directory_ldap_backend extends rcube_ldap
{
    public function __construct($props, $debug, $mail_domain, $search)
    {
        parent::__construct($props, $debug, $mail_domain);
        $this->prop['search_fields'] = (array) $search;
    }
}
