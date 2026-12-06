<?php

/**
 * Stores attestations for checks Sentinel cannot verify itself.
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
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;

final class AttestationRepository
{
    /**
     * @return ?array{user_id: int, statement: string, evidence_ref: string, attested_at: string, valid_until: string}
     */
    public function latestValid(string $checkId, ModeId $mode, \DateTimeImmutable $today): ?array
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT * FROM `mod_sentinel_attestation` WHERE `check_id` = ? AND `mode` = ? AND `valid_until` >= ? ORDER BY `id` DESC LIMIT 1',
            [$checkId, $mode->value, $today->format('Y-m-d')],
        ));
        if ($rows === []) {
            return null;
        }
        return [
            'user_id' => (int) (RowValue::get($rows[0], 'user_id') ?? '0'),
            'statement' => RowValue::get($rows[0], 'statement') ?? '',
            'evidence_ref' => RowValue::get($rows[0], 'evidence_ref') ?? '',
            'attested_at' => RowValue::get($rows[0], 'attested_at') ?? '',
            'valid_until' => RowValue::get($rows[0], 'valid_until') ?? '',
        ];
    }

    public function add(string $checkId, ModeId $mode, int $userId, string $statement, string $evidenceRef, \DateTimeImmutable $now, \DateTimeImmutable $validUntil): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `mod_sentinel_attestation` (`check_id`, `mode`, `user_id`, `statement`, `evidence_ref`, `attested_at`, `valid_until`) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$checkId, $mode->value, $userId, $statement, $evidenceRef, $now->format('Y-m-d H:i:s'), $validUntil->format('Y-m-d')],
        );
    }
}
