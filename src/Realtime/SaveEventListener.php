<?php

/**
 * Detects watched configuration changes the moment an administrator saves them.
 *
 * Core OpenEMR dispatches an event when a pick list, the global settings, a
 * layout or a clinical decision rule is saved. This listener notes what was
 * saved and by whom, and when the request ends it scans just those scopes,
 * so a finding is raised at once with the user who made the change.
 *
 * Older OpenEMR versions do not dispatch these events; the hourly scan still
 * finds every change there. The events are read by name and by property, never
 * by class, so the module loads on any version.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Realtime;

use OpenEMR\Modules\Sentinel\Scan\Scanner\ClinicalRulesScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\GlobalsScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\LayoutScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\ListOptionsScanner;

final class SaveEventListener
{
    public const LIST_OPTIONS_SAVED = 'configuration.list_options_saved';
    public const GLOBALS_SAVED = 'configuration.globals_saved';
    public const LAYOUT_SAVED = 'configuration.layout_saved';
    public const CLINICAL_RULE_SAVED = 'configuration.clinical_rule_saved';

    /** Class core dispatches for a list save; probed by name to tell whether this OpenEMR has the events. */
    public const PROBE_CLASS = 'OpenEMR\\Events\\Configuration\\ListOptionsSavedEvent';

    /** @var list<SaveTarget> */
    private array $pending = [];

    private bool $flushRegistered = false;

    /**
     * @param \Closure(list<SaveTarget>): void $flush         scans the saved scopes
     * @param \Closure(\Closure): void         $whenFinished  runs a callback when the request ends
     */
    public function __construct(
        private readonly \Closure $flush,
        private readonly \Closure $whenFinished,
    ) {
    }

    /**
     * Whether this OpenEMR dispatches configuration save events.
     */
    public static function available(): bool
    {
        return class_exists(self::PROBE_CLASS);
    }

    /**
     * @return array<string, \Closure(object): void> event name => handler
     */
    public function handlers(): array
    {
        return [
            self::LIST_OPTIONS_SAVED => $this->onListOptionsSaved(...),
            self::GLOBALS_SAVED => $this->onGlobalsSaved(...),
            self::LAYOUT_SAVED => $this->onLayoutSaved(...),
            self::CLINICAL_RULE_SAVED => $this->onClinicalRuleSaved(...),
        ];
    }

    public function onListOptionsSaved(object $event): void
    {
        $listId = self::string($event, 'listId');
        if ($listId === null) {
            return;
        }
        $keys = null;
        if (method_exists($event, 'changedOptionIds')) {
            $ids = $event->changedOptionIds();
            if (is_array($ids)) {
                $keys = array_values(array_map(static fn (mixed $id): string => $listId . '/' . (is_scalar($id) ? (string) $id : ''), $ids));
            }
        }
        $this->add(new SaveTarget(ListOptionsScanner::scope($listId), $keys, self::userId($event)));
    }

    public function onGlobalsSaved(object $event): void
    {
        $changes = get_object_vars($event)['changes'] ?? null;
        if (!is_array($changes) || $changes === []) {
            return;
        }
        $userId = self::userId($event);
        foreach (array_keys($changes) as $name) {
            $name = (string) $name;
            $this->add(new SaveTarget(GlobalsScanner::scope($name), [$name], $userId));
        }
    }

    public function onLayoutSaved(object $event): void
    {
        $formId = self::string($event, 'formId');
        if ($formId !== null) {
            $this->add(new SaveTarget(LayoutScanner::scope($formId), null, self::userId($event)));
        }
    }

    public function onClinicalRuleSaved(object $event): void
    {
        $ruleId = self::string($event, 'ruleId');
        if ($ruleId !== null) {
            $this->add(new SaveTarget(ClinicalRulesScanner::SCOPE, [$ruleId], self::userId($event)));
        }
    }

    /**
     * Scan what was saved so far in this request. Called once when the request ends.
     */
    public function flush(): void
    {
        $targets = $this->pending;
        $this->pending = [];
        if ($targets !== []) {
            ($this->flush)($targets);
        }
    }

    private function add(SaveTarget $target): void
    {
        $this->pending[] = $target;
        if (!$this->flushRegistered) {
            $this->flushRegistered = true;
            ($this->whenFinished)($this->flush(...));
        }
    }

    private static function string(object $event, string $property): ?string
    {
        $value = get_object_vars($event)[$property] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function userId(object $event): ?int
    {
        $value = get_object_vars($event)['userId'] ?? null;
        return is_int($value) && $value > 0 ? $value : null;
    }
}
