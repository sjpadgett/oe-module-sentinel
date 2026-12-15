<?php

/**
 * Runs the operational checks of approved rule packs, as part of every full scan,
 * and raises findings for those over their limits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Operations;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\State\Change;
use OpenEMR\Modules\Sentinel\State\StateRepository;
use OpenEMR\Modules\Sentinel\Workflow\FindingService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class Surveillance
{
    /** Scope and attribution of the change record behind an operational finding. */
    public const SCOPE = 'operation';

    public function __construct(
        private ProbeInterface $probe,
        private OperationRepository $results,
        private StateRepository $state,
        private FindingService $findings,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<RulePack> $packs approved packs of the enabled modes
     * @return int findings raised
     */
    public function run(int $scanId, array $packs): int
    {
        $raised = 0;
        $latest = [];
        foreach ($packs as $pack) {
            foreach ($pack->rules as $rule) {
                $check = $rule->operation();
                if ($check === null || $rule->limits === null) {
                    continue;
                }
                $latest[$pack->mode->value] ??= $this->results->latest($pack->mode);
                $previous = $latest[$pack->mode->value][$rule->id] ?? null;
                $now = $this->clock->now();
                $result = OperationResult::next($previous, $this->measure($check, $rule->limits), $rule->limits, $now->format('Y-m-d H:i:s'));
                if ($result->needsFinding($previous)) {
                    $change = self::change($check, $rule->limits, $result);
                    $changeId = $this->state->recordChange($scanId, $change, null, self::SCOPE, $now);
                    if ($this->findings->raise($changeId, $change, $rule, $pack, $now) !== null) {
                        $raised++;
                    }
                } elseif ($result->recovered($previous)) {
                    $this->findings->noteRecovery($rule, $check->value, $result->count, $now);
                }
                $this->results->save($pack->mode, $rule->id, $result);
            }
        }
        return $raised;
    }

    /**
     * One check that fails must not stop the others or the scan; it is shown as "Could not check".
     */
    private function measure(OperationCheck $check, OperationLimits $limits): ?Measurement
    {
        try {
            return $this->probe->measure($check, $limits);
        } catch (OperationUnavailableException $e) {
            $this->logger->error('Sentinel could not carry out an operational check', ['check' => $check->value, 'exception' => $e]);
            return null;
        }
    }

    /**
     * The record a finding points to: the condition, its count and the approved limit.
     */
    public static function change(OperationCheck $check, OperationLimits $limits, OperationResult $result): Change
    {
        $content = [
            'condition' => $check->label(),
            'count' => (string) $result->count,
            'limit' => $limits->describe(),
            'oldest' => $result->oldest,
            'detail' => $result->detail,
            'see' => $check->where(),
        ];
        return new Change(SourceType::Operation, self::SCOPE, $check->value, ChangeKind::Existing, array_keys($content), null, $content);
    }
}
