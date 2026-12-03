<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/**
 * Stand-in for Roundcube's plugin base class, so the plugin's class can be
 * loaded without Roundcube. The unit tests call static methods only.
 */
abstract class rcube_plugin
{
}
