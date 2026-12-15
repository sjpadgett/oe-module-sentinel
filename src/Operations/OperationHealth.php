<?php

/**
 * The readiness check that operational conditions are within their approved limits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckResult;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckStatus;
use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use OpenEMR\Modules\Sentinel\Scan\ScanHealth;
use Psr\Clock\ClockInterface;

final readonly class OperationHealth
{
    public function __construct(
        private RulePackRepository $rulePacks,
        private OperationRepository $results,
        private ScanHealth $health,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The approved operational rules of a mode with their latest results.
     *
     * @return list<array{rule: Rule, check: OperationCheck, limits: OperationLimits, result: ?OperationResult, stale: bool}>
     */
    public function board(ModeId $mode): array
    {
        $rules = [];
        foreach ($this->rulePacks->active([$mode]) as $pack) {
            $rules = [...$rules, ...array_filter($pack->rules, static fn (Rule $rule): bool => $rule->operation() !== null)];
        }
        if ($rules === []) {
            return [];
        }
        $latest = $this->results->latest($mode);
        $limit = $this->clock->now()->modify('-' . ScanHealth::MAX_AGE_HOURS . ' hours')->format('Y-m-d H:i:s');
        $out = [];
        foreach ($rules as $rule) {
            $check = $rule->operation();
            if ($check !== null && $rule->limits !== null) {
                $result = $latest[$rule->id] ?? null;
                $out[] = ['rule' => $rule, 'check' => $check, 'limits' => $rule->limits, 'result' => $result, 'stale' => $result === null || $result->checkedAt < $limit];
            }
        }
        return $out;
    }

    public function check(ModeId $mode): CheckResult
    {
        $result = self::evaluate($this->board($mode));
        return $result->status === CheckStatus::Met ? $this->health->metIfCurrent($mode, $result->detail) : $result;
    }

    /**
     * @param list<array{rule: Rule, check: OperationCheck, limits: OperationLimits, result: ?OperationResult, stale: bool}> $board
     */
    public static function evaluate(array $board): CheckResult
    {
        if ($board === []) {
            return new CheckResult(CheckStatus::NotChecked, 'No approved rule pack for this mode has operational checks.');
        }
        $over = [];
        $unknown = [];
        $unused = 0;
        foreach ($board as ['check' => $check, 'result' => $result, 'stale' => $stale]) {
            if ($result === null || $stale || $result->status === OperationStatus::Unavailable) {
                $unknown[] = $check->label();
            } elseif ($result->status === OperationStatus::Breach) {
                $over[] = $check->label() . ' (' . $result->count . ')';
            } elseif ($result->status === OperationStatus::NotUsed) {
                $unused++;
            }
        }
        $detail = [];
        if ($over !== []) {
            $detail[] = 'Over the limit: ' . implode('; ', $over) . '.';
        }
        if ($unknown !== []) {
            $detail[] = 'Not checked in the last ' . ScanHealth::MAX_AGE_HOURS . ' hours, or could not be: ' . implode('; ', $unknown) . '.';
        }
        if ($detail !== []) {
            return new CheckResult($over !== [] ? CheckStatus::Gap : CheckStatus::NotChecked, implode(' ', $detail));
        }
        if ($unused === count($board)) {
            return new CheckResult(CheckStatus::NotChecked, 'OpenEMR has no data for any operational check.');
        }
        return new CheckResult(CheckStatus::Met, sprintf('%d check(s) within their limits; %d with nothing to check.', count($board) - $unused, $unused));
    }
}
