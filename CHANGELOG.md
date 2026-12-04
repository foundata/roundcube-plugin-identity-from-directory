# Changelog

<!--
SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
SPDX-License-Identifier: GPL-3.0-or-later
-->

Notable, user-facing changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).


## [Unreleased]

- Nothing worth mentioning right now.


## [2.3.0] - 2026-12-04

### Added

- Debug log entries for a search without result and for `search_fields`
  without a `fieldmap` entry.
- Hints for OpenLDAP in `config.inc.php.dist`.
- PHPUnit tests for the plugin's helpers (development only, not part of the
  release tarball).
- New option `$config['identity_from_directory_signature_mode']`: `'always'`
  sets signatures from the template at each login, `'if_empty'` only for
  identities without a signature, so users can keep their own changes, and
  `'never'` leaves signatures alone. Without it, the plugin behaves as before.
  Thanks to BohdanYatsenkoDarkGroup for the idea and the first implementation.
  (#13)
- README section on alias addresses with an OpenLDAP example that maps
  `mailAlias` (PostfixBook schema) and `mailLocalAddress` as `email:other` and
  `email:home`. (#11)
- README section on images in HTML signatures: `data:` URLs, which Roundcube
  converts into CID attachments when sending, externally hosted images and what
  the HTML washing keeps of them, with examples. (#3)
- New option `$config['identity_from_directory_group_identities']`: identities
  for addresses a user gets through directory groups (nested ones included),
  such as shared mailboxes or distribution lists. They are updated at each
  login, never become the default, and `delete_unmanaged` removes them when the
  membership ends. A failed search changes nothing. (#15)


### Changed

- ⚠ Admins may have to take action: Composer now refuses to install or update
  the plugin where the PHP command-line interpreter that runs Composer lacks
  the `ldap` extension, even if the web server's PHP has it, because
  `composer.json` declares the extension (see below). Install the extension
  for the command-line PHP as well, or pass `--ignore-platform-req=ext-ldap` to
  Composer to skip this check.
- ⚠ Admins may have to take action: with
  `identity_from_directory_handle_proxyaddresses`, identities that came from
  `proxyAddresses` entries of a type other than `smtp`, such as
  `SIP:user@example.com`, are no longer managed by the plugin (see Fixed). With
  `identity_from_directory_delete_unmanaged`, the next login deletes them,
  unless `identity_from_directory_exclude_delete_unmanaged_regex` matches their
  address.
- The plugin supports the PHP versions of the supported Roundcube versions:
  PHP 7.3 or newer with Roundcube 1.6, PHP 8.1 or newer with Roundcube 1.7.
  `composer.json` now requires PHP 7.3 instead of 7.4.
- The plugin loads its configuration once per login instead of twice (no
  functional change).
- The login handling is split into methods for reading the directory entry,
  collecting the addresses, building and saving an identity, rendering its
  signature and deleting unmanaged identities (no functional change).
- The README recommends `$config['identities_level'] = 1` instead of `1` or
  `3`, and explains why: Roundcube's levels 2 to 4 are meant for a single
  identity and make every identity a user saves the default one.
- `composer.json` declares the PHP extensions `ldap` and `mbstring`, which the
  plugin needs.


### Deprecated

- `$config['identity_from_directory_update_signatures']`, use
  `$config['identity_from_directory_signature_mode']` instead. The plugin still
  reads the old option when the new one is not set: `true` works like
  `'always'`, `false` like `'never'`.


### Fixed

- No identities were maintained with Roundcube 1.6.6 or later in most
  setups: since then, Roundcube reads `search_fields` as `fieldmap` keys
  instead of directory attributes and searched `cn` only. The plugin now
  resolves the attributes to their `fieldmap` keys itself, so `search_fields`
  may list either, on every Roundcube version.
- With `identity_from_directory_delete_unmanaged`, the identity Roundcube
  creates from the username at a user's first login stayed until the second
  login, next to the identities from the directory and marked as default like
  the main one. Unmanaged identities are now deleted whenever the login
  maintained at least one identity.
- The signature example in the README put a URL-encoded website into the
  link, which Roundcube's HTML sanitizing removed.
- `search_fields` given as a string, like `'search_fields' => 'sAMAccountName'`,
  was silently replaced by the default fields `email` and `username`. A string
  now counts as one search field; only a missing or empty `search_fields`
  selects the default. (#9)
- With `identity_from_directory_handle_proxyaddresses`, every `proxyAddresses`
  entry containing an `@` became an identity, including types such as
  `SIP:user@example.com`. Only entries of the type `smtp` (`SMTP:` primary,
  `smtp:` secondary, in any case) count as addresses now; the plugin ignores
  the others and names them in its debug log.
- A directory record without a value in the field mapped as `email` caused PHP
  warnings, and its alias addresses replaced the user's identities, including
  the main one with `identity_from_directory_delete_unmanaged`. Such a record
  now leaves the identities unchanged and gets a debug log entry.
- The README named the old option `identity_from_directory_deleteunmanaged`.
- The Active Directory example in `config.inc.php.dist` mapped `company` the
  wrong way round.
- A signature placeholder of a directory field with several values, such as
  two `telephoneNumber` values, became `Array` with a PHP warning. It now gets
  the first value. Several values in the field mapped as `organization`, such
  as `o` in OpenLDAP, even made the login fail with a PHP error; the identity's
  organization is now the first value as well.
- `%phone_url%` and `%fax_url%` turned an international number with a trunk
  prefix, such as `+49 (0)30 1234`, into the wrong `+490301234`. A `(0)` right
  after the country code is now left out: `+49301234`.


## [2.2.1] - 2024-05-14

### Changed

- Better inline documentation. (35e9f57)
- Code improvements (no functional changes).


## [2.2.0] - 2024-05-11

### Changed

- Renamed the debug log from `identity_from_directory_ldap` to
  `identity_from_directory`. It was for LDAP results when development started
  but contains additional log data nowdays.
- General code cleanup (e7142af)


### Fixed

- Correct handling of addresses with IDN domains and comparisons if
  capitalization of the same email addresses is not consistent. (#8)


## [2.1.0] - 2024-05-02

### Added

- New option `$config['identity_from_directory_exclude_delete_unmanaged_regex']`
  to exclude identities from automatic cleanup if
  `$config['identity_from_directory_delete_unmanaged']` is `true`. (#7)


## [2.0.1] - 2024-04-28

### Added

- Documentation about images in HTML signatures. Sadly, examples for CID (or
  Content-ID) images are still missing. (#3)


## [2.0.0] - 2024-04-28

### Added

- New option `$config['identity_from_directory_exclude_alias_regex']` to exclude
  propably unwanted identities for email alias addresses. (#6)


### Changed

- ⚠ Admins have to take action / adapt config file: Renamed several config
  values for better readability:
  - `$config['identity_from_directory_deleteunmanaged']` ->
    `$config['identity_from_directory_delete_unmanaged']`.
  - `$config['identity_from_directory_fallbackvalues']` ->
    `$config['identity_from_directory_fallback_values']`.
  - `$config['identity_from_directory_htmlsignature']` ->
    `$config['identity_from_directory_use_html_signature']`.
  - `$config['identity_from_directory_updatesignatures']` ->
    `$config['identity_from_directory_update_signatures']`.
  - `$config['identity_from_directory_washhtmlsignature']` ->
    `$config['identity_from_directory_wash_html_signature']`.
- `config.inc.php.dist` (the plugin's distribution config file) will be loaded
  and then merged with local configuration file, which can overwrite any
  settings. This will make it easier to introduce new config values in the
  future.


### Fixed

- The main email address from field mapping was used for `%email%`,
  `%email_url%` and `%email_html%` for every signature template, even for email
  alias addresses and their corresponding signatures. (#5)


## [1.1.1] - 2024-04-03

### Fixed

- Fixed an error if `$config['identity_from_directory_handle_proxyaddresses']`
  is set to `true` and there is more then one alias address stored in the user's
  `proxyAddresses` field (Active Directory only).


## [1.1.0] - 2024-04-03

### Added

- New option `$config['identity_from_directory_deleteunmanaged']` to delete
  propably unwanted identities automatically.

### Changed

- Renamed `$config['identity_from_directory_handlesignatures']` to
  `$config['identity_from_directory_updatesignatures']`.


## [1.0.0] - 2024-03-28

### Added

- All functionality and files.


[unreleased]: https://github.com/foundata/roundcube-plugin-identity-from-directory/compare/v2.3.0...HEAD
[2.3.0]: https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/tag/v2.3.0
[2.2.1]: https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/tag/v2.2.1
[2.2.0]: https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/tag/v2.2.0
[2.1.0]: https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/tag/v2.1.0
[2.0.1]: https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/tag/v2.0.1
[2.0.0]: https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/tag/v2.0.0
[1.1.1]: https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/tag/v1.1.1
[1.1.0]: https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/tag/v1.1.0
[1.0.0]: https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/tag/v1.0.0
