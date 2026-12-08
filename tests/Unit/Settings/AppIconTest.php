<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Likivik
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\OcrFlow\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Nextcloud's app-icon convention is colour-coded: app.svg is white because it
 * sits on the primary-colour app menu, while app-dark.svg is black because the
 * settings sidebar inverts it in dark mode. Swapping the two makes the section
 * icon disappear: white on a white sidebar, black on a black one.
 */
class AppIconTest extends TestCase
{
    public function testTheDefaultIconIsWhite(): void
    {
        $this->assertSame(['#ffffff'], $this->colours('app.svg'));
    }

    public function testTheDarkIconIsBlack(): void
    {
        $this->assertSame(['#000000'], $this->colours('app-dark.svg'));
    }

    /**
     * @return list<string>
     */
    private function colours(string $file): array
    {
        $path = dirname(__DIR__, 3) . '/img/' . $file;
        $this->assertFileExists($path);

        preg_match_all('/(?:fill|stroke)="(#[0-9a-f]{6})"/i', (string) file_get_contents($path), $matches);
        $colours = array_values(array_unique(array_map('strtolower', $matches[1])));
        sort($colours);

        return $colours;
    }
}
