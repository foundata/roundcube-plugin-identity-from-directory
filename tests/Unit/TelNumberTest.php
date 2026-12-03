<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class TelNumberTest extends TestCase
{
    /**
     * @dataProvider numbers
     */
    public function testReducesThePhoneNumberForTelUrls(string $number, string $expected): void
    {
        self::assertSame($expected, identity_from_directory::tel_number($number));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function numbers(): array
    {
        return [
            'trunk prefix after country code' => ['+49 (0)30 1234-567', '+49301234567'],
            'trunk prefix without spaces' => ['+49(0)30 1234', '+49301234'],
            'trunk prefix with spaces inside' => ['+44 ( 0 ) 20 7946 0000', '+442079460000'],
            'three-digit country code' => ['+353 (0)1 234 5678', '+35312345678'],
            'leading whitespace' => [' +49 (0)30 1234', '+49301234'],
            'no trunk prefix' => ['+49 30 1234-567', '+49301234567'],
            'area code in parentheses' => ['+49 (30) 12345-9', '+4930123459'],
            'national number' => ['030 1234-567', '0301234567'],
            'trunk prefix without country code' => ['(0)30 1234', '0301234'],
            'trunk prefix later in the number' => ['+49 30 (0)1234', '+493001234'],
            'empty' => ['', ''],
        ];
    }
}
