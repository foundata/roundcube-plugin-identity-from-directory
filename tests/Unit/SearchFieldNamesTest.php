<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class SearchFieldNamesTest extends TestCase
{
    private const FIELDMAP = [
        'name' => 'displayName',
        'email' => 'mail',
        'email:other' => 'mailLocalAddress',
        'organization' => 'company',
        'username' => 'sAMAccountName',
    ];

    /**
     * @dataProvider searchFields
     *
     * @param string|list<string> $searchFields
     * @param list<string> $names
     * @param list<string> $unknown
     */
    public function testResolvesSearchFieldsToFieldNames($searchFields, array $names, array $unknown): void
    {
        self::assertSame(
            [$names, $unknown],
            identity_from_directory::search_field_names($searchFields, self::FIELDMAP)
        );
    }

    /**
     * @return array<string, array{0: string|list<string>, 1: list<string>, 2: list<string>}>
     */
    public static function searchFields(): array
    {
        return [
            'attributes' => [['mail', 'sAMAccountName'], ['email', 'username'], []],
            'attributes in other case' => [['MAIL', 'samaccountname'], ['email', 'username'], []],
            'field names' => [['email', 'username'], ['email', 'username'], []],
            'attribute of a subtype' => [['mailLocalAddress'], ['email'], []],
            'duplicates once' => [['mail', 'email', 'mailLocalAddress'], ['email'], []],
            'one field as string' => ['sAMAccountName', ['username'], []],
            'unknown attribute' => [['cn', 'mail'], ['email'], ['cn']],
            'nothing' => [[], [], []],
        ];
    }
}
