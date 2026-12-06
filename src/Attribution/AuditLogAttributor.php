<?php

/**
 * Works out who made a configuration change from OpenEMR's audit log.
 *
 * The list editor writes edit_list, add_list and delete_list events naming the
 * list, so a list change can be attributed when exactly one user edited that
 * list since the previous scan. Anything ambiguous stays unattributed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Attribution;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;
use OpenEMR\Modules\Sentinel\State\Change;

final class AuditLogAttributor
{
    private const LIST_EVENTS = ['edit_list', 'add_list', 'delete_list'];

    /**
     * @param ?string $since start of the previous scan; null on the first scan
     * @return ?int the user ID, or null when it cannot be determined
     */
    public function actorFor(Change $change, ?string $since): ?int
    {
        if ($since === null || $change->source !== SourceType::ListOption) {
            return null;
        }
        $listId = strstr($change->key, '/', true);
        if ($listId === false || $listId === '') {
            return null;
        }
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT DISTINCT l.`user` FROM `log` l WHERE l.`event` IN (?, ?, ?) AND l.`comments` = ? AND l.`date` >= ?',
            [...self::LIST_EVENTS, base64_encode('List = ' . $listId), $since],
        ));
        if (count($rows) !== 1) {
            return null;
        }
        $username = RowValue::get($rows[0], 'user');
        if ($username === null || $username === '') {
            return null;
        }
        $user = RowValue::rows(QueryUtils::fetchRecords('SELECT `id` FROM `users` WHERE `username` = ?', [$username]));
        $id = $user === [] ? null : RowValue::get($user[0], 'id');
        return $id === null ? null : (int) $id;
    }
}
