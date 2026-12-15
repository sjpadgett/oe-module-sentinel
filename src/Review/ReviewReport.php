<?php

/**
 * What a pull request changes, and the clinical safety and certification rules it triggers.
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
use OpenEMR\Modules\Sentinel\Rules\RulePack;

final readonly class ReviewReport
{
    /**
     * @param list<RulePack>              $packs     packs the change was checked against
     * @param list<RuleImpact>            $rules     most severe first
     * @param int                         $files     files the change touches
     * @param int                         $unwatched of those, files outside the code Sentinel watches (tests, documentation, build files)
     * @param array<string, list<string>> $uncovered mode => watched files no rule of that mode covers
     * @param list<string>                $tables    tables an upgrade script or the install schema creates, alters or drops
     * @param list<string>                $unplaced  SQL statements on a watched table that name no item, so no rule could be matched
     */
    public function __construct(
        public array $packs,
        public array $rules,
        public int $files,
        public int $unwatched,
        public array $uncovered,
        public array $tables,
        public array $unplaced,
    ) {
    }

    /**
     * @return list<RuleImpact>
     */
    public function forMode(ModeId $mode): array
    {
        return array_values(array_filter($this->rules, static fn (RuleImpact $r): bool => $r->pack->mode === $mode));
    }

    /**
     * Modes the change was checked against, in pack order.
     *
     * @return list<ModeId>
     */
    public function modes(): array
    {
        $out = [];
        foreach ($this->packs as $pack) {
            $out[$pack->mode->value] = $pack->mode;
        }
        return array_values($out);
    }

    public function toJson(): string
    {
        return json_encode([
            'packs' => array_map(static fn (RulePack $p): array => ['name' => $p->name, 'version' => $p->version, 'mode' => $p->mode->value, 'sha256' => $p->sha256], $this->packs),
            'files' => $this->files,
            'unwatched_files' => $this->unwatched,
            'rules' => array_map(static fn (RuleImpact $r): array => $r->toArray(), $this->rules),
            'uncovered' => $this->uncovered,
            'tables' => $this->tables,
            'unplaced_sql' => $this->unplaced,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }
}
