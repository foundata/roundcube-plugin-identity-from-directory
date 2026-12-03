<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class ConfiguredSearchFieldsTest extends TestCase
{
    /**
     * @dataProvider settings
     *
     * @param mixed $setting
     * @param list<string> $expected
     */
    public function testReturnsTheConfiguredFieldsAsList($setting, array $expected): void
    {
        self::assertSame($expected, identity_from_directory::configured_search_fields($setting));
    }

    /**
     * @return array<string, array{0: mixed, 1: list<string>}>
     */
    public static function settings(): array
    {
        return [
            'one field as string' => ['sAMAccountName', ['sAMAccountName']],
            'string with whitespace' => [' uid ', ['uid']],
            'list' => [['mail', 'uid'], ['mail', 'uid']],
            'map' => [['first' => 'mail', 'second' => 'uid'], ['mail', 'uid']],
            'missing' => [null, ['email', 'username']],
            'empty string' => ['', ['email', 'username']],
            'empty list' => [[], ['email', 'username']],
            'no string or list' => [42, ['email', 'username']],
        ];
    }
}
