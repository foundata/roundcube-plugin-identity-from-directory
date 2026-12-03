<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class ReplacePlaceholdersTest extends TestCase
{
    private const FIELD_NAMES = ['name', 'email', 'organization', 'phone', 'fax', 'department'];

    /**
     * @param array<string, string|list<string>> $userData
     * @param array<string, string|list<string>> $fallbackValues
     * @param array<string, int|string> $identityRecord
     */
    private static function replace(
        string $template,
        string $email = 'jane@example.com',
        array $userData = [],
        array $fallbackValues = [],
        array $identityRecord = []
    ): string {
        return identity_from_directory::replace_placeholders(
            $template,
            self::FIELD_NAMES,
            $email,
            $userData,
            $fallbackValues,
            $identityRecord
        );
    }

    public function testProvidesRawHtmlAndUrlValues(): void
    {
        self::assertSame(
            'Jane "J" <Doe> & Co | Jane "J" &lt;Doe&gt; &amp; Co | Jane+%22J%22+%3CDoe%3E+%26+Co',
            self::replace('%name% | %name_html% | %name_url%', 'jane@example.com', ['name' => 'Jane "J" <Doe> & Co'])
        );
    }

    public function testUsesTheAddressOfTheIdentityForEmail(): void
    {
        self::assertSame(
            'j.doe@müller.example <a href="mailto:j.doe%40xn--mller-kva.example">',
            self::replace(
                '%email_html% <a href="mailto:%email_url%">',
                'j.doe@müller.example',
                ['email' => 'jane@example.com']
            )
        );
    }

    public function testKeepsOnlyPlusAndDigitsInPhoneAndFaxUrls(): void
    {
        self::assertSame(
            'tel:%2B49301234567 tel:%2B4930123459 +49 30 1234-567',
            self::replace(
                'tel:%phone_url% tel:%fax_url% %phone%',
                'jane@example.com',
                ['phone' => '+49 30 1234-567', 'fax' => '+49 (30) 12345-9']
            )
        );
    }

    public function testPrefersDirectoryOverFallbackOverIdentityRecord(): void
    {
        self::assertSame(
            'Directory Inc. / Fallback Dept. / jdoe',
            self::replace(
                '%organization% / %department% / %name%',
                'jane@example.com',
                ['organization' => 'Directory Inc.', 'department' => '', 'name' => ''],
                ['organization' => 'Fallback Inc.', 'department' => 'Fallback Dept.'],
                ['organization' => 'Record Inc.', 'name' => 'jdoe']
            )
        );
    }

    public function testDropsTheTrunkPrefixAfterTheCountryCodeInPhoneUrls(): void
    {
        self::assertSame(
            'tel:%2B49301234567 +49 (0)30 1234-567',
            self::replace('tel:%phone_url% %phone%', 'jane@example.com', ['phone' => '+49 (0)30 1234-567'])
        );
    }

    public function testUsesTheFirstValueOfAFieldWithSeveralValues(): void
    {
        self::assertSame(
            'Sales | +49 30 1234-567 | tel:%2B49301234567 | First Inc.',
            self::replace(
                '%department% | %phone_html% | tel:%phone_url% | %organization%',
                'jane@example.com',
                ['department' => ['Sales', 'Marketing'], 'phone' => ['+49 30 1234-567', '+49 30 7654-321']],
                ['organization' => ['First Inc.', 'Second Inc.']]
            )
        );
    }

    public function testLeavesPlaceholdersWithoutValueAndUnknownFieldsAsWritten(): void
    {
        self::assertSame(
            'fax: %fax%, web: %website%',
            self::replace('fax: %fax%, web: %website%', 'jane@example.com', ['website' => 'https://example.com/'])
        );
    }
}
