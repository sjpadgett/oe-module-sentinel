<?php

/**
 * Tests for the DCB0129/DCB0160 risk matrix.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Isolated;

use OpenEMR\Modules\Sentinel\Domain\Likelihood;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Workflow\RiskMatrix;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RiskMatrixTest extends TestCase
{
    /**
     * @return array<string, array{Severity, Likelihood, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function ratingProvider(): array
    {
        return [
            'minor, very low' => [Severity::Minor, Likelihood::VeryLow, 1],
            'catastrophic, very high' => [Severity::Catastrophic, Likelihood::VeryHigh, 5],
            'considerable, low' => [Severity::Considerable, Likelihood::Low, 2],
            'major, medium' => [Severity::Major, Likelihood::Medium, 3],
            'major, high' => [Severity::Major, Likelihood::High, 4],
            'minor, very high' => [Severity::Minor, Likelihood::VeryHigh, 3],
            'catastrophic, very low' => [Severity::Catastrophic, Likelihood::VeryLow, 3],
            'catastrophic, low' => [Severity::Catastrophic, Likelihood::Low, 4],
        ];
    }

    #[DataProvider('ratingProvider')]
    public function testRating(Severity $severity, Likelihood $likelihood, int $expected): void
    {
        self::assertSame($expected, RiskMatrix::rating($severity, $likelihood));
    }

    public function testRatingNeverDecreasesWithSeverityOrLikelihood(): void
    {
        foreach (Likelihood::cases() as $likelihood) {
            $previous = 0;
            foreach (Severity::cases() as $severity) {
                $rating = RiskMatrix::rating($severity, $likelihood);
                self::assertGreaterThanOrEqual($previous, $rating);
                $previous = $rating;
            }
        }
        foreach (Severity::cases() as $severity) {
            $previous = 0;
            foreach (Likelihood::cases() as $likelihood) {
                $rating = RiskMatrix::rating($severity, $likelihood);
                self::assertGreaterThanOrEqual($previous, $rating);
                $previous = $rating;
            }
        }
    }

    public function testAcceptability(): void
    {
        self::assertTrue(RiskMatrix::isAcceptable(3));
        self::assertFalse(RiskMatrix::isAcceptable(4));
        self::assertTrue(RiskMatrix::needsJustification(3));
        self::assertFalse(RiskMatrix::needsJustification(2));
        self::assertSame('Unacceptable; controls needed before use', RiskMatrix::describe(5));
    }

    public function testTableListsVeryHighFirst(): void
    {
        $table = RiskMatrix::table();
        self::assertCount(5, $table);
        self::assertSame(Likelihood::VeryHigh, $table[0]['likelihood']);
        self::assertSame([3, 4, 4, 5, 5], $table[0]['ratings']);
        self::assertSame([1, 1, 2, 2, 3], $table[4]['ratings']);
    }
}
