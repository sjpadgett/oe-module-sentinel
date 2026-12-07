<?php

/**
 * What a change means for the product's ONC certification.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\UsOnc;

enum CertificationImpact: string
{
    /** The change cannot affect how a certified criterion behaves. */
    case None = 'none';
    /** The affected criteria must be re-tested and pass before sign-off. */
    case Retest = 'retest';
    /** Re-test, and tell the ONC-Authorized Certification Body (ONC-ACB) about the change. */
    case RetestNotify = 'retest_notify';

    public function label(): string
    {
        return match ($this) {
            self::None => 'No certification impact',
            self::Retest => 'Re-test affected criteria',
            self::RetestNotify => 'Re-test and notify the ONC-ACB',
        };
    }

    public function needsRetest(): bool
    {
        return match ($this) {
            self::None => false,
            self::Retest, self::RetestNotify => true,
        };
    }
}
