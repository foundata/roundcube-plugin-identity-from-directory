# Roundcube Plugin: `identity_from_directory`

<!--
SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
SPDX-License-Identifier: GPL-3.0-or-later
-->

**Use LDAP or AD to maintain email identities.**

A [Roundcube](https://roundcube.net/) [plugin](https://plugins.roundcube.net/)
to populate and maintain a user's email identities automatically on each login,
based on corresponding LDAP or Active Directory data.

<!-- rumdl-disable MD033 -->
<!-- HTML for consistent rendering across limited platform parsers -->
<div align="center" id="project-readme-header">
<br>
<br>

**⭐ Found this useful? Support open-source and star this project:**

[![GitHub repository](https://img.shields.io/github/stars/foundata/roundcube-plugin-identity-from-directory.svg)](https://github.com/foundata/roundcube-plugin-identity-from-directory)

<br>
</div>
<!-- rumdl-enable MD033 -->


## Table of Contents

- [Screenshots](#screenshots)
- [Installation](#installation)
  - [Installation using Composer](#installation-using-composer)
  - [Installation from release tarball](#installation-from-release-tarball)
- [Updating](#updating)
  - [Update using Composer](#update-using-composer)
  - [Update from release tarball](#update-from-release-tarball)
- [Configuration](#configuration)
  - [Identities level](#identities-level)
  - [Alias addresses](#aliases)
  - [Addresses granted through groups](#group-identities)
  - [Images in HTML signatures](#signature-images)
- [Compatibility](#compatibility)
- [Licensing, copyright](#licensing-copyright)
- [Author information](#author-information)


## Screenshots

A user with the following Active Directory data

![Image of Active Directory user properties displayed in a domain controllers GUI](./doc/images/active-directory-user-settings-01.png)

and a signature template set to

```php
$config['identity_from_directory_signature_template_html'] = '
<p>
    Kind regards<br />
    <strong>%name_html%</strong><br />
    %organization_html%
</p>
<p>
    mailto: <a href="mailto:%email_url%">%email_html%</a><br />
    phone: <a href="tel:%phone_url%">%phone_html%</a><br />
    fax: <a href="tel:%fax_url%">%fax_html%</a><br />
    web: <a href="%website_html%">%website_html%</a>
</p>';
```

would result in the following Roundcube identities after the user login:

![Image of resulting Roundcube user identities displayed in the web UI of the elastic skin](./doc/images/roundcube-user-identities-01.png)


## Installation

### Installation using Composer

The following command installs the
[plugin package](https://packagist.org/packages/foundata/identity_from_directory)
via [Composer](https://getcomposer.org/download/) into
`plugins/identity_from_directory`:

```bash
php composer.phar require --update-no-dev -o "foundata/identity_from_directory:*"
```

If you want to use the current development version from Git, use
`-o "foundata/identity_from_directory:dev-main"`. Please confirm with `y` when
Composer asks you whether you want to enable the plugin in the Roundcube
configuration. Alternatively, add `identity_from_directory` to Roundcube's
`$config['plugins']` array by hand.

You can now [configure](#configuration) the plugin.


### Installation from release tarball

Download the latest
[`identity_from_directory-vX.Y.Z.tar.gz` tarball](https://github.com/foundata/roundcube-plugin-identity-from-directory/releases)
(do not use the "Source code" archives Github creates automatically for each
release). Extract it into `plugins/`, all files have to be in
`plugins/identity_from_directory/` afterwards.

Useful snippet if you have got a shell available on your target server:

```bash
# set Roundcube's installation path, adapt if needed
roundcube_install_dir="/var/lib/roundcube"

# get version number of the latest release
version="$(curl -s -L https://api.github.com/repos/foundata/roundcube-plugin-identity-from-directory/releases/latest | jq -r '.tag_name' | sed -e 's/^v//g')"
printf '%s\n' "${version}"

# download
curl -f -L "https://github.com/foundata/roundcube-plugin-identity-from-directory/releases/download/v${version}/identity_from_directory-v${version}.tar.gz" \
  > "/tmp/identity_from_directory.tar.gz"

# extract and cleanup
cd "${roundcube_install_dir}/plugins" && tar -xzvf "/tmp/identity_from_directory.tar.gz" && rm "/tmp/identity_from_directory.tar.gz"
```

[Configure](#configuration) the plugin and add `identity_from_directory` to
Roundcube's `$config['plugins']` array to enable it.


## Updating

### Update using Composer

The following command updates the
[plugin package](https://packagist.org/packages/foundata/identity_from_directory)
via [Composer](https://getcomposer.org/download/):

```bash
php composer.phar update --no-dev -o "foundata/identity_from_directory:*"
```

### Update from release tarball

Updating is as simple as overwriting the existing files. Just follow the
[installation instructions](#installation) again to get the newest release. This
should be a low-risk operation as there are no database schema changes performed
by this plugin and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html). The
[changelog](./CHANGELOG.md) will inform you of any manual actions required
during an upgrade, typically only necessary for major version increments.


## Configuration

- Copy the template [`config.inc.php.dist`](./config.inc.php.dist) to
  `config.inc.php` (Composer may already have done this for you)
- Now edit `plugins/identity_from_directory/config.inc.php` as you need. The
  [inline comments](./config.inc.php.dist) describe every config value in
  detail.

Some additional notes:

- All **plugin actions are only triggered during a user's login**. So logout and
  login again to test a new configuration.
- Set Roundcube's **`$config['identities_level']` to `1`**, see
  [Identities level](#identities-level).
- Every attribute in `search_fields` needs an entry in the `fieldmap`, as
  `'username' => 'sAMAccountName'` for `sAMAccountName`. Instead of the
  attribute, `search_fields` may name the `fieldmap` key, here `username`. A
  single search field may be a string instead of a list, like
  `'search_fields' => 'sAMAccountName'`.
- Set `$config['identity_from_directory_delete_unmanaged'] = true` if you want
  to **delete probably unwanted identities automatically**.
- Set `$config['identity_from_directory_signature_mode']` to choose **how the
  plugin handles signatures**: `'always'` sets them from the template at each
  login, `'if_empty'` only for identities without a signature, so users can
  edit theirs, and `'never'` leaves them alone. Without this setting, the
  deprecated `$config['identity_from_directory_update_signatures']` decides as
  before: `true` works like `'always'`, `false` like `'never'`.
- Set `$config['identity_from_directory_handle_proxyaddresses'] = true` to
  **support searching for alias addresses in Active Directory's `proxyAddresses`
  field**. Only its entries of the type `smtp` count as addresses, like
  `SMTP:foo@example.com` (primary) and `smtp:bar@example.net`; other types such
  as `SIP:` or `X500:` are ignored.
- Set `$config['identity_from_directory_debug'] = true` to log the directory
  search and its result to Roundcube's log `identity_from_directory`.


### Identities level<a id="identities-level"></a>

The plugin works with every value of Roundcube's `$config['identities_level']`,
but `1` fits it best. Roundcube's levels:

- `0`: Users edit all fields of an identity, including the address, and add
  or delete identities.
- `1`: Like `0`, but users cannot change the address; an identity they add
  gets the address of their login.
- `2`, `3` and `4`: Meant for a single identity, which users edit with the
  address (`2`), without it (`3`) or only its signature (`4`). Saving any
  identity makes it the default one.

With several identities from the directory, levels 2 to 4 turn an alias identity
into the default one as soon as a user saves it, for example after editing its
signature, until the next login makes the main address the default again. Level
1 keeps the addresses from the directory locked, and saving an identity changes
the default one only if the user asks for it. Users see buttons to add and
delete identities, though: with `identity_from_directory_delete_unmanaged`, the
next login deletes identities the directory does not provide, and it creates a
deleted identity of a directory address again in any case.


### Alias addresses<a id="aliases"></a>

Every `fieldmap` key `email` with a subtype, such as `email:other`, maps an
attribute with further addresses of a user; each address gets an identity of
its own. The attribute is up to you. With OpenLDAP, this could be `mailAlias`
of the PostfixBook schema or `mailLocalAddress` of `inetLocalMailRecipient`:

```php
$config['identity_from_directory_ldap'] = [
    'hosts' => ['ldaps://ldap.example.com:636'],
    'base_dn' => 'ou=people,dc=example,dc=com',
    'bind_dn' => 'uid=roundcube,ou=services,dc=example,dc=com',
    'bind_pass' => 'password-of-service-user-defined-in-bind_dn',
    'scope' => 'sub',
    'filter' => '(objectClass=inetOrgPerson)',
    'search_fields' => ['mail', 'uid'],
    'fieldmap' => [
        'name' => 'cn',
        'email' => 'mail',
        'email:other' => 'mailAlias',
        'email:home' => 'mailLocalAddress',
        'organization' => 'o',
        'username' => 'uid',
    ],
];
```

Use a different subtype for each attribute, as a key can appear only once.
Active Directory keeps alias addresses in `proxyAddresses`, see
`identity_from_directory_handle_proxyaddresses` above.


### Addresses granted through groups<a id="group-identities"></a>

Users often may send as the address of a shared mailbox or a distribution
list, and a directory group grants that right. With
`$config['identity_from_directory_group_identities']`, the plugin searches the
groups of the user at each login. Each group whose name (`cn`) matches a rule
grants one address, read from the group itself or from the one object the
rule's `lookup_filter` finds. The example lets members of
`MailListSendAs_press` send as the address of the distribution list
`MailList_press`, and members of `MailShareSendAs_info` as the address of the
shared mailbox account `info`, also through nested groups:

```php
$config['identity_from_directory_group_identities'] = [
    'base_dn' => 'OU=Mail,OU=Groups,DC=contoso,DC=com',
    // %dn: the user's DN, escaped for the filter
    'member_filter' => '(&(objectClass=group)(member:1.2.840.113556.1.4.1941:=%dn))',
    'rules' => [
        [
            'group_regex' => '/^MailListSendAs_(.+)$/i',
            // $1: the first group of group_regex, escaped for the filter
            'lookup_filter' => '(&(objectClass=group)(cn=MailList_$1))',
            'address_attribute' => 'mail',
            'name_attribute' => 'displayName',
        ],
        [
            'group_regex' => '/^MailShareSendAs_(.+)$/i',
            'lookup_filter' => '(&(objectCategory=person)(sAMAccountName=$1))',
            'address_attribute' => 'mail',
            'name_attribute' => 'displayName',
        ],
    ],
    'signature' => 'none',
];
```

With OpenLDAP, use a filter like `(&(objectClass=groupOfNames)(member=%dn))`,
which does not follow nested groups. Lookups search below the `base_dn` of
`identity_from_directory_ldap` unless a rule sets `lookup_base_dn`.
[`config.inc.php.dist`](./config.inc.php.dist) describes every key.

These identities are maintained like the ones of the user's own addresses:
they are updated at each login and `identity_from_directory_exclude_alias_regex`
applies to them, but they never become the default identity. Their signature
stays untouched unless `'signature' => 'template'`. When a membership ends,
`identity_from_directory_delete_unmanaged` deletes the identity at the next
login. If a search fails, returns partial results or a lookup finds more than
one object, the login changes no identity of a granted address and deletes no
identity at all, so a directory outage does not remove them; Roundcube's
error log names the reason.

The identity only offers the address in Roundcube. Whether the user may send
as it is up to the mail server, such as Postfix with
[`smtpd_sender_login_maps`](https://www.postfix.org/postconf.5.html#smtpd_sender_login_maps)
and `reject_sender_login_mismatch`. Base that map on the same groups, so the
right is maintained once, in the directory. Postfix's own LDAP tables cannot
derive the map from paired group names such as `MailListSendAs_<name>` and
`MailList_<name>`; generate it instead, for example with a job that reads the
groups regularly and writes the map.


### Images in HTML signatures<a id="signature-images"></a>

An HTML signature template can show an image, such as a logo, in three ways:

- **`data:` URL:** The template holds the image itself, base64-encoded. This is
  the simplest way. Gmail does not display such images
  ([caniemail](https://www.caniemail.com/features/image-base64/)), but Roundcube
  converts them into CID attachments when the user sends a mail, so recipients
  get the compatible form. Keep the image small: the plugin stores the whole
  signature with every identity.
- **Externally hosted image:** An `https://` URL. Most mail clients display it,
  but many block remote content until the reader allows it, and the image's
  web server learns when a mail gets opened.
- **CID attachment:** The image travels as an attachment of the mail and the
  HTML refers to it by its Content-ID. This is the most compatible way, but the
  plugin cannot produce it from its configuration, as the attachment belongs to
  each mail, not to the identity. Roundcube creates it from a `data:` URL, see
  above.

Roundcube's HTML washing, active with
`$config['identity_from_directory_wash_html_signature'] = true` (the default),
keeps `data:` URLs of images and remote `https://` and `http://` images with
their `alt`, `width`, `height` and `style` attributes. It removes event
handlers such as `onerror` and scripts inside SVG images, and it drops a `src`
that points to `cid:`.

Example with a `data:` URL, here a PNG of a single pixel. Replace the base64
text with your image, for example the output of `base64 -w 0 logo.png`:

```php
$config['identity_from_directory_signature_template_html'] = '
<p>
    Kind regards<br />
    <strong>%name_html%</strong>
</p>
<p><img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==" alt="ACME Inc." width="120" height="40" /></p>';
```

Example with an externally hosted image:

```php
$config['identity_from_directory_signature_template_html'] = '
<p>
    Kind regards<br />
    <strong>%name_html%</strong>
</p>
<p><img src="https://www.example.com/images/logo.png" alt="ACME Inc." width="120" height="40" /></p>';
```


## Compatibility

- Roundcube 1.6 and 1.7.
- Every PHP version the Roundcube version in use supports: PHP 7.3 or newer
  with Roundcube 1.6 and PHP 8.1 or newer with Roundcube 1.7, as required by
  [Roundcube 1.6's `composer.json-dist`](https://github.com/roundcube/roundcubemail/blob/1.6.22/composer.json-dist)
  and
  [Roundcube 1.7's `composer.json`](https://github.com/roundcube/roundcubemail/blob/1.7.7/composer.json).
- No special database requirements. This plugin does not adapt the database
  schema and is using Roundcube's built-in actions and hooks to handle the
  identity data.

The plugin was tested with Roundcube 1.6.22 and 1.7.7 from the official
container images, which run PHP 8.4, against OpenLDAP 2.6, with Roundcube 1.7.7
against Active Directory on Windows Server 2025, and with Roundcube 1.6.22 on
PHP 7.3 against OpenLDAP. Its unit tests run on PHP 7.3 and 8.6. The plugin may
work with older Roundcube versions, but this is neither tested nor supported.


## Licensing, copyright<a id="licensing-copyright"></a>

<!--REUSE-IgnoreStart-->
<!-- should match SPDX-PackageSupplier -->
Copyright (c) 2024-2026, foundata GmbH <https://foundata.com>

This project is licensed under the GNU General Public License v3.0 or later
(SPDX-License-Identifier: `GPL-3.0-or-later`), see
[`LICENSES/GPL-3.0-or-later.txt`](./LICENSES/GPL-3.0-or-later.txt) for the full
text.

The [`REUSE.toml`](./REUSE.toml) file provides detailed licensing and copyright
information in a human- and machine-readable format. This includes parts that
may be subject to different licensing or usage terms, such as third-party
components. The repository conforms to the
[REUSE specification](https://reuse.software/spec/). You can use
[`reuse spdx`](https://reuse.readthedocs.io/en/latest/readme.html#cli) to create
an
[SPDX software bill of materials (SBOM)](https://en.wikipedia.org/wiki/Software_Package_Data_Exchange).
<!--REUSE-IgnoreEnd-->

[![REUSE status](https://api.reuse.software/badge/github.com/foundata/roundcube-plugin-identity-from-directory)](https://api.reuse.software/info/github.com/foundata/roundcube-plugin-identity-from-directory)


### Trademarks<a id="trademarks"></a>

Third-party trademarks used in this repository:

- Active Directory® is a trademark of Microsoft Corporation, registered in the
  European Union and the United States.
- Roundcube® is a trademark of Innovento GmbH,
  [owned by Nextcloud](https://nextcloud.com/blog/press_releases/roundcube-joins-nextcloud/)
  CEO Frank Karlitschek, registered in the European Union.

Their use here is purely descriptive and does not imply any affiliation with or
endorsement by the trademark holders.

Own and licensed trademarks used in this repository:

- foundata® is a trademark of [IPAM GmbH](https://ipam-services.com/),
  registered in Germany and the European Union, licensed to
  [foundata GmbH](https://foundata.com/).


## Author information<a id="author-information"></a>

This [project](https://foundata.com/en/projects/) was created and is maintained
by [foundata](https://foundata.com/). If you like it, you might
[buy them a coffee](https://buy-me-a.coffee/roundcube-plugin-identity-from-directory/).
The plugin was heavily inspired by the
[`new_user_identity` plugin](https://github.com/roundcube/roundcubemail/tree/master/plugins/new_user_identity).
