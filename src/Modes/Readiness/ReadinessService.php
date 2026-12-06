<?php

/**
 * Runs a mode's readiness checks, applying attestations, and stores the results.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Modes\Readiness;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Modes\ModeInterface;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class ReadinessService
{
    public function __construct(
        private AttestationRepository $attestations,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Evaluate every check and store the results.
     *
     * @return list<array{check: ReadinessCheck, result: CheckResult, attestation: ?array{user_id: int, statement: string, evidence_ref: string, attested_at: string, valid_until: string}}>
     */
    public function run(ModeInterface $mode): array
    {
        $now = $this->clock->now();
        $out = [];
        foreach ($mode->readinessChecks() as $check) {
            try {
                $result = $check->evaluate();
            } catch (\RuntimeException | \LogicException $e) {
                $this->logger->error('Sentinel readiness check failed', ['check' => $check->id, 'exception' => $e]);
                $result = new CheckResult(CheckStatus::NotChecked, 'The check could not run; see the system log.');
            }
            $attestation = null;
            if ($check->method === CheckMethod::Attest) {
                $attestation = $this->attestations->latestValid($check->id, $mode->id(), $now);
                $result = $attestation === null
                    ? new CheckResult(CheckStatus::Gap, trim('No current attestation. ' . $result->detail))
                    : new CheckResult(CheckStatus::Met, trim('Attested until ' . $attestation['valid_until'] . '. ' . $result->detail));
            }
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `mod_sentinel_check_result` (`check_id`, `mode`, `status`, `detail`, `run_at`) VALUES (?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE `status` = VALUES(`status`), `detail` = VALUES(`detail`), `run_at` = VALUES(`run_at`)',
                [$check->id, $mode->id()->value, $result->status->value, $result->detail, $now->format('Y-m-d H:i:s')],
            );
            $out[] = ['check' => $check, 'result' => $result, 'attestation' => $attestation];
        }
        return $out;
    }

    /**
     * When the checks for a mode last ran, or null if never.
     */
    public function lastRun(ModeInterface $mode): ?string
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT MAX(`run_at`) AS `last` FROM `mod_sentinel_check_result` WHERE `mode` = ?',
            [$mode->id()->value],
        ));
        return $rows === [] ? null : RowValue::get($rows[0], 'last');
    }
}
