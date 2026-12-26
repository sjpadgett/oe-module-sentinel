<?php

/**
 * Composition root: builds Sentinel's services once per request.
 *
 * Business classes take their dependencies through constructors; only this
 * class and the entry points (public/index.php, the background service and
 * console commands) know how they are wired.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\Sentinel\Attribution\AuditLogAttributor;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Integration\TaskBridge;
use OpenEMR\Modules\Sentinel\Modes\ModeInterface;
use OpenEMR\Modules\Sentinel\Modes\Readiness\AttestationRepository;
use OpenEMR\Modules\Sentinel\Modes\Readiness\ReadinessService;
use OpenEMR\Modules\Sentinel\Modes\UkEu\UkEuMode;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\CriteriaMap;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\OncReport;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\OncWorkflow;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestResultRepository;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncMode;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncPolicy;
use OpenEMR\Modules\Sentinel\Operations\DatabaseProbe;
use OpenEMR\Modules\Sentinel\Operations\OperationHealth;
use OpenEMR\Modules\Sentinel\Operations\OperationRepository;
use OpenEMR\Modules\Sentinel\Operations\Surveillance;
use OpenEMR\Modules\Sentinel\Reports\HazardLogExporter;
use OpenEMR\Modules\Sentinel\Reports\ReportCurrency;
use OpenEMR\Modules\Sentinel\Reports\ReportRepository;
use OpenEMR\Modules\Sentinel\Review\GitHubClient;
use OpenEMR\Modules\Sentinel\Review\PullRequestReportRepository;
use OpenEMR\Modules\Sentinel\Review\PullRequestReviewer;
use OpenEMR\Modules\Sentinel\Review\ReviewImpact;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use OpenEMR\Modules\Sentinel\Scan\ExistingConditions;
use OpenEMR\Modules\Sentinel\Scan\ScanHealth;
use OpenEMR\Modules\Sentinel\Scan\Scanner\ClinicalRulesScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\CodeScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\DsiAttributeScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\GlobalsScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\LayoutScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\ListOptionsScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\ModuleScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\SmartClientScanner;
use OpenEMR\Modules\Sentinel\Scan\Scanner\TerminologyScanner;
use OpenEMR\Modules\Sentinel\Scan\ScanService;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\State\Differ;
use OpenEMR\Modules\Sentinel\State\StateRepository;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestStore;
use OpenEMR\Modules\Sentinel\Upgrade\TrustedKeys;
use OpenEMR\Modules\Sentinel\Upgrade\UpgradeImpact;
use OpenEMR\Modules\Sentinel\Upgrade\UpgradeService;
use OpenEMR\Modules\Sentinel\Workflow\FindingNotifier;
use OpenEMR\Modules\Sentinel\Workflow\FindingRepository;
use OpenEMR\Modules\Sentinel\Workflow\FindingService;
use OpenEMR\Modules\Sentinel\Workflow\ModePolicies;
use OpenEMR\Modules\Sentinel\Workflow\NoFindingNotifier;
use OpenEMR\Modules\Sentinel\Workflow\TransitionGuard;
use OpenEMR\Services\VersionService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class Container
{
    public const MODULE_DIR = 'oe-module-sentinel';
    public const GITHUB_TOKEN_SETTING = 'github_token';

    private static ?self $instance = null;

    private ?SettingsRepository $settings = null;
    private ?FindingRepository $findings = null;
    private ?RulePackRepository $rulePacks = null;
    private ?string $version = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function moduleDir(): string
    {
        return dirname(__DIR__);
    }

    public function webRoot(): string
    {
        return OEGlobalsBag::getInstance()->getString('webroot') . '/interface/modules/custom_modules/' . self::MODULE_DIR;
    }

    public function projectDir(): string
    {
        return OEGlobalsBag::getInstance()->getProjectDir();
    }

    public function openemrVersion(): string
    {
        return $this->version ??= (string) (new VersionService())->getSoftwareVersion();
    }

    public function clock(): ClockInterface
    {
        return ServiceContainer::getClock();
    }

    public function logger(): LoggerInterface
    {
        return ServiceContainer::getLogger();
    }

    public function settings(): SettingsRepository
    {
        return $this->settings ??= new SettingsRepository();
    }

    public function findings(): FindingRepository
    {
        return $this->findings ??= new FindingRepository();
    }

    public function findingService(): FindingService
    {
        return new FindingService($this->findings(), new TransitionGuard(), $this->settings(), $this->policies(), $this->findingNotifier());
    }

    /**
     * The clinical task list when this OpenEMR has one and its event dispatcher is running; otherwise no one.
     */
    public function findingNotifier(): FindingNotifier
    {
        $globals = OEGlobalsBag::getInstance();
        if (!$globals->hasKernel()) {
            return new NoFindingNotifier();
        }
        return $this->taskBridge($globals->getKernel()->getEventDispatcher());
    }

    /**
     * Whether this OpenEMR has the clinical task list, so findings can be put on it.
     */
    public function taskBridgeAvailable(): bool
    {
        $notifier = $this->findingNotifier();
        return $notifier instanceof TaskBridge && $notifier->available();
    }

    public function taskBridge(EventDispatcherInterface $dispatcher): TaskBridge
    {
        return new TaskBridge($dispatcher, $this->settings()->get(TaskBridge::QUEUE_SETTING) ?? '', $this->logger());
    }

    public function policies(): ModePolicies
    {
        return new ModePolicies([
            ModeId::UsOnc->value => new UsOncPolicy(new CriteriaMap(), $this->testResults(), $this->settings()),
        ]);
    }

    public function testResults(): TestResultRepository
    {
        return new TestResultRepository();
    }

    public function oncWorkflow(): OncWorkflow
    {
        return new OncWorkflow($this->findings(), $this->testResults());
    }

    /**
     * Folders searched for release manifests: the site documents folder first, then the module.
     *
     * @return list<string>
     */
    public function manifestDirs(): array
    {
        $dirs = [];
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir !== '') {
            $dirs[] = $siteDir . '/documents/sentinel/manifests';
        }
        $dirs[] = $this->moduleDir() . '/manifests';
        return $dirs;
    }

    /**
     * Keys trusted to sign release manifests: the site's own, then the one the Sentinel release workflow uses.
     */
    public function trustedKeys(): TrustedKeys
    {
        $dirs = [];
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir !== '') {
            $dirs[] = $siteDir . '/documents/sentinel/keys';
        }
        $dirs[] = $this->moduleDir() . '/keys';
        return new TrustedKeys($dirs);
    }

    public function manifestStore(): ManifestStore
    {
        return new ManifestStore($this->manifestDirs(), $this->trustedKeys());
    }

    public function upgradeService(): UpgradeService
    {
        return new UpgradeService(
            $this->manifestStore(),
            new UpgradeImpact(new RuleMatcher(), $this->policies()),
            $this->rulePacks(),
            $this->settings(),
            new StateRepository(),
            $this->findingService(),
            $this->openemrVersion(),
        );
    }

    /**
     * Shipped packs, plus site-local packs in sites/<site>/documents/sentinel/rulepacks.
     */
    public function rulePacks(): RulePackRepository
    {
        if ($this->rulePacks !== null) {
            return $this->rulePacks;
        }
        $dirs = [];
        foreach (ModeId::cases() as $mode) {
            $dirs[] = $this->moduleDir() . '/rulepacks/' . $mode->value;
        }
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir !== '') {
            $dirs[] = $siteDir . '/documents/sentinel/rulepacks';
        }
        return $this->rulePacks = new RulePackRepository($dirs, new RulePackParser(), $this->logger());
    }

    public function scanService(): ScanService
    {
        return new ScanService(
            [
                new CodeScanner($this->projectDir()),
                new ModuleScanner($this->projectDir()),
                new ListOptionsScanner(),
                new GlobalsScanner(),
                new LayoutScanner(),
                new ClinicalRulesScanner(),
                new TerminologyScanner(),
                new SmartClientScanner(),
                new DsiAttributeScanner(),
            ],
            new StateRepository(),
            new Differ(),
            $this->rulePacks(),
            new RuleMatcher(),
            $this->findingService(),
            new AuditLogAttributor(),
            $this->settings(),
            $this->clock(),
            $this->logger(),
            $this->openemrVersion(),
            new ExistingConditions(new RuleMatcher()),
            $this->manifestStore(),
            new Surveillance(new DatabaseProbe($this->clock()), new OperationRepository(), new StateRepository(), $this->findingService(), $this->clock(), $this->logger()),
        );
    }

    public function operationHealth(): OperationHealth
    {
        return new OperationHealth($this->rulePacks(), new OperationRepository(), $this->scanHealth(), $this->clock());
    }

    public function attestations(): AttestationRepository
    {
        return new AttestationRepository();
    }

    public function readiness(): ReadinessService
    {
        return new ReadinessService($this->attestations(), $this->clock(), $this->logger());
    }

    /**
     * Enabled modes that have their own readiness checks.
     *
     * @return list<ModeInterface>
     */
    public function modes(): array
    {
        $modes = [];
        foreach ($this->settings()->enabledModes() as $id) {
            $mode = $this->mode($id);
            if ($mode !== null) {
                $modes[] = $mode;
            }
        }
        return $modes;
    }

    public function mode(ModeId $id): ?ModeInterface
    {
        return match ($id) {
            ModeId::UkEu => new UkEuMode($this->settings(), OEGlobalsBag::getInstance(), $this->clock(), $this->projectDir(), $this->reportCurrency(), $this->scanHealth(), $this->operationHealth()),
            ModeId::UsOnc => $this->usOncMode(),
            ModeId::Base => null,
        };
    }

    public function usOncMode(): UsOncMode
    {
        return new UsOncMode($this->settings(), OEGlobalsBag::getInstance(), $this->clock(), $this->openemrVersion(), $this->manifestStore(), new CriteriaMap(), $this->testResults(), $this->reportCurrency(), $this->scanHealth(), $this->operationHealth());
    }

    public function oncReport(): OncReport
    {
        return new OncReport($this->findings(), $this->testResults(), $this->usOncMode());
    }

    public function scanHealth(): ScanHealth
    {
        return new ScanHealth($this->rulePacks(), $this->clock());
    }

    public function reportCurrency(): ReportCurrency
    {
        return new ReportCurrency($this->reports(), new StateRepository(), $this->rulePacks(), $this->findings(), new RuleMatcher(), $this->scanHealth(), $this->openemrVersion());
    }

    public function reports(): ReportRepository
    {
        return new ReportRepository();
    }

    public function hazardLog(): HazardLogExporter
    {
        return new HazardLogExporter($this->findings());
    }

    /**
     * Pull request reports from GitHub, run against the packs this site has approved.
     */
    public function pullRequestReviewer(): PullRequestReviewer
    {
        return new PullRequestReviewer(
            $this->gitHub(),
            new ReviewImpact(new UpgradeImpact(new RuleMatcher(), $this->policies()), $this->policies()),
        );
    }

    /**
     * GitHub, read with the token from Settings when one is stored.
     */
    public function gitHub(): GitHubClient
    {
        return new GitHubClient(HttpClient::create(), $this->gitHubToken());
    }

    public function pullRequestReports(): PullRequestReportRepository
    {
        return new PullRequestReportRepository();
    }

    /**
     * The GitHub token from Settings, or empty when none is set or it can no longer be decrypted.
     */
    public function gitHubToken(): string
    {
        $stored = $this->settings()->get(self::GITHUB_TOKEN_SETTING) ?? '';
        if ($stored === '') {
            return '';
        }
        try {
            return ServiceContainer::getCrypto()->decryptFromDatabase($stored);
        } catch (CryptoGenException $e) {
            $this->logger()->warning('Sentinel could not decrypt the stored GitHub token; reports run without it', ['exception' => $e]);
            return '';
        }
    }

    /**
     * Store a GitHub token encrypted, or remove it when empty.
     */
    public function setGitHubToken(string $token): void
    {
        $this->settings()->set(self::GITHUB_TOKEN_SETTING, $token === '' ? '' : ServiceContainer::getCrypto()->encryptForDatabase($token));
    }

    public function twig(): Environment
    {
        $twig = ServiceContainer::getTwig();
        $loader = $twig->getLoader();
        if ($loader instanceof FilesystemLoader && !in_array($this->moduleDir() . '/templates', $loader->getPaths(), true)) {
            $loader->addPath($this->moduleDir() . '/templates');
        }
        return $twig;
    }
}
