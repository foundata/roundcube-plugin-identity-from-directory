<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

// The unit tests run without Roundcube: Composer's development autoloader
// loads the plugin and the stand-ins for the Roundcube classes it extends or
// calls (tests/Stubs/). Only this constant cannot be autoloaded.
require __DIR__ . '/../vendor/autoload.php';

if (!defined('RCUBE_CHARSET')) {
    define('RCUBE_CHARSET', 'UTF-8');
}
