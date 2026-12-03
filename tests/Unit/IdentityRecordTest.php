<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class IdentityRecordTest extends TestCase
{
    public function testBuildsTheRecordFromTheUserData(): void
    {
        self::assertSame(
            [
                'user_id' => 7,
                'standard' => 1,
                'name' => 'Jane Doe',
                'email' => 'jane@example.com',
                'organization' => 'ACME',
            ],
            identity_from_directory::identity_record(
                7,
                'jdoe',
                'jane@example.com',
                true,
                ['name' => 'Jane Doe', 'email' => 'jane@example.com', 'organization' => 'ACME']
            )
        );
    }

    public function testTakesTheFirstOrganizationOfSeveral(): void
    {
        $record = identity_from_directory::identity_record(
            7,
            'jdoe',
            'jane@example.com',
            true,
            ['name' => 'Jane Doe', 'organization' => ['First Inc.', 'Second Inc.']]
        );

        self::assertSame('First Inc.', $record['organization']);
    }

    public function testUsesItsOwnNameIfGiven(): void
    {
        $record = identity_from_directory::identity_record(7, 'jdoe', 'press@example.com', false, ['name' => 'Jane Doe'], 'Press');

        self::assertSame('Press', $record['name']);
    }

    public function testFallsBackToTheUsernameAndAnEmptyOrganization(): void
    {
        $record = identity_from_directory::identity_record(7, 'jdoe', 'jane.alias@example.com', false, ['name' => '']);

        self::assertSame(0, $record['standard']);
        self::assertSame('jdoe', $record['name']);
        self::assertSame('', $record['organization']);
    }

    /**
     * @dataProvider identities
     *
     * @param list<array{identity_id: string, email: string}> $identities
     * @param int|string $expected
     */
    public function testFindsTheExistingIdentityOfAnAddress(string $email, array $identities, $expected): void
    {
        self::assertSame($expected, identity_from_directory::find_identity_id($email, $identities));
    }

    /**
     * @return array<string, array{0: string, 1: list<array{identity_id: string, email: string}>, 2: int|string}>
     */
    public static function identities(): array
    {
        $identities = [
            ['identity_id' => '3', 'email' => 'Jane@Example.com'],
            ['identity_id' => '5', 'email' => 'jane@xn--mller-kva.example'],
            ['identity_id' => '9', 'email' => 'jane@example.com'],
        ];
        return [
            'first match, other case' => ['jane@example.com', $identities, '3'],
            'Punycode' => ['jane@müller.example', $identities, '5'],
            'none' => ['john@example.com', $identities, 0],
            'no identities' => ['jane@example.com', [], 0],
        ];
    }
}
