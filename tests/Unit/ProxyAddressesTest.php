<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class ProxyAddressesTest extends TestCase
{
    /**
     * @dataProvider values
     *
     * @param string|list<string> $values
     * @param list<string> $addresses
     * @param list<string> $ignored
     */
    public function testTakesOnlySmtpEntriesAsAddresses($values, array $addresses, array $ignored): void
    {
        self::assertSame([$addresses, $ignored], identity_from_directory::proxy_addresses($values));
    }

    /**
     * @return array<string, array{0: string|list<string>, 1: list<string>, 2: list<string>}>
     */
    public static function values(): array
    {
        return [
            'one value as string' => ['smtp:jane@example.com', ['jane@example.com'], []],
            'primary and secondary' => [
                ['SMTP:jane@example.com', 'smtp:j.doe@example.net'],
                ['jane@example.com', 'j.doe@example.net'],
                [],
            ],
            'type in mixed case' => [['Smtp:jane@example.com'], ['jane@example.com'], []],
            'whitespace around value and address' => [[' smtp: jane@example.com '], ['jane@example.com'], []],
            'other types' => [
                [
                    'SMTP:jane@example.com',
                    'SIP:jane@example.com',
                    'X500:/o=Example/ou=Exchange/cn=Recipients/cn=jane',
                    'x400:c=DE;a= ;p=Example;o=Exchange;s=Doe;g=Jane;',
                    'EUM:1234;phone-context=example.com',
                ],
                ['jane@example.com'],
                [
                    'SIP:jane@example.com',
                    'X500:/o=Example/ou=Exchange/cn=Recipients/cn=jane',
                    'x400:c=DE;a= ;p=Example;o=Exchange;s=Doe;g=Jane;',
                    'EUM:1234;phone-context=example.com',
                ],
            ],
            'type similar to smtp' => [['smtps:jane@example.com'], [], ['smtps:jane@example.com']],
            'no type' => [['jane@example.com'], [], ['jane@example.com']],
            'smtp without address' => [['smtp:', 'smtp: '], [], ['smtp:', 'smtp:']],
            'empty values' => [['', ' '], [], []],
            'nothing' => [[], [], []],
        ];
    }
}
