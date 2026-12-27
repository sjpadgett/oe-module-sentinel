<?php

/**
 * Web screens for Sentinel: overview, review queue, findings, readiness,
 * rule packs, scans, reports and settings.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Controller;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Sentinel\Container;
use OpenEMR\Modules\Sentinel\Domain\ControlType;
use OpenEMR\Modules\Sentinel\Domain\FindingState;
use OpenEMR\Modules\Sentinel\Domain\Likelihood;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Domain\ScanTrigger;
use OpenEMR\Modules\Sentinel\Domain\Severity;
use OpenEMR\Modules\Sentinel\Domain\Theme;
use OpenEMR\Modules\Sentinel\Integration\TaskBridge;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckMethod;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckStatus;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\CertificationImpact;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\OncFindingData;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\OncReport;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestOutcome;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestTool;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncMode;
use OpenEMR\Modules\Sentinel\Operations\OperationStatus;
use OpenEMR\Modules\Sentinel\Realtime\SaveEventListener;
use OpenEMR\Modules\Sentinel\Reports\ReportKind;
use OpenEMR\Modules\Sentinel\Reports\SafetySnapshot;
use OpenEMR\Modules\Sentinel\Review\GitHubClient;
use OpenEMR\Modules\Sentinel\Review\GitHubException;
use OpenEMR\Modules\Sentinel\Review\MarkdownReport;
use OpenEMR\Modules\Sentinel\Scan\Scanner\RowValue;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestException;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestStore;
use OpenEMR\Modules\Sentinel\Workflow\Finding;
use OpenEMR\Modules\Sentinel\Workflow\HashChain;
use OpenEMR\Modules\Sentinel\Workflow\RiskMatrix;
use OpenEMR\Modules\Sentinel\Workflow\TransitionRequest;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class SentinelController
{
    private const PR_REPOSITORY_SETTING = 'pr_repository';
    private const DEFAULT_PR_REPOSITORY = 'openemr/openemr';
    private const PR_LABEL_SETTING = 'pr_label';
    private const DEFAULT_PR_LABEL = 'Status: Needs Informatics Review';
    private const OPEN_STATES = [FindingState::Open, FindingState::Assessed, FindingState::Mitigated, FindingState::Accepted, FindingState::NotHazard];

    public function __construct(
        private Container $c,
        private SessionInterface $session,
    ) {
    }

    public function handle(Request $request): Response
    {
        if (!$this->can('view')) {
            return new Response($this->c->twig()->render('sentinel/denied.html.twig', $this->base('')), Response::HTTP_FORBIDDEN);
        }
        $action = $request->query->getString('action', 'overview');
        if ($request->isMethod('POST')) {
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $this->session)) {
                return new Response('', Response::HTTP_FORBIDDEN);
            }
            return match ($action) {
                'transition' => $this->transition($request),
                'add_control' => $this->addControl($request),
                'record_test' => $this->recordTest($request),
                'approve_certification' => $this->approveCertification($request),
                'scan_now' => $this->scanNow(),
                'run_readiness' => $this->runReadiness(),
                'attest' => $this->attest($request),
                'approve_pack' => $this->approvePack($request),
                'sign_report' => $this->signReport($request),
                'save_settings' => $this->saveSettings($request),
                'upload_manifest' => $this->uploadManifest($request),
                'raise_predicted' => $this->raisePredicted($request),
                'pr_scan' => $this->pullRequestScan($request),
                'pr_comment' => $this->pullRequestComment($request),
                default => new Response('', Response::HTTP_NOT_FOUND),
            };
        }
        return match ($action) {
            'findings' => $this->findingsList($request),
            'finding' => $this->finding($request),
            'readiness' => $this->readiness(),
            'rules' => $this->rules(),
            'scans' => $this->scans(),
            'surveillance' => $this->surveillance(),
            'upgrades' => $this->upgrades($request->query->getString('target')),
            'pull_requests' => $this->pullRequests($request),
            'pull_request' => $this->pullRequest($request->query->getInt('id')),
            'reports' => $this->reportsPage(),
            'hazard_log' => $this->hazardLogCsv(),
            'safety_report' => $this->safetyReport($request),
            'onc_report' => $this->oncReport($request),
            'onc_csv' => $this->oncCsv($request),
            'settings' => $this->settings(),
            default => $this->overview(),
        };
    }

    private function overview(): Response
    {
        $counts = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT `state`, COUNT(*) AS `n` FROM `mod_sentinel_finding` GROUP BY `state`')) as $row) {
            $counts[RowValue::get($row, 'state') ?? ''] = (int) (RowValue::get($row, 'n') ?? '0');
        }
        $now = $this->now();
        $overdue = QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS `n` FROM `mod_sentinel_finding` WHERE `state` <> ? AND `due_at` < ?',
            'n',
            [FindingState::SignedOff->value, $now],
        );
        $high = QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS `n` FROM `mod_sentinel_finding` WHERE `state` <> ? AND COALESCE(`risk_residual`, `risk_initial`) >= 4',
            'n',
            [FindingState::SignedOff->value],
        );
        $lastScan = RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_scan` WHERE `trigger_kind` NOT IN (?, ?) ORDER BY `id` DESC LIMIT 1', ScanTrigger::partialValues()));
        $readiness = [];
        foreach ($this->c->modes() as $mode) {
            $byStatus = [];
            foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT `status`, COUNT(*) AS `n` FROM `mod_sentinel_check_result` WHERE `mode` = ? GROUP BY `status`', [$mode->id()->value])) as $row) {
                $byStatus[RowValue::get($row, 'status') ?? ''] = (int) (RowValue::get($row, 'n') ?? '0');
            }
            $readiness[] = ['mode' => $mode->id()->label(), 'standards' => $mode->standards(), 'by_status' => $byStatus, 'checks' => count($mode->readinessChecks())];
        }
        $packs = $this->c->rulePacks()->all();
        $approved = array_filter($packs, fn ($p): bool => $this->c->rulePacks()->approval($p) !== null);
        return $this->render('sentinel/overview.html.twig', [
            'counts' => $counts,
            'open_total' => array_sum(array_intersect_key($counts, array_flip(array_map(static fn (FindingState $s): string => $s->value, self::OPEN_STATES)))),
            'overdue' => is_numeric($overdue) ? (int) $overdue : 0,
            'high' => is_numeric($high) ? (int) $high : 0,
            'last_scan' => $lastScan === [] ? null : RowValue::pick($lastScan[0], ['started_at', 'trigger_kind', 'status', 'items_scanned', 'changes_found', 'findings_raised']),
            'readiness' => $readiness,
            'packs_total' => count($packs),
            'packs_approved' => count($approved),
            'cso_set' => $this->c->settings()->csoUserId() !== null,
            'operations_over' => $this->operationsOver(),
            'states' => FindingState::cases(),
        ], 'overview');
    }

    /**
     * Operational checks now over their limit, across the enabled modes.
     */
    private function operationsOver(): int
    {
        $over = 0;
        foreach ($this->c->modes() as $mode) {
            foreach ($this->c->operationHealth()->board($mode->id()) as $row) {
                if ($row['result'] !== null && $row['result']->status === OperationStatus::Breach) {
                    $over++;
                }
            }
        }
        return $over;
    }

    private function findingsList(Request $request): Response
    {
        $stateParam = $request->query->getString('state', 'open');
        $states = match ($stateParam) {
            'all' => [],
            'open' => self::OPEN_STATES,
            default => FindingState::tryFrom($stateParam) === null ? [] : [FindingState::from($stateParam)],
        };
        $area = $request->query->getString('area');
        $mode = ModeId::tryFrom($request->query->getString('mode'));
        $findings = $this->c->findings()->list($states, $area === '' ? null : $area, 500, $mode);
        $areas = QueryUtils::fetchTableColumn('SELECT DISTINCT `hazard_area` FROM `mod_sentinel_finding` ORDER BY `hazard_area`', 'hazard_area');
        return $this->render('sentinel/findings.html.twig', [
            'findings' => $findings,
            'state' => $stateParam,
            'area' => $area,
            'areas' => array_values(array_filter($areas, is_string(...))),
            'mode' => $mode === null ? '' : $mode->value,
            'modes' => $this->c->settings()->enabledModes(),
            'criteria' => array_combine(
                array_map(static fn ($f): int => $f->id, $findings),
                array_map(static fn ($f): array => OncFindingData::fromArray($f->modeData)->criteria, $findings),
            ),
            'states' => FindingState::cases(),
            'now' => $this->now(),
        ], 'findings');
    }

    /**
     * @param list<string> $errors
     */
    private function finding(Request $request, array $errors = []): Response
    {
        $id = $request->query->getInt('id', $request->request->getInt('id'));
        $finding = $this->c->findings()->get($id);
        if ($finding === null) {
            return new Response($this->c->twig()->render('sentinel/missing.html.twig', $this->base('findings')), Response::HTTP_NOT_FOUND);
        }
        $events = $this->c->findings()->events($id);
        $change = $this->c->findings()->change($finding->changeId);
        $userIds = array_filter([...array_column($events, 'user_id'), $change['actor_user_id'] ?? null, $finding->signedOffBy], static fn ($id): bool => $id !== null);
        return $this->render('sentinel/finding.html.twig', [
            'f' => $finding,
            'change' => $change,
            'controls' => $this->c->findings()->controls($id),
            'events' => $events,
            'chain_ok' => HashChain::verify(array_map(static fn (array $e): array => ['payload' => $e['payload'], 'prev_hash' => $e['prev_hash'], 'hash' => $e['hash']], $events)),
            'users' => $this->userNames(array_values(array_unique(array_map('intval', $userIds)))),
            'next' => $finding->state->next(),
            'severities' => Severity::cases(),
            'likelihoods' => Likelihood::cases(),
            'control_types' => ControlType::cases(),
            'matrix' => RiskMatrix::table(),
            'errors' => $errors,
            'can_review' => $this->can('review'),
            'can_signoff' => $this->can('signoff'),
            'cso_registration' => $this->c->settings()->csoUserId() === $this->userId() ? $this->c->settings()->csoRegistration() : '',
            'old' => $request->request->all(),
            ...$this->oncContext($finding),
        ], 'findings');
    }

    /**
     * Extra context for a US ONC finding: its criteria, re-tests and the choices for the forms.
     *
     * @return array<string, mixed>
     */
    private function oncContext(Finding $finding): array
    {
        if ($finding->mode !== ModeId::UsOnc) {
            return ['onc' => null];
        }
        $onc = OncFindingData::fromArray($finding->modeData);
        $tests = $this->c->testResults()->forFinding($finding->id);
        $ids = array_map(static fn ($t): int => $t->recordedBy, $tests);
        if ($onc->certApprovedBy !== null) {
            $ids[] = $onc->certApprovedBy;
        }
        return [
            'onc' => $onc,
            'tests' => $tests,
            'test_users' => $this->userNames(array_values(array_unique($ids))),
            'impacts' => CertificationImpact::cases(),
            'tools' => TestTool::cases(),
            'outcomes' => TestOutcome::cases(),
            'dual_signoff' => $this->c->settings()->oncDualSignOff(),
            'today' => $this->c->clock()->now()->format('Y-m-d'),
        ];
    }

    private function recordTest(Request $request): Response
    {
        $id = $request->request->getInt('id');
        $finding = $this->c->findings()->get($id);
        $tool = TestTool::tryFrom($request->request->getString('tool'));
        $outcome = TestOutcome::tryFrom($request->request->getString('outcome'));
        if ($finding === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        if (!$this->can('review')) {
            return $this->finding($request, ['You do not have permission to review findings.']);
        }
        if ($tool === null || $outcome === null) {
            return $this->finding($request, ['Choose the test tool and the outcome.']);
        }
        $errors = $this->c->oncWorkflow()->recordTestResult(
            $finding,
            trim($request->request->getString('criterion')),
            $tool,
            trim($request->request->getString('tool_version')),
            $outcome,
            trim($request->request->getString('evidence')),
            trim($request->request->getString('run_at')),
            $this->userId(),
            $this->c->clock()->now(),
        );
        return $errors === [] ? $this->redirect('finding', ['id' => $id]) : $this->finding($request, $errors);
    }

    private function approveCertification(Request $request): Response
    {
        $id = $request->request->getInt('id');
        $finding = $this->c->findings()->get($id);
        if ($finding === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        $password = $request->request->getString('password');
        if (!$this->can('signoff') || !(new AuthUtils())->confirmPassword($this->username(), $password)) {
            return $this->finding($request, ['Certification approval needs your password and Sentinel sign-off permission.']);
        }
        $errors = $this->c->oncWorkflow()->approveCertification($finding, $this->userId(), trim($request->request->getString('comment')), $this->c->clock()->now());
        return $errors === [] ? $this->redirect('finding', ['id' => $id]) : $this->finding($request, $errors);
    }

    private function transition(Request $request): Response
    {
        $id = $request->request->getInt('id');
        $finding = $this->c->findings()->get($id);
        $target = FindingState::tryFrom($request->request->getString('target'));
        if ($finding === null || $target === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        if (!$this->can('review')) {
            return $this->finding($request, ['You do not have permission to review findings.']);
        }
        $canSignOff = $this->can('signoff');
        if ($target === FindingState::SignedOff) {
            $password = $request->request->getString('password');
            if (!$canSignOff || !(new AuthUtils())->confirmPassword($this->username(), $password)) {
                return $this->finding($request, ['Sign-off needs your password and Sentinel sign-off permission.']);
            }
        }
        $text = [];
        foreach (TransitionRequest::TEXT_FIELDS as $field) {
            $text[$field] = trim($request->request->getString($field));
        }
        $modeFields = [];
        foreach ($this->c->policies()->for($finding->mode)->fieldNames() as $field) {
            $modeFields[$field] = trim($request->request->getString($field));
        }
        $errors = $this->c->findingService()->transition($finding, new TransitionRequest(
            $target,
            $this->userId(),
            $canSignOff,
            $text,
            Severity::tryFrom($request->request->getString('severity')),
            Likelihood::tryFrom($request->request->getString('likelihood')),
            Severity::tryFrom($request->request->getString('residual_severity')),
            Likelihood::tryFrom($request->request->getString('residual_likelihood')),
            $modeFields,
        ), $this->c->clock()->now());
        if ($errors !== []) {
            return $this->finding($request, $errors);
        }
        return $this->redirect('finding', ['id' => $id]);
    }

    private function addControl(Request $request): Response
    {
        $id = $request->request->getInt('id');
        $finding = $this->c->findings()->get($id);
        $type = ControlType::tryFrom($request->request->getString('control_type'));
        if ($finding === null || $type === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        if (!$this->can('review')) {
            return $this->finding($request, ['You do not have permission to review findings.']);
        }
        $errors = $this->c->findingService()->addControl(
            $finding,
            $type,
            trim($request->request->getString('description')),
            trim($request->request->getString('owner')),
            trim($request->request->getString('evidence')),
            $this->userId(),
            $this->c->clock()->now(),
        );
        return $errors === [] ? $this->redirect('finding', ['id' => $id]) : $this->finding($request, $errors);
    }

    /**
     * @param list<string> $messages
     */
    private function readiness(array $messages = []): Response
    {
        $modes = [];
        foreach ($this->c->modes() as $mode) {
            $stored = [];
            foreach (RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_check_result` WHERE `mode` = ?', [$mode->id()->value])) as $row) {
                $stored[RowValue::get($row, 'check_id') ?? ''] = RowValue::pick($row, ['status', 'detail', 'run_at']);
            }
            $checks = [];
            foreach ($mode->readinessChecks() as $check) {
                $result = $stored[$check->id] ?? null;
                $checks[] = [
                    'check' => $check,
                    'status' => CheckStatus::tryFrom($result['status'] ?? '') ?? CheckStatus::NotChecked,
                    'detail' => $result['detail'] ?? 'Not run yet.',
                    'attestable' => $check->method === CheckMethod::Attest,
                ];
            }
            $modes[] = ['mode' => $mode, 'checks' => $checks, 'last_run' => $this->c->readiness()->lastRun($mode)];
        }
        return $this->render('sentinel/readiness.html.twig', [
            'modes' => $modes,
            'messages' => $messages,
            'can_admin' => $this->can('admin'),
            'can_attest' => $this->can('signoff'),
        ], 'readiness');
    }

    private function runReadiness(): Response
    {
        if (!$this->can('admin')) {
            return $this->readiness(['You do not have permission to run readiness checks.']);
        }
        foreach ($this->c->modes() as $mode) {
            $this->c->readiness()->run($mode);
        }
        return $this->redirect('readiness');
    }

    private function attest(Request $request): Response
    {
        $mode = ModeId::tryFrom($request->request->getString('mode'));
        $checkId = $request->request->getString('check_id');
        $statement = trim($request->request->getString('statement'));
        $validUntil = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->request->getString('valid_until'));
        if (!$this->can('signoff')) {
            return $this->readiness(['Only users with Sentinel sign-off permission can attest.']);
        }
        if ($mode === null || $checkId === '' || $statement === '' || $validUntil === false || $validUntil < $this->c->clock()->now()) {
            return $this->readiness(['An attestation needs a statement and a future expiry date.']);
        }
        $this->c->attestations()->add($checkId, $mode, $this->userId(), $statement, trim($request->request->getString('evidence_ref')), $this->c->clock()->now(), $validUntil);
        $modeObject = $this->c->mode($mode);
        if ($modeObject !== null) {
            $this->c->readiness()->run($modeObject);
        }
        return $this->redirect('readiness');
    }

    /**
     * @param list<string> $messages
     */
    private function rules(array $messages = []): Response
    {
        $packs = [];
        $enabled = $this->c->settings()->enabledModes();
        $replaced = $this->c->rulePacks()->replaced();
        foreach ($this->c->rulePacks()->all() as $pack) {
            $approval = $this->c->rulePacks()->approval($pack);
            $packs[] = [
                'pack' => $pack,
                'approval' => $approval,
                'approver' => $approval === null ? '' : ($this->userNames([$approval['approved_by']])[$approval['approved_by']] ?? ''),
                'mode_enabled' => in_array($pack->mode, $enabled, true),
                'replaces' => $replaced[$pack->name] ?? null,
            ];
        }
        return $this->render('sentinel/rules.html.twig', [
            'packs' => $packs,
            'messages' => $messages,
            'can_signoff' => $this->can('signoff'),
            'cso_registration' => $this->c->settings()->csoUserId() === $this->userId() ? $this->c->settings()->csoRegistration() : '',
        ], 'rules');
    }

    private function approvePack(Request $request): Response
    {
        $pack = $this->c->rulePacks()->find($request->request->getString('pack'));
        $registration = trim($request->request->getString('registration'));
        $password = $request->request->getString('password');
        if ($pack === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        if (!$this->can('signoff') || $registration === '' || !(new AuthUtils())->confirmPassword($this->username(), $password)) {
            return $this->rules(['Approving a rule pack needs sign-off permission, your registration number and your password.']);
        }
        $this->c->rulePacks()->approve($pack, $this->userId(), $registration, $this->c->clock()->now());
        return $this->redirect('rules');
    }

    /**
     * @param list<string> $messages
     */
    private function scans(array $messages = []): Response
    {
        return $this->render('sentinel/scans.html.twig', [
            'scans' => array_map(
                static fn (array $r): array => RowValue::pick($r, ['id', 'trigger_kind', 'openemr_version', 'started_at', 'finished_at', 'items_scanned', 'scopes_initialised', 'changes_found', 'findings_raised', 'status']),
                RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_scan` ORDER BY `id` DESC LIMIT 50')),
            ),
            'changes' => array_map(
                static fn (array $r): array => RowValue::pick($r, ['id', 'detected_at', 'source', 'item_key', 'change_kind', 'changed_fields', 'attribution']),
                RowValue::rows(QueryUtils::fetchRecords('SELECT * FROM `mod_sentinel_change` ORDER BY `id` DESC LIMIT 100')),
            ),
            'messages' => $messages,
            'can_admin' => $this->can('admin'),
        ], 'scans');
    }

    /**
     * Operational checks of each enabled mode, against the limits in its approved packs.
     */
    private function surveillance(): Response
    {
        $modes = [];
        foreach ($this->c->modes() as $mode) {
            $rows = [];
            foreach ($this->c->operationHealth()->board($mode->id()) as $row) {
                $finding = $this->c->findings()->latestFor($row['rule']->id, $row['rule']->source, $row['check']->value);
                $rows[] = [...$row, 'finding' => $finding];
            }
            $modes[] = ['mode' => $mode->id(), 'rows' => $rows];
        }
        return $this->render('sentinel/surveillance.html.twig', [
            'modes' => $modes,
            'can_admin' => $this->can('admin'),
        ], 'surveillance');
    }

    private function scanNow(): Response
    {
        if (!$this->can('admin')) {
            return $this->scans(['You do not have permission to run a scan.']);
        }
        $summary = $this->c->scanService()->run(ScanTrigger::Manual);
        if ($summary === null) {
            return $this->scans(['Another scan is running; try again shortly.']);
        }
        return $this->redirect('scans');
    }

    /**
     * Release manifests, and the impact of upgrading to the chosen one.
     *
     * @param list<string> $messages
     */
    private function upgrades(string $target, array $messages = []): Response
    {
        $service = $this->c->upgradeService();
        $report = null;
        if ($target !== '') {
            try {
                $report = $service->report($target, $this->c->clock()->now());
            } catch (ManifestException $e) {
                $messages[] = $e->getMessage();
            }
        }
        return $this->render('sentinel/upgrades.html.twig', [
            'manifests' => $service->store()->all(),
            'installed' => $service->installedVersion(),
            'target' => $target,
            'report' => $report,
            'predictions' => $this->c->findings()->predictionCounts(),
            'upload_dir' => $service->store()->uploadDir(),
            'onc_enabled' => in_array(ModeId::UsOnc, $this->c->settings()->enabledModes(), true),
            'messages' => $messages,
            'can_admin' => $this->can('admin'),
        ], 'upgrades');
    }

    private function uploadManifest(Request $request): Response
    {
        if (!$this->can('admin')) {
            return $this->upgrades('', ['You do not have permission to add a release manifest.']);
        }
        $file = $request->files->get('manifest');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->upgrades('', ['Choose a release manifest file to upload.']);
        }
        if ($file->getSize() > ManifestStore::MAX_BYTES) {
            return $this->upgrades('', ['Release manifest is too large']);
        }
        $json = file_get_contents($file->getPathname());
        try {
            $manifest = $this->c->manifestStore()->save($json === false ? '' : $json);
        } catch (ManifestException $e) {
            return $this->upgrades('', [$e->getMessage()]);
        } catch (\RuntimeException $e) {
            $this->c->logger()->error('Sentinel could not save a release manifest', ['exception' => $e]);
            return $this->upgrades('', ['The release manifest could not be saved.']);
        }
        return $this->redirect('upgrades', ['target' => $manifest->openemrVersion]);
    }

    private function raisePredicted(Request $request): Response
    {
        $target = $request->request->getString('target');
        if (!$this->can('admin')) {
            return $this->upgrades($target, ['You do not have permission to raise pre-upgrade findings.']);
        }
        $now = $this->c->clock()->now();
        try {
            $service = $this->c->upgradeService();
            $counts = $service->raiseFindings($service->report($target, $now), $now);
        } catch (ManifestException $e) {
            return $this->upgrades($target, [$e->getMessage()]);
        }
        return $this->upgrades($target, [sprintf(
            '%d pre-upgrade findings raised, %d already open. %d hits name a whole list, layout or code directory and are checked after the upgrade.',
            $counts['created'],
            $counts['existing'],
            $counts['broad'],
        )]);
    }

    /**
     * Open pull requests to choose from, by label or search, the form to run a
     * report on one, and the reports already run.
     *
     * @param list<string> $messages
     */
    private function pullRequests(Request $request, array $messages = [], string $number = ''): Response
    {
        $settings = $this->c->settings();
        $repository = trim($request->query->getString('repository', $request->request->getString('repository')));
        if (!GitHubClient::isRepository($repository)) {
            $repository = $settings->get(self::PR_REPOSITORY_SETTING) ?? self::DEFAULT_PR_REPOSITORY;
        }
        $label = $request->query->has('label') ? trim($request->query->getString('label')) : ($settings->get(self::PR_LABEL_SETTING) ?? self::DEFAULT_PR_LABEL);
        $terms = trim($request->query->getString('terms'));
        if ($request->query->has('label')) {
            $settings->set(self::PR_LABEL_SETTING, $label);
        }
        $hits = [];
        $searchError = '';
        try {
            $hits = $this->c->gitHub()->search($repository, $label, $terms);
        } catch (GitHubException $e) {
            $this->c->logger()->warning('Sentinel pull request search failed', ['repository' => $repository, 'exception' => $e]);
            $searchError = $e->getMessage();
        }
        $reports = $this->c->pullRequestReports()->latest();
        $userIds = array_map(static fn (array $r): int => (int) ($r['created_by'] ?? '0'), $reports);
        return $this->render('sentinel/pull_requests.html.twig', [
            'reports' => $reports,
            'users' => $this->userNames(array_values(array_unique($userIds))),
            'repository' => $repository,
            'label' => $label,
            'terms' => $terms,
            'query' => GitHubClient::searchQuery($repository, $label, $terms),
            'hits' => $hits,
            'reported' => $this->c->pullRequestReports()->latestFor($repository, array_map(static fn ($h): int => $h->number, $hits)),
            'search_error' => $searchError,
            'default_label' => self::DEFAULT_PR_LABEL,
            'number' => $number,
            'packs' => $this->c->rulePacks()->active($settings->enabledModes()),
            'unapproved' => $this->c->rulePacks()->awaitingApproval($settings->enabledModes()),
            'token_set' => ($settings->get(Container::GITHUB_TOKEN_SETTING) ?? '') !== '',
            'messages' => $messages,
        ], 'pull_requests');
    }

    /**
     * Run a report on a GitHub pull request and keep it.
     */
    private function pullRequestScan(Request $request): Response
    {
        $repository = trim($request->request->getString('repository'));
        $number = trim($request->request->getString('number'));
        if (!$this->can('review')) {
            return $this->pullRequests($request, ['You do not have permission to run pull request reports.'], $number);
        }
        // A pasted link names both: https://github.com/owner/name/pull/123
        if (preg_match('~^https://github\.com/([^/]+/[^/]+)/pull/(\d+)~', $number, $m) === 1) {
            [$repository, $number] = [$m[1], $m[2]];
        }
        $number = ltrim($number, '#');
        if (!GitHubClient::isRepository($repository) || !ctype_digit($number) || (int) $number < 1) {
            return $this->pullRequests($request, ['Give the repository as owner/name and a pull request number.'], $number);
        }
        $modes = $this->c->settings()->enabledModes();
        $packs = $this->c->rulePacks()->active($modes);
        if ($packs === []) {
            return $this->pullRequests($request, ['No rule pack is approved for an enabled mode yet. Approve the packs under Rule packs first.'], $number);
        }
        $now = $this->c->clock()->now();
        try {
            $review = $this->c->pullRequestReviewer()->review($repository, (int) $number, $packs, $now, $this->c->rulePacks()->awaitingApproval($modes));
        } catch (GitHubException $e) {
            $this->c->logger()->warning('Sentinel pull request report failed', ['repository' => $repository, 'pr' => $number, 'exception' => $e]);
            return $this->pullRequests($request, [$e->getMessage()], $number);
        }
        $this->c->settings()->set(self::PR_REPOSITORY_SETTING, $repository);
        $id = $this->c->pullRequestReports()->save($review, $this->userId(), $now);
        return $this->redirect('pull_request', ['id' => $id]);
    }

    /**
     * One saved pull request report, with its Markdown and the button to post it.
     *
     * @param list<string> $messages
     */
    private function pullRequest(int $id, array $messages = []): Response
    {
        $saved = $this->c->pullRequestReports()->get($id);
        if ($saved === null) {
            return new Response($this->c->twig()->render('sentinel/missing.html.twig', $this->base('pull_requests')), Response::HTTP_NOT_FOUND);
        }
        $createdBy = (int) ($saved['row']['created_by'] ?? '0');
        $commentedBy = (int) ($saved['row']['commented_by'] ?? '0');
        $names = $this->userNames(array_values(array_unique([$createdBy, $commentedBy])));
        $severities = [];
        foreach (Severity::cases() as $severity) {
            $severities[$severity->value] = $severity->label();
        }
        $modes = [];
        foreach (ModeId::cases() as $mode) {
            $modes[$mode->value] = $mode->label();
        }
        return $this->render('sentinel/pull_request.html.twig', [
            'r' => $saved['row'],
            'report' => $saved['report'],
            'created_by' => $names[$createdBy] ?? '',
            'commented_by' => $names[$commentedBy] ?? '',
            'token_set' => ($this->c->settings()->get(Container::GITHUB_TOKEN_SETTING) ?? '') !== '',
            'messages' => $messages,
            'severities' => $severities,
            'mode_labels' => $modes,
            'safer_guides' => UsOncMode::SAFER_GUIDES,
        ], 'pull_requests');
    }

    /**
     * Post a saved report on its pull request, as long as the pull request has not moved on since.
     */
    private function pullRequestComment(Request $request): Response
    {
        $id = $request->request->getInt('id');
        $saved = $this->c->pullRequestReports()->get($id);
        if ($saved === null) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        if (!$this->can('review')) {
            return $this->pullRequest($id, ['You do not have permission to comment on pull requests.']);
        }
        $repository = $saved['row']['repository'] ?? '';
        $number = (int) ($saved['row']['pr_number'] ?? '0');
        $github = $this->c->gitHub();
        try {
            $head = $github->headSha($repository, $number);
            if ($head !== ($saved['row']['head_sha'] ?? '')) {
                return $this->pullRequest($id, ['The pull request has new commits since this report. Run the report again, then comment.']);
            }
            $url = $github->comment($repository, $number, $saved['row']['markdown'] ?? '', MarkdownReport::MARKER);
        } catch (GitHubException $e) {
            $this->c->logger()->warning('Sentinel could not comment on a pull request', ['repository' => $repository, 'pr' => $number, 'exception' => $e]);
            return $this->pullRequest($id, [$e->getMessage()]);
        }
        $this->c->pullRequestReports()->markCommented($id, $url, $this->userId(), $this->c->clock()->now());
        return $this->redirect('pull_request', ['id' => $id]);
    }

    /**
     * @param list<string> $messages
     */
    private function reportsPage(array $messages = []): Response
    {
        $now = $this->c->clock()->now();
        return $this->render('sentinel/reports.html.twig', [
            'signed' => $this->c->reports()->signed(),
            'default_from' => $now->modify('-30 days')->format('Y-m-d'),
            'default_to' => $now->format('Y-m-d'),
            'year_from' => $now->format('Y') . '-01-01',
            'onc_enabled' => in_array(ModeId::UsOnc, $this->c->settings()->enabledModes(), true),
            'uk_enabled' => in_array(ModeId::UkEu, $this->c->settings()->enabledModes(), true),
            'messages' => $messages,
        ], 'reports');
    }

    private function hazardLogCsv(): Response
    {
        $csv = $this->c->hazardLog()->csv(array_reverse($this->c->findings()->list([], null, 100000)));
        return new Response($csv, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="sentinel-hazard-log-' . $this->c->clock()->now()->format('Ymd') . '.csv"',
        ]);
    }

    /**
     * @return array{0: string, 1: string}|null period start and end as SQL datetimes
     */
    private function period(Request $request, bool $fromPost = false): ?array
    {
        $bag = $fromPost ? $request->request : $request->query;
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $bag->getString('from'));
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $bag->getString('to'));
        if ($from === false || $to === false || $from > $to) {
            return null;
        }
        return [$from->format('Y-m-d 00:00:00'), $to->format('Y-m-d 23:59:59')];
    }

    private function safetyReport(Request $request): Response
    {
        $period = $this->period($request);
        if ($period === null) {
            return $this->reportsPage(['Choose a valid period.']);
        }
        return new Response($this->renderSafetyReport($period[0], $period[1], $this->c->reportCurrency()->snapshot(ModeId::UkEu, $period[1])));
    }

    private function renderSafetyReport(string $from, string $to, ?SafetySnapshot $snapshot): string
    {
        $findings = $this->c->findings()->createdBetween($from, $to);
        $rows = [];
        foreach ($findings as $finding) {
            $rows[] = ['f' => $finding, 'controls' => $this->c->findings()->controls($finding->id)];
        }
        $cso = $this->c->settings()->csoUserId();
        return $this->c->twig()->render('sentinel/safety_report.html.twig', [
            'from' => $from,
            'to' => $to,
            'version' => $this->c->openemrVersion(),
            'snapshot' => $snapshot,
            'scans' => $this->c->reports()->scans($from, $to),
            'change_counts' => $this->c->reports()->changeCounts($from, $to),
            'rows' => $rows,
            'cso' => $cso === null ? '' : ($this->userNames([$cso])[$cso] ?? ''),
            'cso_registration' => $this->c->settings()->csoRegistration(),
            'users' => $this->userNames(array_values(array_filter(array_map(static fn ($f): int => $f->signedOffBy ?? 0, $findings), static fn (int $id): bool => $id > 0))),
            'generated_at' => $this->now(),
            'modes' => array_map(static fn (ModeId $m): string => $m->label(), $this->c->settings()->enabledModes()),
        ]);
    }

    private function oncReport(Request $request): Response
    {
        $period = $this->period($request);
        if ($period === null) {
            return $this->reportsPage(['Choose a valid period.']);
        }
        return new Response($this->renderOncReport($period[0], $period[1], $this->c->reportCurrency()->snapshot(ModeId::UsOnc, $period[1])));
    }

    private function renderOncReport(string $from, string $to, ?SafetySnapshot $snapshot): string
    {
        $data = $this->c->oncReport()->build($from, $to);
        $signers = [];
        foreach ($data['rows'] as $row) {
            if ($row['f']->signedOffBy !== null) {
                $signers[] = $row['f']->signedOffBy;
            }
        }
        return $this->c->twig()->render('sentinel/onc_report.html.twig', [
            ...$data,
            'snapshot' => $snapshot,
            'from' => $from,
            'to' => $to,
            'version' => $this->c->openemrVersion(),
            'users' => $this->userNames(array_values(array_unique($signers))),
            'generated_at' => $this->now(),
        ]);
    }

    private function oncCsv(Request $request): Response
    {
        $period = $this->period($request);
        if ($period === null) {
            return $this->reportsPage(['Choose a valid period.']);
        }
        return new Response(OncReport::csv($this->c->oncReport()->rows($period[0], $period[1])), Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="sentinel-onc-criteria-log-' . $this->c->clock()->now()->format('Ymd') . '.csv"',
        ]);
    }

    private function signReport(Request $request): Response
    {
        $period = $this->period($request, true);
        $registration = trim($request->request->getString('registration'));
        $password = $request->request->getString('password');
        $kind = ReportKind::tryFrom($request->request->getString('kind', ReportKind::SafetyChange->value));
        if ($period === null || $kind === null) {
            return $this->reportsPage(['Choose a valid period.']);
        }
        if (!$this->can('signoff') || $registration === '' || !(new AuthUtils())->confirmPassword($this->username(), $password)) {
            return $this->reportsPage(['Signing a report needs sign-off permission, your registration number and your password.']);
        }
        $snapshot = $this->c->reportCurrency()->snapshot($kind->mode(), $period[1]);
        if ($snapshot === null) {
            return $this->reportsPage(['Run a scan before signing, so the report can record the system it covers.']);
        }
        $html = match ($kind) {
            ReportKind::OncChange => $this->renderOncReport($period[0], $period[1], $snapshot),
            ReportKind::SafetyChange => $this->renderSafetyReport($period[0], $period[1], $snapshot),
        };
        $this->c->reports()->sign($kind, $period[0], $period[1], $this->c->openemrVersion(), hash('sha256', $html), $this->userId(), $registration, $this->c->clock()->now(), $snapshot);
        return $this->redirect('reports');
    }

    /**
     * @param list<string> $messages
     */
    private function settings(array $messages = []): Response
    {
        $users = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords("SELECT `id`, `fname`, `lname`, `username` FROM `users` WHERE `active` = 1 AND `username` IS NOT NULL AND `username` <> '' ORDER BY `lname`, `fname`")) as $row) {
            $users[] = RowValue::pick($row, ['id', 'fname', 'lname', 'username']);
        }
        $s = $this->c->settings();
        return $this->render('sentinel/settings.html.twig', [
            'users' => $users,
            'cso_user_id' => $s->csoUserId(),
            'cso_registration' => $s->csoRegistration(),
            'enabled' => array_map(static fn (ModeId $m): string => $m->value, $s->enabledModes()),
            'modes' => [ModeId::UkEu, ModeId::UsOnc],
            'due' => ['high' => $s->dueDays('high'), 'medium' => $s->dueDays('medium'), 'low' => $s->dueDays('low')],
            'onc_dual_signoff' => $s->oncDualSignOff(),
            'terminology_months' => $s->terminologyMaxAgeMonths(),
            'manifest_dir' => $this->c->manifestDirs()[0],
            'realtime_available' => SaveEventListener::available(),
            'tasks_available' => $this->c->taskBridgeAvailable(),
            'task_queues' => $this->taskQueues(),
            'task_queue' => $s->get(TaskBridge::QUEUE_SETTING) ?? '',
            'github_token_set' => ($s->get(Container::GITHUB_TOKEN_SETTING) ?? '') !== '',
            'themes' => Theme::cases(),
            'messages' => $messages,
            'can_admin' => $this->can('admin'),
        ], 'settings');
    }

    /**
     * The task list's queues (an empty list where this OpenEMR has none).
     *
     * @return list<array{option_id: string, title: string}>
     */
    private function taskQueues(): array
    {
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords("SELECT `option_id`, `title` FROM `list_options` WHERE `list_id` = 'task_queue' AND `activity` = 1 ORDER BY `seq`, `title`")) as $row) {
            $out[] = ['option_id' => RowValue::get($row, 'option_id') ?? '', 'title' => RowValue::get($row, 'title') ?? ''];
        }
        return $out;
    }

    private function saveSettings(Request $request): Response
    {
        if (!$this->can('admin')) {
            return $this->settings(['You do not have permission to change settings.']);
        }
        $s = $this->c->settings();
        $cso = $request->request->getInt('cso_user_id');
        $s->set('cso_user_id', (string) max(0, $cso));
        $s->set('cso_registration', trim($request->request->getString('cso_registration')));
        $queue = $request->request->getString('task_queue');
        if ($queue === '' || in_array($queue, array_column($this->taskQueues(), 'option_id'), true)) {
            $s->set(TaskBridge::QUEUE_SETTING, $queue);
        }
        $modes = [];
        foreach ($request->request->all('modes') as $value) {
            $mode = is_string($value) ? ModeId::tryFrom($value) : null;
            if ($mode !== null) {
                $modes[] = $mode;
            }
        }
        $s->setEnabledModes($modes);
        foreach (['high', 'medium', 'low'] as $band) {
            $days = $request->request->getInt('due_' . $band);
            if ($days > 0) {
                $s->set('due_days_' . $band, (string) $days);
            }
        }
        $s->set('onc_dual_signoff', $request->request->getBoolean('onc_dual_signoff') ? '1' : '0');
        $theme = Theme::tryFrom($request->request->getString('theme'));
        if ($theme !== null) {
            $s->set(SettingsRepository::THEME_SETTING, $theme->value);
        }
        $token = trim($request->request->getString('github_token'));
        if ($request->request->getBoolean('github_token_remove')) {
            $this->c->setGitHubToken('');
        } elseif ($token !== '') {
            $this->c->setGitHubToken($token);
        }
        $months = $request->request->getInt('terminology_months');
        if ($months > 0) {
            $s->set('onc_terminology_max_age_months', (string) $months);
        }
        return $this->redirect('settings');
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context, string $nav): Response
    {
        return new Response($this->c->twig()->render($template, [...$this->base($nav), ...$context]));
    }

    /**
     * @return array<string, mixed>
     */
    private function base(string $nav): array
    {
        return [
            'nav' => $nav,
            'self' => $this->c->webRoot() . '/public/index.php',
            'csrf' => CsrfUtils::collectCsrfToken($this->session),
            'version' => $this->c->openemrVersion(),
            'enabled_modes' => array_map(static fn (ModeId $m): string => $m->label(), $this->c->settings()->enabledModes()),
            'theme' => $this->c->settings()->theme()->value,
            'perm' => [
                'review' => $this->can('review'),
                'signoff' => $this->can('signoff'),
                'admin' => $this->can('admin'),
            ],
        ];
    }

    /**
     * @param array<string, int|string> $params
     */
    private function redirect(string $action, array $params = []): RedirectResponse
    {
        return new RedirectResponse($this->c->webRoot() . '/public/index.php?' . http_build_query(['action' => $action, ...$params]));
    }

    private function can(string $permission): bool
    {
        return AclMain::aclCheckCore('sentinel', $permission);
    }

    private function userId(): int
    {
        $id = $this->session->get('authUserID');
        return is_numeric($id) ? (int) $id : 0;
    }

    private function username(): string
    {
        $name = $this->session->get('authUser');
        return is_string($name) ? $name : '';
    }

    private function now(): string
    {
        return $this->c->clock()->now()->format('Y-m-d H:i:s');
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function userNames(array $ids): array
    {
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (RowValue::rows(QueryUtils::fetchRecords(
            'SELECT `id`, `fname`, `lname`, `username` FROM `users` WHERE `id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            $ids,
        )) as $row) {
            $name = trim((RowValue::get($row, 'fname') ?? '') . ' ' . (RowValue::get($row, 'lname') ?? ''));
            $out[(int) (RowValue::get($row, 'id') ?? '0')] = $name !== '' ? $name : (RowValue::get($row, 'username') ?? '');
        }
        return $out;
    }
}
