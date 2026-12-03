<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use identity_from_directory_ldap_backend;
use PHPUnit\Framework\TestCase;

final class GroupIdentitiesTest extends TestCase
{
    private const BASE = 'DC=contoso,DC=com';

    /**
     * @return array<string, mixed>
     */
    private static function setting(): array
    {
        return [
            'base_dn' => 'OU=Mail,OU=Groups,DC=contoso,DC=com',
            'member_filter' => '(&(objectClass=group)(member:1.2.840.113556.1.4.1941:=%dn))',
            'rules' => [
                [
                    'group_regex' => '/^MailListSendAs_(.+)$/i',
                    'lookup_filter' => '(&(objectClass=group)(cn=MailList_$1))',
                    'address_attribute' => 'mail',
                    'name_attribute' => 'displayName',
                ],
                [
                    'group_regex' => '/^MailShareSendAs_(.+)$/i',
                    'lookup_filter' => '(&(objectCategory=person)(sAMAccountName=$1))',
                    'lookup_base_dn' => 'OU=Shared,DC=contoso,DC=com',
                    'address_attribute' => 'mail',
                ],
                [
                    'group_regex' => '/^MailList_.+$/i',
                    'address_attribute' => 'mail',
                    'name_attribute' => 'description',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(): array
    {
        [$settings, $error] = identity_from_directory::group_settings(self::setting(), self::BASE);
        self::assertSame('', $error);
        self::assertIsArray($settings);
        return $settings;
    }

    public function testNormalizesTheSetting(): void
    {
        $settings = self::settings();

        self::assertSame('none', $settings['signature']);
        self::assertSame(['cn', 'mail', 'description'], $settings['group_attributes']);
        self::assertSame(
            [
                'group_regex' => '/^MailListSendAs_(.+)$/i',
                'address_attribute' => 'mail',
                'lookup_filter' => '(&(objectClass=group)(cn=MailList_$1))',
                'name_attribute' => 'displayName',
                'lookup_base_dn' => self::BASE,
            ],
            $settings['rules'][0]
        );
        self::assertSame('OU=Shared,DC=contoso,DC=com', $settings['rules'][1]['lookup_base_dn']);
        self::assertSame('', $settings['rules'][1]['name_attribute']);
    }

    /**
     * @dataProvider invalidSettings
     *
     * @param mixed $setting
     */
    public function testRejectsAnInvalidSetting($setting, string $reason, string $defaultBase = self::BASE): void
    {
        self::assertSame([null, $reason], identity_from_directory::group_settings($setting, $defaultBase));
    }

    /**
     * @return iterable<string, array{0: mixed, 1: string, 2?: string}>
     */
    public static function invalidSettings(): iterable
    {
        $valid = self::setting();
        yield 'no array' => ['OU=Mail', 'not an array'];
        yield 'no base_dn' => [array_diff_key($valid, ['base_dn' => true]), 'base_dn is missing'];
        yield 'member filter without %dn' => [
            array_merge($valid, ['member_filter' => '(objectClass=group)']),
            'member_filter does not contain %dn',
        ];
        yield 'unknown signature' => [
            array_merge($valid, ['signature' => 'always']),
            'signature is neither \'none\' nor \'template\'',
        ];
        yield 'no rules' => [array_merge($valid, ['rules' => []]), 'rules are missing'];
        yield 'rule without address attribute' => [
            array_merge($valid, ['rules' => [['group_regex' => '/^x$/']]]),
            'rule 1: address_attribute is missing',
        ];
        yield 'lookup without any base' => [
            array_merge($valid, ['rules' => [['group_regex' => '/^x$/', 'lookup_filter' => '(cn=$0)', 'address_attribute' => 'mail']]]),
            'rule 1: no base DN for the lookup',
            '',
        ];
        yield 'rule not an array' => [array_merge($valid, ['rules' => ['/^x$/']]), 'rule 1 is not an array'];
        yield 'attribute not a string' => [
            array_merge($valid, ['rules' => [['group_regex' => '/^x$/', 'address_attribute' => ['mail']]]]),
            'rule 1: address_attribute is not a string',
        ];
    }

    public function testAcceptsATemplateSignature(): void
    {
        $setting = array_merge(self::setting(), ['signature' => ' Template ']);
        [$settings] = identity_from_directory::group_settings($setting, self::BASE);

        self::assertIsArray($settings);
        self::assertSame('template', $settings['signature']);
    }

    public function testRejectsAnInvalidGroupRegexWithPcreMessage(): void
    {
        $setting = array_merge(self::setting(), ['rules' => [['group_regex' => '/^(x$/', 'address_attribute' => 'mail']]]);
        [$settings, $reason] = identity_from_directory::group_settings($setting, self::BASE);

        self::assertNull($settings);
        self::assertStringStartsWith('rule 1: group_regex is invalid (preg_match(): Compilation failed', $reason);
    }

    /**
     * @dataProvider groupNames
     *
     * @param list<string>|null $captures
     */
    public function testMatchesTheFirstRuleForAGroupName(string $groupName, ?int $rule, ?array $captures): void
    {
        $settings = self::settings();
        $match = identity_from_directory::match_group_rule($groupName, $settings['rules']);

        if ($rule === null) {
            self::assertNull($match);
            return;
        }
        self::assertIsArray($match);
        self::assertSame($settings['rules'][$rule], $match[0]);
        self::assertSame($captures, $match[1]);
    }

    /**
     * @return array<string, array{0: string, 1: int|null, 2: list<string>|null}>
     */
    public static function groupNames(): array
    {
        return [
            'list' => ['MailListSendAs_press', 0, ['MailListSendAs_press', 'press']],
            'other case' => ['maillistsendas_Press', 0, ['maillistsendas_Press', 'Press']],
            'shared mailbox' => ['MailShareSendAs_team.info', 1, ['MailShareSendAs_team.info', 'team.info']],
            'group with its own address' => ['MailList_press', 2, ['MailList_press']],
            'no rule' => ['Staff', null, null],
            'empty name' => ['', null, null],
        ];
    }

    /**
     * @dataProvider captures
     * @requires extension ldap
     *
     * @param list<string> $captures
     */
    public function testEscapesCapturesInTheLookupFilter(string $template, array $captures, string $expected): void
    {
        self::assertSame($expected, identity_from_directory::lookup_filter($template, $captures));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>, 2: string}>
     */
    public static function captures(): array
    {
        $template = '(&(objectClass=group)(cn=MailList_$1))';
        return [
            'plain' => [$template, ['MailListSendAs_press', 'press'], '(&(objectClass=group)(cn=MailList_press))'],
            'asterisk' => [$template, ['x', '*'], '(&(objectClass=group)(cn=MailList_\2a))'],
            'parentheses closing the filter' => [
                $template,
                ['x', 'x)(cn=*'],
                '(&(objectClass=group)(cn=MailList_x\29\28cn=\2a))',
            ],
            'backslash' => [$template, ['x', 'a\\b'], '(&(objectClass=group)(cn=MailList_a\5cb))'],
            'NUL' => [$template, ['x', "a\0b"], '(&(objectClass=group)(cn=MailList_a\00b))'],
            'whole match and two groups' => [
                '(|(cn=$0)(sn=$2)(uid=$1))',
                ['MailShare_a', 'a', 'b*'],
                '(|(cn=MailShare_a)(sn=b\2a)(uid=a))',
            ],
            'reference to a missing group' => ['(cn=x$3)', ['x', 'a'], '(cn=x)'],
            'UTF-8 stays' => ['(cn=$1)', ['x', 'Müller'], '(cn=Müller)'],
        ];
    }

    /**
     * @requires extension ldap
     */
    public function testEscapesTheUserDnInTheMemberFilter(): void
    {
        self::assertSame(
            '(&(objectClass=group)(member=CN=Doe\5c, Jane \28Sales\29,OU=People,DC=contoso,DC=com))',
            identity_from_directory::member_filter(
                '(&(objectClass=group)(member=%dn))',
                'CN=Doe\\, Jane (Sales),OU=People,DC=contoso,DC=com'
            )
        );
    }

    /**
     * @dataProvider lookups
     *
     * @param list<array<string, list<string>>>|null $entries
     */
    public function testDecidesTheAddressOfAGroup(int $rule, ?array $entries, string $status, string $email, string $name): void
    {
        $settings = self::settings();
        $decision = identity_from_directory::group_address('G', $settings['rules'][$rule], $entries);

        self::assertSame([$status, $email, $name], [$decision['status'], $decision['email'], $decision['name']]);
        self::assertNotSame('', $decision['message']);
    }

    /**
     * @return array<string, array{0: int, 1: list<array<string, list<string>>>|null, 2: string, 3: string, 4: string}>
     */
    public static function lookups(): array
    {
        $list = ['dn' => ['CN=MailList_press,OU=Mail'], 'mail' => ['press@contoso.com'], 'displayname' => ['Press']];
        return [
            'one object' => [0, [$list], 'granted', 'press@contoso.com', 'Press'],
            'IDN address' => [0, [['mail' => ['press@xn--mller-kva.example']]], 'granted', 'press@müller.example', ''],
            'rule without name attribute' => [1, [$list], 'granted', 'press@contoso.com', ''],
            'group itself' => [2, [['mail' => [' list@contoso.com '], 'description' => ['List']]], 'granted', 'list@contoso.com', 'List'],
            'no object' => [0, [], 'none', '', ''],
            'object without address' => [0, [['dn' => ['CN=x'], 'displayname' => ['X']]], 'none', '', ''],
            'value without @' => [0, [['mail' => ['press']]], 'none', '', ''],
            'several objects' => [0, [$list, $list], 'failed', '', ''],
            'failed lookup' => [0, null, 'failed', '', ''],
        ];
    }

    public function testAddsOnlyNewAndNotExcludedGroupAddresses(): void
    {
        $granted = [
            ['email' => 'JANE@contoso.com', 'name' => '', 'group' => 'A'],
            ['email' => 'press@contoso.com', 'name' => 'Press', 'group' => 'B'],
            ['email' => 'info@old.example', 'name' => '', 'group' => 'C'],
            ['email' => 'Press@contoso.com', 'name' => 'Other', 'group' => 'D'],
        ];
        [$accepted, $messages] = identity_from_directory::add_group_addresses(
            ['jane@contoso.com'],
            $granted,
            '/@old\.example$/i'
        );

        self::assertSame([$granted[1]], $accepted);
        self::assertCount(3, $messages);
    }

    public function testReadsTheFirstValueOfAnAttribute(): void
    {
        $entry = ['mail' => ['a@contoso.com', 'b@contoso.com'], 'cn' => []];

        self::assertSame('a@contoso.com', identity_from_directory::first_entry_value($entry, 'Mail'));
        self::assertSame('', identity_from_directory::first_entry_value($entry, 'cn'));
        self::assertSame('', identity_from_directory::first_entry_value($entry, 'displayName'));
        self::assertSame('', identity_from_directory::first_entry_value($entry, ''));
    }

    public function testConvertsTheResultOfLdapGetEntries(): void
    {
        $result = [
            'count' => 1,
            0 => [
                'dn' => 'CN=MailList_press,OU=Mail,DC=contoso,DC=com',
                'count' => 2,
                0 => 'cn',
                'cn' => ['count' => 1, 0 => 'MailList_press'],
                1 => 'mail',
                'mail' => ['count' => 2, 0 => 'press@contoso.com', 1 => 'presse@contoso.com'],
            ],
        ];

        self::assertSame(
            [[
                'dn' => ['CN=MailList_press,OU=Mail,DC=contoso,DC=com'],
                'cn' => ['MailList_press'],
                'mail' => ['press@contoso.com', 'presse@contoso.com'],
            ]],
            identity_from_directory_ldap_backend::entries_from_result($result)
        );
        self::assertSame([], identity_from_directory_ldap_backend::entries_from_result(['count' => 0]));
    }
}
