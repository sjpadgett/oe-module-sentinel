<?php

/**
 * A rule that an upgrade is expected to trigger, and the change that triggers it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Upgrade;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\SourceType;
use OpenEMR\Modules\Sentinel\Rules\Rule;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\State\Change;

final readonly class ImpactHit
{
    /**
     * Item key used when an upgrade statement names a list or layout but not the option or field.
     */
    public const ANY_ITEM = '*';

    /**
     * @param string       $script   upgrade script that makes the change; empty for a file change
     * @param list<string> $criteria US ONC criteria the rule maps the change to; empty in other modes
     */
    public function __construct(
        public RulePack $pack,
        public Rule $rule,
        public Change $change,
        public string $script,
        public array $criteria,
    ) {
    }

    /**
     * Whether the change names one item exactly, so a finding can be raised for it now.
     * A fallback rule files its findings by directory, so one prediction could not be
     * confirmed file by file; those are left to the scan after the upgrade.
     */
    public function exact(): bool
    {
        return !$this->rule->fallback && $this->change->key !== self::ANY_ITEM && !str_ends_with($this->change->key, '/' . self::ANY_ITEM);
    }

    /**
     * What the scan after the upgrade should see, so it can confirm the prediction:
     * a file's new fingerprint, "removed", or null when only "it changes" is known.
     */
    public function expectedHash(): ?string
    {
        if ($this->change->source !== SourceType::File) {
            return null;
        }
        return $this->change->kind === ChangeKind::Removed ? 'removed' : $this->change->afterHash;
    }
}
