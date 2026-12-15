<?php

/**
 * What upgrading to a target release is expected to change, and which rules it triggers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

use OpenEMR\Modules\Sentinel\Rules\Rule;

final readonly class ImpactReport
{
    /**
     * @param bool                                          $baseAvailable whether a manifest for the installed version was found
     * @param array{modified: int, added: int, removed: int} $fileCounts   core files the upgrade changes
     * @param list<string>                                  $localChanges  installed files that differ from the installed release
     * @param list<string>                                  $conflicts     locally changed files the upgrade will replace
     * @param list<string>                                  $scripts       database upgrade scripts that will run, in order
     * @param list<string>                                  $schemaTables  tables whose structure those scripts change
     * @param list<ImpactHit>                               $hits
     * @param ?string                                       $targetSignedBy name of the trusted key that signed the target manifest; null when it is not signed by one
     * @param list<array{script: string, table: string, kind: string}> $unplaced watched-table statements that name no item, so no rule can be matched
     */
    public function __construct(
        public string $installedVersion,
        public string $targetVersion,
        public ?bool $targetVerified,
        public bool $baseAvailable,
        public array $fileCounts,
        public array $localChanges,
        public array $conflicts,
        public array $scripts,
        public array $schemaTables,
        public array $hits,
        public int $unmatchedFiles,
        public array $unplaced = [],
        public ?string $targetSignedBy = null,
    ) {
    }

    /**
     * @return list<ImpactHit>
     */
    public function fileHits(): array
    {
        return array_values(array_filter($this->hits, static fn (ImpactHit $h): bool => $h->script === ''));
    }

    /**
     * @return list<ImpactHit>
     */
    public function configHits(): array
    {
        return array_values(array_filter($this->hits, static fn (ImpactHit $h): bool => $h->script !== ''));
    }

    /**
     * Hits grouped by hazard area, largest group first.
     *
     * @return array<string, list<ImpactHit>>
     */
    public function byHazardArea(): array
    {
        $out = [];
        foreach ($this->hits as $hit) {
            $out[$hit->rule->hazardArea][] = $hit;
        }
        uasort($out, static fn (array $a, array $b): int => count($b) <=> count($a));
        return $out;
    }

    /**
     * US ONC hits grouped by criterion, in natural order.
     *
     * @return array<string, list<ImpactHit>>
     */
    public function byCriterion(): array
    {
        $out = [];
        foreach ($this->hits as $hit) {
            foreach ($hit->criteria as $criterion) {
                $out[$criterion][] = $hit;
            }
        }
        uksort($out, strnatcmp(...));
        return $out;
    }

    /**
     * Files only a fallback rule covers, counted by the directory its findings are filed under.
     *
     * @return list<array{rule: Rule, directory: string, files: int}>
     */
    public function unclassified(): array
    {
        $out = [];
        foreach ($this->hits as $hit) {
            if ($hit->rule->fallback) {
                $directory = $hit->rule->findingKey($hit->change);
                $id = $hit->rule->id . ' ' . $directory;
                $out[$id] ??= ['rule' => $hit->rule, 'directory' => $directory, 'files' => 0];
                $out[$id]['files']++;
            }
        }
        ksort($out);
        return array_values($out);
    }
}
