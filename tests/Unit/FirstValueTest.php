<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class FirstValueTest extends TestCase
{
    /**
     * @dataProvider records
     *
     * @param array<string, mixed> $record
     */
    public function testReturnsTheFirstValueOrAnEmptyString(array $record, string $expected): void
    {
        self::assertSame($expected, identity_from_directory::first_value($record, 'email'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function records(): array
    {
        return [
            'single value' => [['email' => 'jane@example.com'], 'jane@example.com'],
            'several values' => [['email' => ['jane@example.com', 'j.doe@example.com']], 'jane@example.com'],
            'list not starting at zero' => [['email' => [3 => 'jane@example.com']], 'jane@example.com'],
            'number' => [['email' => 42], '42'],
            'missing field' => [['name' => 'Jane Doe'], ''],
            'empty list' => [['email' => []], ''],
            'null' => [['email' => null], ''],
            'nested list' => [['email' => [['jane@example.com']]], ''],
        ];
    }
}
