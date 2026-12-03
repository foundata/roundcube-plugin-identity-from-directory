<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class EmailInArrayTest extends TestCase
{
    /**
     * @dataProvider sameAddresses
     *
     * @param list<string> $haystack
     */
    public function testFindsTheSameAddress(string $needle, array $haystack): void
    {
        self::assertTrue(identity_from_directory::email_in_array($needle, $haystack));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function sameAddresses(): array
    {
        return [
            'same spelling' => ['jane@example.com', ['john@example.com', 'jane@example.com']],
            'other case' => ['Jane.Doe@Example.COM', ['jane.doe@example.com']],
            'non-ASCII case' => ['ÄNNE@example.com', ['änne@example.com']],
            'surrounding whitespace' => [' jane@example.com', ['jane@example.com ']],
            'Punycode needle' => ['jane@xn--mller-kva.example', ['jane@müller.example']],
            'Punycode in haystack' => ['jane@müller.example', ['jane@XN--MLLER-KVA.example']],
        ];
    }

    /**
     * @dataProvider otherAddresses
     *
     * @param list<string> $haystack
     */
    public function testDoesNotFindAnotherAddress(string $needle, array $haystack): void
    {
        self::assertFalse(identity_from_directory::email_in_array($needle, $haystack));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function otherAddresses(): array
    {
        return [
            'other local part' => ['jane@example.com', ['john@example.com']],
            'other domain' => ['jane@example.com', ['jane@example.net']],
            'empty haystack' => ['jane@example.com', []],
        ];
    }
}
