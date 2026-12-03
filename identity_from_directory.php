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
        $debug_plugin = (bool) $this->rc->config->get('identity_from_directory_debug');

        // get user's data from directory and prepare it for further processing
        $user_data = [
            'name' => '',
            'email' => '', // default / main email address; IDN domains (no Punycode/ACE)
            'email_list' => [], // list of all email addresses (main, default, aliases); IDN domains (no Punycode/ACE)
            'managed_identity_ids' => [] // list of IDs of identities managed by this plugin
        ];
        if ($this->init_ldap([
            'mail_host' => $this->rc->user->data['mail_host'],
        ])) {
            // Search in the field names $this->init_ldap() resolved from the plugin's
            // $config['identity_from_directory_ldap']['search_fields'], not in '*': Roundcube
            // 1.6.6 and later read the 'search_fields' connection property as field names,
            // older versions as directory attributes. Explicit field names get mapped to the
            // fieldmap's attributes by every version.
            $results = $this->ldap->search($this->search_fields, $this->rc->user->data['username'], true);

            if (count($results->records) === 1) {

                $ad_handle_proxyaddresses = (bool) $this->rc->config->get('identity_from_directory_handle_proxyaddresses');
                $exclude_alias_regex = (string) $this->rc->config->get('identity_from_directory_exclude_alias_regex');

                $ldap_entry = $results->records[0];
                if ($debug_plugin) {
                    rcube::write_log('identity_from_directory',
                        'Found a record for ' . $this->rc->user->data['username'] . ': '
                        . print_r($ldap_entry, true));
                }

                $user_data['name'] = self::first_value($ldap_entry, 'name');
                $user_data['email'] = rcube_utils::idn_to_utf8(trim(self::first_value($ldap_entry, 'email')));
                if ($user_data['email'] === '') {
                    if ($debug_plugin) {
                        rcube::write_log('identity_from_directory',
                            'The record for ' . $this->rc->user->data['username'] . ' has no email address in the field '
                            . 'mapped as \'email\'; identities stay unchanged.');
                    }
                    return $args;
                }
                $user_data['email_list'][] = $user_data['email'];

                foreach (array_keys($ldap_entry) as $key) {
                    // add email addresses (main, aliases) to the list for the user
                    if (preg_match('/^email($|:)/i', $key)) {
                        foreach ((array) $ldap_entry[$key] as $alias) {
                            $alias = rcube_utils::idn_to_utf8(trim($alias));
                            if (empty($alias) || self::email_in_array($alias, $user_data['email_list'])) {
                                continue;
                            }
                            if (strpos($alias, '@') === false || (!empty($exclude_alias_regex) && (preg_match($exclude_alias_regex, $alias)))) {
                                if ($debug_plugin) {
                                    rcube::write_log('identity_from_directory',
                                        'Excluded ' . $alias . ' from handling as it is an invalid email address or matching "'
                                        . $exclude_alias_regex . '" (identity_from_directory_exclude_alias_regex).');
                                }
                                continue;
                            }
                            $user_data['email_list'][] = $alias;
                        }

                    // handle Active Directory attribute "proxyAddresses"
                    } elseif ($ad_handle_proxyaddresses && preg_match('/^proxyaddresses($|:)/i', $key)) {
                        // The used library returns a string if there is only one value and
                        // an array if there are multiple.
                        [$proxyaddresses, $ignored] = self::proxy_addresses($ldap_entry[$key]);
                        if ($debug_plugin && !empty($ignored)) {
                            rcube::write_log('identity_from_directory',
                                'Ignored proxyAddresses entries of a type other than smtp: ' . implode(', ', $ignored));
                        }
                        foreach ($proxyaddresses as $alias) {
                            $alias = rcube_utils::idn_to_utf8($alias);
                            if (empty($alias) || self::email_in_array($alias, $user_data['email_list'])) {
                                continue;
                            }
                            if (strpos($alias, '@') === false || (!empty($exclude_alias_regex) && (preg_match($exclude_alias_regex, $alias)))) {
                                if ($debug_plugin) {
                                    rcube::write_log('identity_from_directory',
                                        'Excluded '. $alias . ' from handling as it is an invalid email address or matching "'
                                        . $exclude_alias_regex . '" (identity_from_directory_exclude_alias_regex).');
                                }
                                continue;
                            }
                            $user_data['email_list'][] = $alias;
                        }

                    // add LDAP data but exclude _ID, _raw_attrib etc. and do not overwrite already existing keys
                    } elseif (strpos($key, '_') !== 0 && !array_key_exists($key, $user_data)) {
                        $user_data[$key] = $ldap_entry[$key];
                    }
                }
                $user_data['email_list'] = array_unique($user_data['email_list']);

            } elseif ($debug_plugin && count($results->records) > 1) {
                rcube::write_log('identity_from_directory',
                    'Searching for '. $this->rc->user->data['username']
                    . ' returned more than one result; all were ignored as unambiguous assignment is not possible.');
            } elseif ($debug_plugin) {
                rcube::write_log('identity_from_directory',
                    'Searching for '. $this->rc->user->data['username'] . ' in ' . implode(', ', $this->search_fields)
                    . ' returned no result; check base_dn, filter, search_fields and fieldmap.');
            }
        }
        if (empty($user_data['email_list'])) {
            return $args;
        }

        // get config and other data needed for further processing
        $ldap_config = (array) $this->rc->config->get('identity_from_directory_ldap');
        $signature_mode = self::signature_mode(
            $this->rc->config->get('identity_from_directory_signature_mode'),
            $this->rc->config->get('identity_from_directory_update_signatures'));
        if ($signature_mode === null) {
            if ($debug_plugin) {
                rcube::write_log('identity_from_directory',
                    'Unknown value ' . var_export($this->rc->config->get('identity_from_directory_signature_mode'), true)
                    . ' of identity_from_directory_signature_mode; signatures stay untouched.');
            }
            $signature_mode = 'never';
        }
        $use_html_signature = (bool) $this->rc->config->get('identity_from_directory_use_html_signature');
        $wash_html_signature = (bool) $this->rc->config->get('identity_from_directory_wash_html_signature');
        if ($use_html_signature) {
            $signature_template = (string) $this->rc->config->get('identity_from_directory_signature_template_html');
        } else {
            $signature_template = (string) $this->rc->config->get('identity_from_directory_signature_template_plaintext');
        }
        $signature_fallback_values = (array) $this->rc->config->get('identity_from_directory_fallback_values');
        $identities_existing = $this->rc->user->list_emails(); // list of all user emails (from identities), array with identity_id, name and email address

        // maintain an identity for each of the user's determined email addresses
        foreach ((array) $user_data['email_list'] as $email) {
            $hook_to_use = 'identity_create';
            $identity_id = 0; // often called 'iid' in other parts of RC sources
            $is_standard = 0; // 1: use the identity as default (there can only be one)

            foreach ($identities_existing as $identity_existing) {
                // case-insensitive search to update an existing identity, even if
                // there are differences in capitalization.
                if (self::email_in_array($identity_existing['email'], [ $email ])) {
                    $hook_to_use = 'identity_update';
                    $identity_id = $identity_existing['identity_id'];
                    break;
                }
            }

            if ($user_data['email'] === $email) {
                $is_standard = 1;
            }

            // see https://github.com/roundcube/roundcubemail/blob/master/program/actions/settings/identity_save.php for available keys
            $identity_record = [
                'user_id' => $this->rc->user->ID,
                'standard' => $is_standard,
                'name' => (!empty($user_data['name']) ? $user_data['name'] : $this->rc->user->data['username']),
                'email' => $email,
                'organization' => (array_key_exists('organization', $user_data) ? $user_data['organization'] : ''),
            ];

            // the current signature matters only to 'if_empty'; list_emails() has just
            // returned the identity, so get_identity() finds it
            $current_signature = '';
            if ($signature_mode === 'if_empty' && $identity_id !== 0) {
                $identity_current = $this->rc->user->get_identity($identity_id);
                $current_signature = is_array($identity_current) ? (string) ($identity_current['signature'] ?? '') : '';
            }

            if (self::should_write_signature($signature_mode, $identity_id === 0, $current_signature)) {
                // add signature to identity record, replace placeholders in the signature template with
                // the values from the directory or $config['identity_from_directory_fallback_values']
                $signature = self::replace_placeholders($signature_template, array_keys($ldap_config['fieldmap']),
                    $email, $user_data, $signature_fallback_values, $identity_record);

                $identity_record['html_signature'] = ($use_html_signature) ? 1 : 0;
                $identity_record['signature'] = ($use_html_signature && $wash_html_signature) ? rcmail_action_settings_index::wash_html($signature) : $signature; // XSS protection
            }

            $plugin = $this->rc->plugins->exec_hook($hook_to_use, [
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
                if ($debug_plugin) {
                    rcube::write_log('identity_from_directory',
                        'The identity for user \'' . $this->rc->user->data['username'] . '\' '
                        . 'could not be saved' . (!empty($plugin['message']) ? ' ( ' . $plugin['message'] . ' ): ' : ': ')
                        . print_r($identity_record, true));
                }
                continue;
            }

            // Store the ID of the identity as managed. Any optionally needed cleanup
            // action gets a lot easier if there is a list of identities known to be
            // managed for the current user by this plugin.
            $user_data['managed_identity_ids'][] = $identity_id;
        }

        // delete identities which are not managed by this plugin
        $delete_unmanaged = (bool) $this->rc->config->get('identity_from_directory_delete_unmanaged');
        $exclude_delete_unmanaged_regex = (string) $this->rc->config->get('identity_from_directory_exclude_delete_unmanaged_regex');
        // Only when this login maintained at least one identity, so the cleanup
        // never removes the last identity of a user. That includes the first
        // login: Roundcube creates one identity from the username then, which
        // may carry an address the directory does not know.
        if ($delete_unmanaged && !empty($user_data['managed_identity_ids'])) {
            foreach ($identities_existing as $identity_existing) {

                if (!(in_array($identity_existing['identity_id'], $user_data['managed_identity_ids']))) {

                    if (!empty($exclude_delete_unmanaged_regex) && preg_match($exclude_delete_unmanaged_regex, $identity_existing['email'])) {
                        if ($debug_plugin) {
                            rcube::write_log('identity_from_directory',
                                'Excluded identity ' . $identity_existing['identity_id'] . ' of user '
                                . $this->rc->user->data['username'] . ' from automatic deletion even '
                                . 'though it is not managed by this plugin; its email address '
                                . $identity_existing['email'] . ' is matching "' . $exclude_delete_unmanaged_regex
                                . '" (identity_from_directory_exclude_delete_unmanaged_regex).');
                        }
                        continue;
                    }

                    if ($debug_plugin) {
                        rcube::write_log('identity_from_directory',
                            'Deleting identity '. $identity_existing['identity_id'] .' with email address '
                            . $identity_existing['email'] . ' because it is not managed by this plugin.');
                    }

                    if (!($this->rc->user->delete_identity($identity_existing['identity_id'])) && $debug_plugin) {
                        rcube::write_log('identity_from_directory',
                            'Could not delete identity '. $identity_existing['identity_id']
                            . ' with email address '.$identity_existing['email']);
                    }

                }

            }
        }

        return $args;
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
        $debug_plugin = (bool) $this->rc->config->get('identity_from_directory_debug');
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
            if ($debug_plugin) {
                rcube::write_log('identity_from_directory',
                    'The plugin config seems to be invalid, please check $config[\'identity_from_directory_ldap\'].');
            }
            return false;
        }
        if (!array_key_exists('name', $ldap_config['fieldmap']) ||
            !array_key_exists('email', $ldap_config['fieldmap']) ||
            !array_key_exists('organization', $ldap_config['fieldmap'])) {
            if ($debug_plugin) {
                rcube::write_log('identity_from_directory',
                    'The plugin config seems to be invalid, please check $config[\'identity_from_directory_ldap\'][\'fieldmap\'].');
            }
            return false;
        }

        // add mapping for the "proxyAddresses" attribute (which stores email aliases when using Active Directory)
        $ad_handle_proxyaddresses = $this->rc->config->get('identity_from_directory_handle_proxyaddresses');
        if ($ad_handle_proxyaddresses) {
            $ldap_config['fieldmap']['proxyaddresses'] = 'proxyAddresses';
        }

        // resolve the search fields into field names (fieldmap keys)
        [$this->search_fields, $unknown_search_fields] = self::search_field_names($ldap_config['search_fields'], $ldap_config['fieldmap']);
        if ($debug_plugin && !empty($unknown_search_fields)) {
            rcube::write_log('identity_from_directory',
                'Ignoring search_fields without a fieldmap entry: ' . implode(', ', $unknown_search_fields)
                . '; please check $config[\'identity_from_directory_ldap\'].');
        }
        if (empty($this->search_fields)) {
            if ($debug_plugin) {
                rcube::write_log('identity_from_directory',
                    'No usable search_fields, please check $config[\'identity_from_directory_ldap\'].');
            }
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
