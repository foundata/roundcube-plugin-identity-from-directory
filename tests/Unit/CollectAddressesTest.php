<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class CollectAddressesTest extends TestCase
{
    private const RECORD = [
        '_type' => 'person',
        'ID' => 'dWlkPWphbmU',
        'name' => 'Jane Doe',
        'email' => ['jane@example.com', 'jane.second@example.com'],
        'email:other' => ['jane.alias@example.com', 'JANE@example.com', 'no-at-sign'],
        'email:home' => 'jane@xn--mller-kva.example',
        'proxyaddresses' => ['SMTP:jane@example.com', 'smtp:jane.proxy@example.net', 'SIP:jane@example.com'],
        'organization' => 'ACME',
    ];

    public function testCollectsTheMainAddressFirstAndEachAddressOnce(): void
    {
        [$addresses, $messages] = identity_from_directory::collect_addresses(self::RECORD, 'jane@example.com', false, '');

        self::assertSame(
            ['jane@example.com', 'jane.second@example.com', 'jane.alias@example.com', 'jane@müller.example'],
            $addresses
        );
        self::assertSame(
            ['Excluded no-at-sign from handling as it is an invalid email address or matching "" (identity_from_directory_exclude_alias_regex).'],
            $messages
        );
    }

    public function testTakesSmtpProxyAddressesOnlyWhenHandled(): void
    {
        [$addresses, $messages] = identity_from_directory::collect_addresses(
            ['email' => 'jane@example.com', 'proxyaddresses' => self::RECORD['proxyaddresses']],
            'jane@example.com',
            true,
            ''
        );

        self::assertSame(['jane@example.com', 'jane.proxy@example.net'], $addresses);
        self::assertSame(['Ignored proxyAddresses entries of a type other than smtp: SIP:jane@example.com'], $messages);
    }

    public function testLeavesOutAddressesMatchingTheExcludeRegex(): void
    {
        [$addresses, $messages] = identity_from_directory::collect_addresses(
            ['email' => 'jane@example.com', 'email:other' => ['jane@old.example', 'jane.alias@example.com']],
            'jane@example.com',
            false,
            '/@old\.example$/i'
        );

        self::assertSame(['jane@example.com', 'jane.alias@example.com'], $addresses);
        self::assertSame(
            ['Excluded jane@old.example from handling as it is an invalid email address or matching "/@old\.example$/i" (identity_from_directory_exclude_alias_regex).'],
            $messages
        );
    }

    public function testKeepsTheMainAddressEvenIfTheExcludeRegexMatchesIt(): void
    {
        [$addresses] = identity_from_directory::collect_addresses(
            ['email' => 'jane@old.example'],
            'jane@old.example',
            false,
            '/@old\.example$/i'
        );

        self::assertSame(['jane@old.example'], $addresses);
    }

    public function testKeepsOtherFieldsAsUserData(): void
    {
        self::assertSame(
            [
                'name' => 'Jane Doe',
                'email' => 'jane@example.com',
                'ID' => 'dWlkPWphbmU',
                'organization' => 'ACME',
            ],
            identity_from_directory::user_data(self::RECORD, true)
        );
    }

    public function testKeepsProxyAddressesAsUserDataWhenNotHandled(): void
    {
        $userData = identity_from_directory::user_data(['email' => 'jane@xn--mller-kva.example', 'proxyaddresses' => 'x'], false);

        self::assertSame(['name' => '', 'email' => 'jane@müller.example', 'proxyaddresses' => 'x'], $userData);
    }
}
