# Development

<!--
SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
SPDX-License-Identifier: GPL-3.0-or-later
-->

This file provides additional information for maintainers and contributors.


## Testing

### Unit tests

The PHPUnit tests in [`tests/Unit/`](./tests/Unit/) cover the plugin's static
helpers without Roundcube; [`tests/Stubs/`](./tests/Stubs/) holds stand-ins for
the Roundcube classes the plugin extends or calls. Composer resolves the
development dependencies for PHP 7.3, the lowest supported version
(`config.platform` in [`composer.json`](./composer.json)), so one installation
serves every PHP version. Run the tests on the lowest supported PHP version and
on a current one.

Without a local PHP, use rootless Podman. The official PHP images lack the
`ldap` extension, whose `ldap_escape()` the plugin uses for group searches; the
tests that need it are skipped without it. The PHP 8.6 image also lacks
`mbstring`, which Roundcube and the plugin need. Build an image per PHP version
once, in the repository's root directory:

```bash
podman build -t localhost/php-plugin-tests:7.3-cli -f - . <<'EOF'
FROM docker.io/library/php:7.3-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends libldap2-dev \
    && docker-php-ext-install ldap
EOF

podman build -t localhost/php-plugin-tests:8.6-cli -f - . <<'EOF'
FROM docker.io/library/php:8.6-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends ${PHPIZE_DEPS} libonig-dev libldap2-dev \
    && docker-php-ext-install mbstring ldap
EOF
```

Then install the development dependencies and run the checks on the lowest
supported PHP version; repeat the last command with
`localhost/php-plugin-tests:8.6-cli`:

```bash
# install the development dependencies into ./vendor/; the Composer image
# lacks the ldap extension, which only the test images need
podman run --rm -v "${PWD}:/app:z" -w /app docker.io/library/composer:2 \
  composer install --no-interaction --ignore-platform-req=ext-ldap

# check the syntax and run the tests
podman run --rm -v "${PWD}:/app:z" -w /app localhost/php-plugin-tests:7.3-cli \
  sh -c 'for file in *.php *.php.dist $(find tests -name "*.php"); do php -l "${file}" || exit 1; done; vendor/bin/phpunit'
```


### Manual tests

Some hints for manual testing:

- Run the plugin with invalid config values.
- Run the plugin with technically valid config values but a directory without
  the needed data.
- Create identities with dummy data for a user upfront and activate the plugin
  afterwards. Check the updates after login.
- Add new email addresses to the user's dataset in the directory and check if
  new identities are created properly.
- Test the cleanup feature: manually add new identities with unmanaged email
  addresses via WebUI and check if they are getting deleted correctly and/or if
  the exclude feature works as expected.


## Composer, PHP dependencies

- Make sure you are using up-to-date dependencies during development
  (`php composer.phar update --no-dev`).
