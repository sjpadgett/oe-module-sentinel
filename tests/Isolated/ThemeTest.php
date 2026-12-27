<?php

/**
 * Theme setting parsing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Isolated;

use OpenEMR\Modules\Sentinel\Domain\Theme;
use PHPUnit\Framework\TestCase;

final class ThemeTest extends TestCase
{
    public function testStoredValuesParse(): void
    {
        self::assertSame(Theme::Dark, Theme::fromSetting('dark'));
        self::assertSame(Theme::Device, Theme::fromSetting('device'));
        self::assertSame(Theme::Light, Theme::fromSetting('light'));
        self::assertSame(Theme::OpenEmr, Theme::fromSetting('openemr'));
    }

    public function testMissingOrUnknownValueFollowsOpenEmr(): void
    {
        self::assertSame(Theme::OpenEmr, Theme::fromSetting(null));
        self::assertSame(Theme::OpenEmr, Theme::fromSetting(''));
        self::assertSame(Theme::OpenEmr, Theme::fromSetting('purple'));
    }

    public function testEveryThemeHasALabel(): void
    {
        foreach (Theme::cases() as $theme) {
            self::assertNotSame('', $theme->label());
        }
    }
}
