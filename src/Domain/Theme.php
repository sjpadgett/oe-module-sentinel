<?php

/**
 * Colour theme for the Sentinel pages, chosen in Settings.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Domain;

enum Theme: string
{
    case OpenEmr = 'openemr';
    case Light = 'light';
    case Dark = 'dark';
    case Device = 'device';

    /**
     * The stored setting as a theme; the OpenEMR theme when nothing valid is stored.
     */
    public static function fromSetting(?string $value): self
    {
        return self::tryFrom($value ?? '') ?? self::OpenEmr;
    }

    public function label(): string
    {
        return match ($this) {
            self::OpenEmr => 'Follow the OpenEMR theme',
            self::Light => 'Light',
            self::Dark => 'Dark',
            self::Device => 'Match the device setting',
        };
    }
}