- Run `php composer.phar validate` after doing changes.
- Use [`composer normalize`](https://github.com/ergebnis/composer-normalize) if
  possible.


## Releases

A release of this plugin consists of:

- one [Semantic Versioning](https://semver.org/spec/v2.0.0.html) `X.Y.Z`
  version, stated as `"version": "vX.Y.Z"` in
  [`composer.json`](./composer.json) and as a dated section in
  [`CHANGELOG.md`](./CHANGELOG.md)
- one annotated `vX.Y.Z` Git tag with the message `version X.Y.Z`
- one GitHub release for that tag, titled `vX.Y.Z`, with the release tarball
  `identity_from_directory-vX.Y.Z.tar.gz`, its checksum file
  `identity_from_directory-vX.Y.Z.tar.gz.sha256` and the manifest
  `artifacts.json` attached
- the version listed on
  [Packagist](https://packagist.org/packages/foundata/identity_from_directory),
  which reads the plugin from this repository at the tag.

Composer's
[specification discourages the `version` property](https://getcomposer.org/doc/04-schema.md#version),
but it is useful for some scripts and used as a fallback source for
`rcube_plugin_api::get_info()`.

foundata's [`release`](https://github.com/foundata/releasing) command performs
the steps below; [`.releasing.toml`](./.releasing.toml) declares how. It checks
the consistency of the release: that `composer.json`, the changelog, the tag,
the tarball and what Packagist and GitHub serve agree. It does not check
whether the plugin works; that is what the checks in step 3 are for.

The maintainer performing a release needs:

- `releasing` 8, the first major version with Composer support,
  installed as a tool, for example with `uv tool install "releasing>=8,<9"`.
  It provides the `release` command.
- `gh`, logged in as the maintainer (`gh auth status`), and push access to the
  repository.
- Podman for the checks in [Testing](#testing), and
  [rumdl](https://github.com/rvben/rumdl) for the Markdown files.
- A Packagist user who maintains the package, and that user's *safe* API token
  from the Packagist profile page, in a file only the maintainer can read.

Prepare that file once. Open it with an editor and write one line
`USERNAME:API_TOKEN` into it, so the token appears on no command line, in no
variable and in no shell history:

```bash
token_file="${HOME}/.config/packagist-token"
mkdir -p "$(dirname "${token_file}")"
(umask 077 && touch "${token_file}")
chmod 600 "${token_file}" # also narrows a file that already existed
"${EDITOR:-vi}" "${token_file}"
```

Packagist's update notification accepts the safe token, and a leaked safe
token does little harm; the main token is not needed. `release publish`
refuses a token file that others may read, a symbolic link or a file holding
anything else, and never prints the token.

The commands below run in one Bash session, from the repository's root
directory on the `main` branch. Release only a clean, committed revision: the
checks in step 3 and the tarball belong to the commit recorded as `revision`
in step 2, and any later change needs a new commit and a repeat from that
step. After an interruption, set `version` and `artifact_dir` again, and
`revision` with `git rev-parse --verify HEAD` before step 5, or with
`git rev-parse --verify "v${version}^{commit}"` once the tag exists.

`--dry-run` shows what a `release` command would do, but it is not
automatically offline: `tag create` and `forge release-create` still ask
GitHub unless `--offline` is given, `push --dry-run` asks the remote, and
`publish --dry-run` reads the token file.

1. **Decide the version and move it into the files.** Follow
   [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

   ```bash
   version="<CHANGEME version>" # major.minor.patch

   release version bump "${version}"
   release changelog release "${version}"

   release version check --expect "${version}"
   release changelog check
   ```

   `version bump` replaces the number in `composer.json` and keeps the `v`.
   `changelog release` turns the entries under `Unreleased` in
   [`CHANGELOG.md`](./CHANGELOG.md) into a dated section and updates the
   comparison links at the end of the file.

2. **Review and commit the release preparation.** The tag will name this
   commit.

   ```bash
   git diff --check
   git diff
   git add "./CHANGELOG.md" "./composer.json"
   git commit -m "release: prepare ${version}"

   revision="$(git rev-parse --verify HEAD)"
   git status --short # must print nothing
   ```

3. **Run the checks on this commit.** Validate `composer.json`, run the syntax
   check and the PHPUnit tests on both PHP versions as
   [Unit tests](#unit-tests) describes, and check the Markdown files:

   ```bash
   podman run --rm -v "${PWD}:/app:z" -w /app docker.io/library/composer:2 \
     composer validate

   # the commands from "Unit tests" for PHP 7.3 and PHP 8.6, then:
   rumdl check .
   git status --short # must print nothing
   ```

   Continue only if every check passes and no test was skipped for a missing
   `ldap` extension. A fix needs a new commit: repeat from step 2's `revision`
   line.

4. **Build the tarball from the tested commit.**

   ```bash
   artifact_dir="../dist-${version}"

   release build --revision "${revision}" --out "${artifact_dir}" \
     --expect "${version}"
   release artifacts verify "${artifact_dir}/artifacts.json"
   tar -tzf "${artifact_dir}/identity_from_directory-v${version}.tar.gz"
   ```

   The build exports the commit with `git archive`, so `export-ignore` in
   [`.gitattributes`](./.gitattributes) keeps the development files out, and
   packs every member below `identity_from_directory/`, the directory
   Roundcube expects the plugin in. It writes the checksum file beside the
   tarball and records both with their SHA-256 digests and the commit in
   `artifacts.json`. The same commit packs to the same bytes. The directory
   must not exist beforehand, so a repeat needs `rm -rf "${artifact_dir}"`
   first.

   The tarball holds no Composer dependencies. The only one,
   `roundcube/plugin-installer`, is needed solely for an installation with
   Composer. A runtime dependency added some day would need this procedure to
   change.

5. **Tag the tested commit, then push branch and tag.**

   ```bash
   release tag create "${version}" --revision "${revision}" \
     --manifest "${artifact_dir}/artifacts.json"
   git show "v${version}"
   release push "${version}"
   ```

   `tag create` refuses a dirty working tree, a version that `composer.json`
   and the changelog of that commit do not both state, an existing tag, and a
   commit other than the one the tarball was built from. `push` sends the
   branch first and the tag second, and refuses when the branch does not
   contain the tagged commit.

   As long as no GitHub release exists, a tag that names the wrong commit can
   be removed locally and remotely, and the procedure restarted from step 2:

   ```bash
   release tag delete "${version}"
   ```

6. **Tell Packagist to read the tag.**

   ```bash
   export PACKAGIST_TOKEN_PATH="${HOME}/.config/packagist-token"
   release publish "${artifact_dir}/artifacts.json"
   ```

   This sends one `POST https://packagist.org/api/update-package`, with the
   credential only in its `Authorization` header. It is sent on every release,
   even though a GitHub hook may notify Packagist as well, because a missed
   hook leaves the release unlisted without anyone noticing. Success means
   Packagist queued the update; step 8 checks that it lists the version.
   HTTP 403 means the credential was not accepted, HTTP 404 that Packagist
   knows no package at this repository that the user maintains. Sending the
   notification again is harmless.

7. **Create the GitHub release.**

   ```bash
   release forge release-create "${version}" \
     --manifest "${artifact_dir}/artifacts.json"
   ```

   The notes are the changelog section of the version at the tagged commit.
   The tarball, the checksum file and the manifest are attached in one `gh`
   call, which publishes the release only after every upload succeeded. This
   spends the version: from now on, a broken release needs a new patch
   version.

8. **Verify what Packagist and GitHub serve.**

   ```bash
   release verify "${artifact_dir}/artifacts.json"
   release status "${version}" --manifest "${artifact_dir}/artifacts.json"

   rm -rf "${artifact_dir}"
   ```

   `verify` checks that the remote holds the tag, that Packagist lists the
   version at the tagged commit, that the GitHub release carries exactly the
   files of the manifest with the same SHA-256 digests, and that GitHub reports
   the tag as the latest release. Packagist reads the repository after the
   notification, so `verify` asks again for about a minute. `status` reports
   each step of the release and exits non-zero while one is unfinished, which
   is also how to find where to resume after an interruption. The directory can
   go once both pass: the GitHub release serves the same files.

A build directory lost before step 7 is rebuilt from the same `revision` in
step 4, which gives the same tarball on the same machine.


## Miscellaneous

- See <https://github.com/roundcube/roundcubemail/wiki/Dev-Guidelines> for
  Roundcube's code style and other development resources.
- See the following resources for information about Composer and Plugin
  releases:
  - <http://plugins.roundcube.net/#/about/>
  - <https://github.com/roundcube/plugin-installer>
- Use UTF-8 encoding with `LF` (Line Feed `\n`) line endings *without*
  [BOM](https://en.wikipedia.org/wiki/Byte_order_mark) for all files.
