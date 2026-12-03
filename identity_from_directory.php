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

        $exclude_alias_regex = (string) $this->rc->config->get('identity_from_directory_exclude_alias_regex');
        [$addresses, $skipped] = self::collect_addresses($entry, $user_data['email'], $handle_proxyaddresses,
            $exclude_alias_regex);
        foreach ($skipped as $message) {
            $this->debug_log($message);
        }
        $groups = $this->group_addresses($entry, $addresses, $exclude_alias_regex);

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

        // identities of addresses granted through groups are never the default
        // one and get a signature only with the group setting 'signature' => 'template'
        $group_signature_settings = $signature_settings;
        if ($groups['signature'] !== 'template') {
            $group_signature_settings['mode'] = 'never';
        }
        foreach ($groups['addresses'] as $group_address) {
            $identity_id = $this->save_identity($group_address['email'], false, $user_data,
                $identities_existing, $group_signature_settings, $group_address['name']);
            if ($identity_id !== null) {
                $managed_identity_ids[] = $identity_id;
            }
        }

        $this->delete_unmanaged_identities($identities_existing, $managed_identity_ids, $groups['complete']);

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
     * Determine the addresses the user may send as through directory groups.
     *
     * Searches the groups below the setting's base_dn that the member_filter
     * finds for the user's DN. Each group whose name (cn) matches a rule
     * grants one address: the rule's address_attribute of the group itself,
     * or of the one object its lookup_filter finds. The addresses join the
     * user's own ones only if they are new and not excluded by
     * $config['identity_from_directory_exclude_alias_regex'].
     *
     * Any failure makes the result incomplete: an invalid setting, a failed
     * search, partial results (such as of a size limit) or an ambiguous
     * lookup. An incomplete result grants no address and gets logged as an
     * error, so a short directory outage changes no identity.
     *
     * @param array $entry Directory record of the user as returned by rcube_ldap.
     * @param array $known_addresses Addresses the user's own entry provides.
     * @param string $exclude_alias_regex See collect_addresses().
     * @return array 'addresses': the granted addresses (each with 'email',
     *               'name' and 'group'), 'complete': whether the result is
     *               complete, 'signature': the setting's signature handling.
     */
    private function group_addresses($entry, $known_addresses, $exclude_alias_regex)
    {
        $result = ['addresses' => [], 'complete' => true, 'signature' => 'none'];
        $setting = $this->rc->config->get('identity_from_directory_group_identities');
        if (empty($setting)) {
            return $result;
        }
        $ldap_config = (array) $this->rc->config->get('identity_from_directory_ldap');
        [$settings, $error] = self::group_settings($setting,
            array_key_exists('base_dn', $ldap_config) ? (string) $ldap_config['base_dn'] : '');
        if ($settings === null) {
            return $this->group_search_failed('invalid setting identity_from_directory_group_identities: ' . $error);
        }
        $result['signature'] = $settings['signature'];

        // the DN as the directory returned it, not built from the username
        $user_dn = array_key_exists('ID', $entry) ? (string) rcube_ldap::dn_decode((string) $entry['ID']) : '';
        if ($user_dn === '') {
            return $this->group_search_failed('the directory record of ' . $this->rc->user->data['username'] . ' has no DN');
        }

        $filter = self::member_filter($settings['member_filter'], $user_dn);
        $groups = $this->ldap->find_entries($settings['base_dn'], $filter, $settings['group_attributes']);
        if ($groups === null) {
            return $this->group_search_failed('the search for the groups of ' . $this->rc->user->data['username']
                . ' below ' . $settings['base_dn'] . ' with ' . $filter . ' failed or returned partial results');
        }
        $group_names = [];
        foreach ($groups as $group) {
            $group_names[] = self::first_entry_value($group, 'cn');
        }
        $this->debug_log('The group search for ' . $this->rc->user->data['username'] . ' found ' . count($groups)
            . ' group(s)' . (empty($group_names) ? '' : ': ' . implode(', ', $group_names)));

        $granted = [];
        foreach ($groups as $index => $group) {
            $match = self::match_group_rule($group_names[$index], $settings['rules']);
            if ($match === null) {
                continue;
            }
            [$rule, $captures] = $match;
            if ($rule['lookup_filter'] === '') {
                $entries = [$group];
            } else {
                $lookup_filter = self::lookup_filter($rule['lookup_filter'], $captures);
                $entries = $this->ldap->find_entries($rule['lookup_base_dn'], $lookup_filter,
                    [$rule['address_attribute'], $rule['name_attribute']]);
                $this->debug_log('Group ' . $group_names[$index] . ': lookup below ' . $rule['lookup_base_dn']
                    . ' with ' . $lookup_filter . ' found ' . ($entries === null ? 'nothing (failed)' : count($entries) . ' object(s)'));
            }
            $decision = self::group_address($group_names[$index], $rule, $entries);
            if ($decision['status'] === 'failed') {
                return $this->group_search_failed($decision['message']);
            }
            $this->debug_log($decision['message']);
            if ($decision['status'] === 'granted') {
                $granted[] = ['email' => $decision['email'], 'name' => $decision['name'], 'group' => $group_names[$index]];
            }
        }

        [$result['addresses'], $messages] = self::add_group_addresses($known_addresses, $granted, $exclude_alias_regex);
        foreach ($messages as $message) {
            $this->debug_log($message);
        }
        return $result;
    }


    /**
     * Log an incomplete group search as an error.
     *
     * @param string $reason What failed.
     * @return array Result of group_addresses() for an incomplete search.
     */
    private function group_search_failed($reason)
    {
        $message = ucfirst($reason) . '; identities of addresses granted through groups stay unchanged and no '
            . 'identity is deleted at this login.';
        rcube::raise_error(['code' => 500, 'file' => __FILE__, 'line' => __LINE__,
            'message' => 'identity_from_directory: ' . $message], true, false);
        $this->debug_log($message);
        return ['addresses' => [], 'complete' => false, 'signature' => 'none'];
    }


    /**
     * Validate the setting identity_from_directory_group_identities.
     *
     * @param mixed $setting Value of the setting.
     * @param string $default_lookup_base_dn Base DN for lookups of rules without
     *                                       lookup_base_dn: the user search's base_dn.
     * @return array The normalized settings, or null and the reason why the
     *               setting is invalid. Each rule gets every key, with ''
     *               for a missing lookup_filter or name_attribute;
     *               'group_attributes' lists the attributes the group search
     *               needs.
     */
    public static function group_settings($setting, $default_lookup_base_dn)
    {
        if (!is_array($setting)) {
            return [null, 'not an array'];
        }
        $settings = [];
        foreach (['base_dn', 'member_filter'] as $key) {
            if (!array_key_exists($key, $setting) || !is_string($setting[$key]) || trim($setting[$key]) === '') {
                return [null, $key . ' is missing'];
            }
            $settings[$key] = trim($setting[$key]);
        }
        if (strpos($settings['member_filter'], '%dn') === false) {
            return [null, 'member_filter does not contain %dn'];
        }

        $signature = array_key_exists('signature', $setting) ? $setting['signature'] : 'none';
        $signature = is_string($signature) ? strtolower(trim($signature)) : $signature;
        if (!in_array($signature, ['none', 'template'], true)) {
            return [null, 'signature is neither \'none\' nor \'template\''];
        }
        $settings['signature'] = $signature;

        if (!array_key_exists('rules', $setting) || !is_array($setting['rules']) || empty($setting['rules'])) {
            return [null, 'rules are missing'];
        }
        $settings['rules'] = [];
        $settings['group_attributes'] = ['cn'];
        foreach (array_values($setting['rules']) as $number => $rule) {
            $label = 'rule ' . ($number + 1);
            if (!is_array($rule)) {
                return [null, $label . ' is not an array'];
            }
            $normalized = [];
            foreach (['group_regex', 'address_attribute', 'lookup_filter', 'name_attribute', 'lookup_base_dn'] as $key) {
                $value = array_key_exists($key, $rule) ? $rule[$key] : '';
                if (!is_string($value)) {
                    return [null, $label . ': ' . $key . ' is not a string'];
                }
                $normalized[$key] = trim($value);
            }
            foreach (['group_regex', 'address_attribute'] as $key) {
                if ($normalized[$key] === '') {
                    return [null, $label . ': ' . $key . ' is missing'];
                }
            }
            $regex_error = self::regex_error($normalized['group_regex']);
            if ($regex_error !== null) {
                return [null, $label . ': group_regex is invalid (' . $regex_error . ')'];
            }
            if ($normalized['lookup_base_dn'] === '') {
                $normalized['lookup_base_dn'] = trim((string) $default_lookup_base_dn);
            }
            if ($normalized['lookup_filter'] !== '' && $normalized['lookup_base_dn'] === '') {
                return [null, $label . ': no base DN for the lookup'];
            }
            if ($normalized['lookup_filter'] === '') {
                $settings['group_attributes'][] = $normalized['address_attribute'];
                if ($normalized['name_attribute'] !== '') {
                    $settings['group_attributes'][] = $normalized['name_attribute'];
                }
            }
            $settings['rules'][] = $normalized;
        }
        $settings['group_attributes'] = array_values(array_unique($settings['group_attributes']));
        return [$settings, ''];
    }


    /**
     * Check a regular expression.
     *
     * @param string $regex Regular expression for preg_match().
     * @return string|null The error PCRE reports for it, null if it is valid.
     */
    public static function regex_error($regex)
    {
        $error = null;
        set_error_handler(function ($errno, $errstr) use (&$error) {
            $error = $errstr;
            return true;
        });
        try {
            $result = preg_match($regex, '');
        } finally {
            restore_error_handler();
        }
        if ($result === false) {
            return $error !== null ? $error : 'preg_match() failed with error code ' . preg_last_error();
        }
        return null;
    }


    /**
     * Insert the user's DN into the member filter.
     *
     * @param string $template Member filter with %dn.
     * @param string $dn DN of the user.
     * @return string Filter with the DN escaped for an LDAP filter (RFC 4515).
     */
    public static function member_filter($template, $dn)
    {
        return str_replace('%dn', ldap_escape($dn, '', LDAP_ESCAPE_FILTER), $template);
    }


    /**
     * Insert the captures of a group_regex into a lookup filter.
     *
     * $0 is the whole match, $1 to $9 (and further) the groups; a reference
     * to a group that did not participate becomes empty. Each capture is
     * escaped for an LDAP filter (RFC 4515), so a group name containing
     * filter metacharacters such as *, ( or ) cannot widen the lookup.
     *
     * @param string $template Lookup filter with $0, $1 etc.
     * @param array $captures Captures of preg_match().
     * @return string Filter.
     */
    public static function lookup_filter($template, $captures)
    {
        return preg_replace_callback('/\$(\d+)/', function ($reference) use ($captures) {
            $index = (int) $reference[1];
            $value = array_key_exists($index, $captures) ? (string) $captures[$index] : '';
            return ldap_escape($value, '', LDAP_ESCAPE_FILTER);
        }, $template);
    }


    /**
     * Find the first rule whose group_regex matches a group name.
     *
     * @param string $group_name Name (cn) of the group.
     * @param array $rules Rules, see group_settings().
     * @return array|null The rule and the captures of its group_regex, null
     *                    if no rule matches.
     */
    public static function match_group_rule($group_name, $rules)
    {
        if ((string) $group_name === '') {
            return null;
        }
        foreach ($rules as $rule) {
            if (preg_match($rule['group_regex'], (string) $group_name, $captures)) {
                return [$rule, $captures];
            }
        }
        return null;
    }


    /**
     * Decide which address a group grants.
     *
     * @param string $group_name Name (cn) of the group.
     * @param array $rule The matching rule, see group_settings().
     * @param array|null $entries The group itself for a rule without lookup,
     *                            otherwise the objects the lookup found; null
     *                            if the lookup failed or was incomplete.
     * @return array 'status': 'granted' with 'email' and 'name', 'none' if
     *               the group grants no address, 'failed' if the result
     *               cannot be trusted; 'message' for the log.
     */
    public static function group_address($group_name, $rule, $entries)
    {
        $result = ['status' => 'none', 'email' => '', 'name' => '', 'message' => ''];
        $source = $rule['lookup_filter'] === '' ? 'the group itself' : 'the object of the lookup';
        if ($entries === null) {
            $result['status'] = 'failed';
            $result['message'] = 'the lookup for group ' . $group_name . ' failed or returned partial results';
            return $result;
        }
        if (count($entries) > 1) {
            $result['status'] = 'failed';
            $result['message'] = 'the lookup for group ' . $group_name . ' found ' . count($entries)
                . ' objects instead of one';
            return $result;
        }
        if (count($entries) === 0) {
            $result['message'] = 'Group ' . $group_name . ' grants no address: the lookup found no object.';
            return $result;
        }
        $entry = reset($entries);
        $email = rcube_utils::idn_to_utf8(trim(self::first_entry_value($entry, $rule['address_attribute'])));
        if (strpos($email, '@') === false) {
            $result['message'] = 'Group ' . $group_name . ' grants no address: ' . $source . ' has no address in '
                . $rule['address_attribute'] . '.';
            return $result;
        }
        $result['status'] = 'granted';
        $result['email'] = $email;
        $result['name'] = $rule['name_attribute'] === '' ? '' : trim(self::first_entry_value($entry, $rule['name_attribute']));
        $result['message'] = 'Group ' . $group_name . ' grants ' . $email . ' (from ' . $source . ').';
        return $result;
    }


    /**
     * Add the addresses granted through groups to the user's own ones.
     *
     * An address joins only if it is new (compared like the user's own
     * addresses) and does not match the exclude regex.
     *
     * @param array $known_addresses The user's own addresses.
     * @param array $granted Granted addresses, each with 'email', 'name' and 'group'.
     * @param string $exclude_alias_regex See collect_addresses().
     * @return array The granted addresses that join and debug messages about the others.
     */
    public static function add_group_addresses($known_addresses, $granted, $exclude_alias_regex)
    {
        $accepted = [];
        $messages = [];
        foreach ($granted as $address) {
            if (self::email_in_array($address['email'], $known_addresses)) {
                $messages[] = 'Group ' . $address['group'] . ': ' . $address['email'] . ' is already one of the user\'s addresses.';
                continue;
            }
            if (!empty($exclude_alias_regex) && preg_match($exclude_alias_regex, $address['email'])) {
                $messages[] = 'Excluded ' . $address['email'] . ' (group ' . $address['group'] . ') from handling as it is matching "'
                    . $exclude_alias_regex . '" (identity_from_directory_exclude_alias_regex).';
                continue;
            }
            $known_addresses[] = $address['email'];
            $accepted[] = $address;
        }
        return [$accepted, $messages];
    }


    /**
     * Return the first value of an attribute of an entry from find_entries().
     *
     * @param array $entry Entry with lowercase attribute names and lists of values.
     * @param string $attribute Attribute name, in any case.
     * @return string First value, or an empty string if there is none.
     */
    public static function first_entry_value($entry, $attribute)
    {
        $attribute = strtolower((string) $attribute);
        if ($attribute === '' || !array_key_exists($attribute, $entry) || empty($entry[$attribute])) {
            return '';
        }
        return (string) reset($entry[$attribute]);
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
     * @param string $name Name of the identity; '' for the user's name.
     * @return mixed ID of the saved identity, null if it could not be saved.
     */
    private function save_identity($email, $is_standard, $user_data, $identities_existing, $signature_settings, $name = '')
    {
        $identity_id = self::find_identity_id($email, $identities_existing); // often called 'iid' in other parts of RC sources
        $identity_record = self::identity_record($this->rc->user->ID, $this->rc->user->data['username'],
            $email, $is_standard, $user_data, $name);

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
     * Without a name of its own, the identity gets the user's name, which
     * falls back to the username. The organization is the first value of the
     * directory field and stays empty without directory data.
     *
     * @see https://github.com/roundcube/roundcubemail/blob/master/program/actions/settings/identity_save.php for available keys
     *
     * @param mixed $user_id Roundcube user ID.
     * @param string $username Roundcube username.
     * @param string $email Address of the identity.
     * @param bool $is_standard Whether the identity is the default one (there can only be one).
     * @param array $user_data User data, see user_data().
     * @param string $name Name of the identity; '' for the user's name.
     * @return array Identity record by column name.
     */
    public static function identity_record($user_id, $username, $email, $is_standard, $user_data, $name = '')
    {
        if ((string) $name === '') {
            $name = !empty($user_data['name']) ? $user_data['name'] : $username;
        }
        return [
            'user_id' => $user_id,
            'standard' => $is_standard ? 1 : 0,
            'name' => $name,
            'email' => $email,
            'organization' => self::first_value($user_data, 'organization'),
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
     * After an incomplete group search, all identities stay: the plugin cannot
     * tell the identities of granted addresses from others then.
     *
     * @param array $identities_existing Identities of the user before this login, from rcube_user::list_emails().
     * @param array $managed_identity_ids IDs of the identities this login maintained.
     * @param bool $groups_complete Whether the group search, if any, was complete.
     */
    private function delete_unmanaged_identities($identities_existing, $managed_identity_ids, $groups_complete)
    {
        if (!$this->rc->config->get('identity_from_directory_delete_unmanaged') || empty($managed_identity_ids)) {
            return;
        }
        if (!$groups_complete) {
            $this->debug_log('No identities of ' . $this->rc->user->data['username'] . ' were deleted, as the group '
                . 'search was incomplete.');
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
     * fallback values, then from the identity record; of a field with several
     * values, the first one counts. Placeholders without a value stay as
     * written. The URL value of 'phone' and 'fax' is the number for tel:
     * URLs, see tel_number(), the one of 'email' has the domain in Punycode
     * for mailto: URLs.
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
            } elseif (self::first_value($user_data, $placeholder) !== '') {
                $replace_raw = self::first_value($user_data, $placeholder);
            } elseif (self::first_value($fallback_values, $placeholder) !== '') {
                $replace_raw = self::first_value($fallback_values, $placeholder);
            } elseif (self::first_value($identity_record, $placeholder) !== '') {
                $replace_raw = self::first_value($identity_record, $placeholder);
            } else {
                continue;
            }

            $replace_html = '';
            $replace_html = htmlspecialchars($replace_raw, \ENT_NOQUOTES, RCUBE_CHARSET);

            $replace_url = '';
            if ($placeholder === 'phone' || $placeholder === 'fax') {
                // strip some chars for "tel://" URL usage
                $replace_url = urlencode(self::tel_number($replace_raw));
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
     * Reduce a phone number to the characters of a tel: URL.
     *
     * Keeps "+" and digits. A trunk prefix "(0)" right after a "+" country
     * code, as in "+49 (0)30 1234", is not dialed with the country code, so
     * it goes first: the result is "+49301234", not the wrong "+490301234".
     *
     * @param string $number Phone number as written.
     * @return string Number for a tel: URL.
     */
    public static function tel_number($number)
    {
        $number = preg_replace('/^(\s*\+\s*\d{1,3})\s*\(\s*0\s*\)/', '$1', (string) $number);
        return preg_replace('/[^+0-9]+/', '', $number);
    }


    /**
     * Return the first value of a field of a directory record.
     *
     * rcube_ldap returns a string for a single value and an array for
     * several; a field without value is missing from the record. The user
     * data, fallback values and identity records follow the same shape.
     *
     * @param array $record Directory record as returned by rcube_ldap, or user data.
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


    /**
     * Search the directory with a filter of the plugin's own, through the
     * address book's connection (subtree scope, its size and time limits).
     *
     * @param string $base_dn Base DN.
     * @param string $filter LDAP filter, values in it already escaped.
     * @param array $attributes Attributes to return.
     * @return array|null Entries, see entries_from_result(); null if the
     *                    search failed or returned partial results.
     */
    public function find_entries($base_dn, $filter, $attributes)
    {
        if (!$this->ready) {
            return null;
        }
        $attributes = array_values(array_unique(array_filter(array_map('strval', (array) $attributes), 'strlen')));
        $result = $this->ldap->search($base_dn, $filter, 'sub', $attributes);
        if (!$result) {
            return null;
        }
        // PHP hands out the entries of a search that hit a size or
        // administrative limit like a complete result; only the result code
        // of the search tells them apart.
        if (!ldap_parse_result($result->get('conn'), $result->get('result'), $code) || $code !== 0) {
            return null;
        }
        return self::entries_from_result($result->entries());
    }


    /**
     * Convert the result of ldap_get_entries().
     *
     * @param array $result Result of ldap_get_entries().
     * @return array List of entries: lowercase attribute names with lists of
     *               values, the entry's DN under 'dn'.
     */
    public static function entries_from_result($result)
    {
        $entries = [];
        $count = (is_array($result) && isset($result['count'])) ? (int) $result['count'] : 0;
        for ($i = 0; $i < $count; $i++) {
            $raw = $result[$i];
            $entry = ['dn' => [(string) $raw['dn']]];
            for ($j = 0; $j < (int) $raw['count']; $j++) {
                $attribute = strtolower((string) $raw[$j]);
                $values = [];
                for ($k = 0; $k < (int) $raw[$raw[$j]]['count']; $k++) {
                    $values[] = (string) $raw[$raw[$j]][$k];
                }
                $entry[$attribute] = $values;
            }
            $entries[] = $entry;
        }
        return $entries;
    }
}
