<?php

/**
 * Reads registered SMART/OAuth2 apps: whether each is enabled, what it may
 * access and its decision support type. Secrets, keys and tokens are never read.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Scan\Scanner;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Scan\ScannerInterface;
use OpenEMR\Modules\Sentinel\Scan\SnapshotItem;
use OpenEMR\Modules\Sentinel\Scan\WatchList;

final class SmartClientScanner implements ScannerInterface
{
    public const SCOPE = 'smart_client';

    /** Columns that are safe to store; client_secret, jwks and registration_token are deliberately left out. */
    private const COLUMNS = [
        'client_name', 'client_role', 'is_enabled', 'is_confidential', 'scope', 'grant_types',
        'redirect_uri', 'dsi_type', 'skip_ehr_launch_authorization_flow', 'revoke_date',
    ];

    public function scopes(WatchList $watch): array
    {
        return [self::SCOPE];
    }

    public function scan(WatchList $watch): iterable
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `client_id`, `' . implode('`, `', self::COLUMNS) . '` FROM `oauth_clients` ORDER BY `client_id`',
        ));
        foreach ($rows as $row) {
            yield SnapshotItem::fromContent(SourceType::SmartClient, self::SCOPE, RowValue::get($row, 'client_id') ?? '', RowValue::pick($row, self::COLUMNS));
        }
    }
}
