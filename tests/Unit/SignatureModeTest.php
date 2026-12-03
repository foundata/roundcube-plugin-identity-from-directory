<?php

// SPDX-FileCopyrightText: foundata GmbH <https://foundata.com>
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Foundata\IdentityFromDirectory\Tests\Unit;

use identity_from_directory;
use PHPUnit\Framework\TestCase;

final class SignatureModeTest extends TestCase
{
    /**
     * @dataProvider settings
     *
     * @param mixed $mode
     * @param mixed $updateSignatures
     */
    public function testDeterminesTheMode($mode, $updateSignatures, ?string $expected): void
    {
        self::assertSame($expected, identity_from_directory::signature_mode($mode, $updateSignatures));
    }

    /**
     * @return array<string, array{0: mixed, 1: mixed, 2: string|null}>
     */
    public static function settings(): array
    {
        return [
            'always' => ['always', false, 'always'],
            'if_empty' => ['if_empty', true, 'if_empty'],
            'never' => ['never', true, 'never'],
            'other case and whitespace' => [' If_Empty ', true, 'if_empty'],
            'missing, deprecated switch on' => [null, true, 'always'],
            'missing, deprecated switch off' => [null, false, 'never'],
            'missing, deprecated switch missing' => [null, null, 'never'],
            'empty, deprecated switch on' => ['', true, 'always'],
            'whitespace, deprecated switch off' => [' ', false, 'never'],
            'unknown' => ['sometimes', true, null],
            'hyphen instead of underscore' => ['if-empty', true, null],
            'boolean' => [true, true, null],
        ];
    }

    /**
     * @dataProvider decisions
     */
    public function testDecidesWhetherToWriteTheSignature(
        string $mode,
        bool $isNew,
        string $currentSignature,
        bool $expected
    ): void {
        self::assertSame(
            $expected,
            identity_from_directory::should_write_signature($mode, $isNew, $currentSignature)
        );
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2: string, 3: bool}>
     */
    public static function decisions(): array
    {
        return [
            'always, new identity' => ['always', true, '', true],
            'always, own signature' => ['always', false, '<p>Mine</p>', true],
            'if_empty, new identity' => ['if_empty', true, '', true],
            'if_empty, no signature' => ['if_empty', false, '', true],
            'if_empty, only whitespace' => ['if_empty', false, " \n", true],
            'if_empty, own signature' => ['if_empty', false, '<p>Mine</p>', false],
            'never, new identity' => ['never', true, '', false],
            'never, no signature' => ['never', false, '', false],
        ];
    }
}
