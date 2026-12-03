<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/**
 * Stand-in for Roundcube's LDAP address book class, so the plugin's backend
 * class can be loaded without Roundcube. The unit tests never connect.
 */
class rcube_ldap
{
    /** @var array<string, mixed> */
    protected $prop = [];
}
