<?php

/**
 * Sentinel settings stored in mod_sentinel_setting.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Settings;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\Theme;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;

final class SettingsRepository
{
    public const THEME_SETTING = 'theme';

    public const DEFAULT_DUE_DAYS = ['high' => 1, 'medium' => 7, 'low' => 30];

    public function get(string $name): ?string
    {
        $rows = RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `value` FROM `mod_sentinel_setting` WHERE `name` = ?',
            [$name],
        ));
        return $rows === [] ? null : RowValue::get($rows[0], 'value');
    }

    public function set(string $name, string $value): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `mod_sentinel_setting` (`name`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            [$name, $value],
        );
    }

    /**
     * Base is always enabled. UK & EU is on by default.
     *
     * @return list<ModeId>
     */
    public function enabledModes(): array
    {
        $stored = $this->get('enabled_modes');
        $modes = [ModeId::Base];
        $ids = $stored === null ? [ModeId::UkEu->value] : explode(',', $stored);
        foreach ($ids as $id) {
            $mode = ModeId::tryFrom(trim($id));
            if ($mode !== null && $mode !== ModeId::Base && !in_array($mode, $modes, true)) {
                $modes[] = $mode;
            }
        }
        return $modes;
    }

    /**
     * @param list<ModeId> $modes
     */
    public function setEnabledModes(array $modes): void
    {
        $ids = array_map(static fn (ModeId $mode): string => $mode->value, array_filter($modes, static fn (ModeId $m): bool => $m !== ModeId::Base));
        $this->set('enabled_modes', implode(',', $ids));
    }

    public function csoUserId(): ?int
    {
        $value = $this->get('cso_user_id');
        return $value === null || !ctype_digit($value) || $value === '0' ? null : (int) $value;
    }

    public function csoRegistration(): string
    {
        return $this->get('cso_registration') ?? '';
    }

    /**
     * Days allowed to reach a decision, by band: high (rating 4-5), medium (3), low (1-2).
     *
     * @param 'high'|'medium'|'low' $band
     */
    public function dueDays(string $band): int
    {
        $value = $this->get('due_days_' . $band);
        if ($value !== null && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }
        return self::DEFAULT_DUE_DAYS[$band];
    }

    /**
     * US ONC: whether a certification lead other than the signer must approve re-test results.
     */
    public function oncDualSignOff(): bool
    {
        return $this->get('onc_dual_signoff') !== '0';
    }

    /**
     * US ONC: how old an imported terminology release may be before the currency check flags it.
     */
    public function terminologyMaxAgeMonths(): int
    {
        $value = $this->get('onc_terminology_max_age_months');
        return $value !== null && ctype_digit($value) && (int) $value > 0 ? (int) $value : 12;
    }

    /**
     * The colour theme for the Sentinel pages; the OpenEMR theme until one is chosen.
     */
    public function theme(): Theme
    {
        return Theme::fromSetting($this->get(self::THEME_SETTING));
    }
}
