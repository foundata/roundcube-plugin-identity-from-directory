<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

/**
 * Stand-in for the IDN conversions of Roundcube's rcube_utils.
 *
 * Roundcube converts the domain part of an address with the intl extension.
 * This test double knows the domains the tests use instead, so the tests check
 * that the plugin applies the conversion, not the conversion itself.
 */
class rcube_utils
{
    /** @var array<string, string> ASCII-compatible encoding => Unicode */
    private const DOMAINS = [
        'xn--mller-kva.example' => 'müller.example',
    ];

    public static function idn_to_utf8(string $str): string
    {
        return self::convert($str, self::DOMAINS);
    }

    public static function idn_to_ascii(string $str): string
    {
        return self::convert($str, array_flip(self::DOMAINS));
    }

    /**
     * @param array<string, string> $domains
     */
    private static function convert(string $input, array $domains): string
    {
        $at = strpos($input, '@');
        $user = $at === false ? '' : substr($input, 0, $at + 1);
        $domain = $at === false ? $input : substr($input, $at + 1);
        $key = mb_strtolower($domain, 'UTF-8');
        return $user . (array_key_exists($key, $domains) ? $domains[$key] : $domain);
    }
}
