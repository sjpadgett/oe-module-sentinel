<?php

/**
 * Writes a pull request report as GitHub Markdown, for a job summary or a comment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\OncFindingData;
use OpenEMR\Modules\Sentinel\Rules\RulePack;

final class MarkdownReport
{
    /** Finds the comment to update on the next push. */
    public const MARKER = '<!-- sentinel-impact -->';

    /** GitHub refuses a comment over 65,536 characters. */
    private const MAX_LENGTH = 60000;

    /**
     * @param list<string> $intro lines to put under the heading, already Markdown
     */
    public static function render(ReviewReport $report, array $intro = []): string
    {
        $text = self::build($report, 10, $intro);
        return strlen($text) <= self::MAX_LENGTH ? $text : self::build($report, 2, $intro);
    }

    /**
     * Text from a pull request, such as its title, as a code span that cannot end early, start a line or mention a person.
     */
    public static function code(string $value): string
    {
        return self::codes([$value], 1);
    }

    /**
     * @param int          $limit items listed for each rule
     * @param list<string> $intro
     */
    private static function build(ReviewReport $report, int $limit, array $intro): string
    {
        $lines = [self::MARKER, '## Clinical safety and certification impact', '', ...$intro];
        if ($report->rules === []) {
            $lines[] = 'No rule covers anything this pull request changes.';
            $lines[] = '';
        }
        foreach ($report->modes() as $mode) {
            $rules = $report->forMode($mode);
            if ($rules !== []) {
                $lines = [...$lines, ...self::mode($mode, $rules, $limit)];
            }
        }
        if ($report->tables !== []) {
            $lines[] = '**Tables created, altered or dropped:** ' . self::codes($report->tables, 30);
            $lines[] = '';
        }
        if ($report->unplaced !== []) {
            $lines[] = '**Check by hand.** These statements write to a watched table without naming the item, so no rule could be matched: ' . self::codes($report->unplaced, $limit);
            $lines[] = '';
        }
        $lines[] = sprintf('%d file(s) changed; %d outside the code Sentinel watches (tests, documentation, build files).', $report->files, $report->unwatched);
        foreach ($report->uncovered as $mode => $paths) {
            $lines[] = '';
            $lines[] = sprintf('<details><summary>%d watched file(s) no %s rule covers</summary>', count($paths), self::html(ModeId::from($mode)->label()));
            $lines[] = '';
            $lines[] = self::codes($paths, $limit * 2);
            $lines[] = '';
            $lines[] = '</details>';
        }
        $lines[] = '';
        $lines[] = '<sub>Matched by file path and database item against ' . self::html(implode(', ', array_map(static fn (RulePack $p): string => $p->name . ' v' . $p->version, $report->packs)))
            . '. This lists what to review. It does not say whether the change is safe: a clinical safety officer or certification lead decides that.</sub>';
        return implode("\n", $lines) . "\n";
    }

    /**
     * @param non-empty-list<RuleImpact> $rules most severe first
     * @return list<string>
     */
    private static function mode(ModeId $mode, array $rules, int $limit): array
    {
        $onc = $mode === ModeId::UsOnc;
        $lines = ['### ' . self::html($mode->label()) . ($onc ? ': certified criteria and clinical safety' : ': clinical safety'), ''];
        if ($onc) {
            $criteria = array_unique(array_merge(...array_map(static fn (RuleImpact $r): array => $r->criteria, $rules)));
            usort($criteria, strnatcmp(...));
            $lines[] = '**Criteria to consider:** ' . self::html($criteria === [] ? 'none' : implode(', ', $criteria));
            $lines[] = '';
            $guides = OncFindingData::saferNamesFor(array_merge(...array_map(static fn (RuleImpact $r): array => $r->safer, $rules)));
            if ($guides !== []) {
                $lines[] = '**SAFER Guides to review:** ' . self::html(implode(', ', $guides));
                $lines[] = '';
            }
        }
        $lines[] = $onc ? '| Rule | Suggested severity | Criteria | Hazard to consider | Check or re-test |' : '| Rule | Suggested severity | Hazard to consider |';
        $lines[] = $onc ? '|---|---|---|---|---|' : '|---|---|---|';
        foreach ($rules as $r) {
            $guides = OncFindingData::saferNamesFor($r->safer);
            $cells = $onc
                ? [
                    self::cell($r->rule->suggestedSeverity->label()),
                    self::cell(implode(', ', $r->criteria)),
                    self::cell($r->rule->suggestedHazard),
                    self::cell($r->obligation) . ($r->sedReview ? ' *SED evidence (g)(3).*' : '') . ($guides !== [] ? ' *SAFER: ' . self::cell(implode('; ', $guides)) . '.*' : ''),
                ]
                : [self::cell($r->rule->suggestedSeverity->label()), self::cell($r->rule->suggestedHazard)];
            $lines[] = '| **' . self::cell($r->rule->title) . '**<br>' . $r->rule->id . ' | ' . implode(' | ', $cells) . ' |';
        }
        $lines[] = '';
        $lines[] = '<details><summary>What triggered each rule</summary>';
        $lines[] = '';
        foreach ($rules as $r) {
            $lines[] = '- ' . $r->rule->id . ': ' . self::codes($r->items, $limit);
        }
        $lines[] = '';
        $lines[] = '</details>';
        $lines[] = '';
        return $lines;
    }

    /**
     * Names from the pull request as code spans. Whoever opened it chose them, so
     * nothing in one may end the span, start a line or mention a person.
     *
     * @param list<string> $values
     */
    private static function codes(array $values, int $limit): string
    {
        $shown = array_map(
            static fn (string $v): string => '`' . (preg_replace('/[^\x20-\x5f\x61-\x7e]/', '?', substr($v, 0, 200)) ?? '?') . '`',
            array_slice($values, 0, $limit),
        );
        $more = count($values) - count($shown);
        return implode(', ', $shown) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n", "\r"], ['\\|', ' ', ' '], self::html($text));
    }

    private static function html(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }
}
