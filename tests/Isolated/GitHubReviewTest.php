<?php

/**
 * Tests for pull request reports run from OpenEMR, reading GitHub.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Isolated;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\CriteriaMap;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestResultRepository;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncPolicy;
use OpenEMR\Modules\Sentinel\Review\GitHubClient;
use OpenEMR\Modules\Sentinel\Review\GitHubException;
use OpenEMR\Modules\Sentinel\Review\MarkdownReport;
use OpenEMR\Modules\Sentinel\Review\PullRequestReviewer;
use OpenEMR\Modules\Sentinel\Review\ReviewImpact;
use OpenEMR\Modules\Sentinel\Rules\RulePack;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\Upgrade\UpgradeImpact;
use OpenEMR\Modules\Sentinel\Workflow\ModePolicies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GitHubReviewTest extends TestCase
{
    private const BASE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const HEAD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const MERGE_BASE = 'cccccccccccccccccccccccccccccccccccccccc';

    /** @var list<array{url: string, headers: list<string>}> */
    private array $requests = [];

    public function testAPullRequestIsReadWithRenamesAsARemovalAndAnAddition(): void
    {
        $pr = $this->client([
            ['filename' => 'controllers/C_Prescription.class.php', 'status' => 'modified'],
            ['filename' => 'src/New.php', 'status' => 'added'],
            ['filename' => 'src/Gone.php', 'status' => 'removed'],
            ['filename' => 'src/Renamed.php', 'status' => 'renamed', 'previous_filename' => 'src/Old.php'],
        ])->pullRequest('openemr/openemr', 42);

        self::assertSame([
            'controllers/C_Prescription.class.php' => ChangeKind::Modified,
            'src/New.php' => ChangeKind::Added,
            'src/Gone.php' => ChangeKind::Removed,
            'src/Old.php' => ChangeKind::Removed,
            'src/Renamed.php' => ChangeKind::Added,
        ], $pr->files);
        self::assertSame('Fix dosing', $pr->title);
        self::assertSame('someone', $pr->author);
        self::assertSame('merged', $pr->state);
        self::assertSame('fork/openemr', $pr->headRepository);
        self::assertSame(self::HEAD, $pr->headSha);
        self::assertSame(self::MERGE_BASE, $pr->mergeBase);
        self::assertFalse($pr->truncated);
        self::assertSame('https://github.com/openemr/openemr/pull/42', $pr->url());
    }

    public function testAFullPageOfFilesAsksForTheNext(): void
    {
        $files = [];
        for ($i = 0; $i < 100; $i++) {
            $files[] = ['filename' => 'src/File' . $i . '.php', 'status' => 'modified'];
        }
        $pr = $this->client($files, [['filename' => 'src/Last.php', 'status' => 'added']])->pullRequest('openemr/openemr', 42);

        self::assertCount(101, $pr->files);
        self::assertContains('https://api.github.com/repos/openemr/openemr/pulls/42/files?per_page=100&page=2', array_column($this->requests, 'url'));
    }

    public function testTheMergeBaseFallsBackToTheBaseCommitWhenGitHubCannotCompare(): void
    {
        $pr = $this->client([], compare: false)->pullRequest('openemr/openemr', 42);
        self::assertSame(self::BASE, $pr->mergeBase);
    }

    public function testAMissingPullRequestSaysSo(): void
    {
        $client = new GitHubClient(new MockHttpClient(new MockResponse('{"message":"Not Found"}', ['http_code' => 404])));
        $this->expectException(GitHubException::class);
        $this->expectExceptionMessage('GitHub has no pull request 7 in openemr/openemr');
        $client->pullRequest('openemr/openemr', 7);
    }

    public function testAnUsedUpRateLimitPointsToTheToken(): void
    {
        $client = new GitHubClient(new MockHttpClient(new MockResponse('{}', [
            'http_code' => 403,
            'response_headers' => ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => '1798200000'],
        ])));
        $this->expectException(GitHubException::class);
        $this->expectExceptionMessageMatches('/used up until \d\d:\d\d UTC\. Add a GitHub token in Settings/');
        $client->pullRequest('openemr/openemr', 7);
    }

    public function testFileTextIsReadFromRawWithTheTokenAndAnEncodedPath(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->record($url, $options);
            return new MockResponse('text');
        });
        self::assertSame('text', (new GitHubClient($http, 'secret'))->read('fork/openemr', self::HEAD, 'sql/a b#c.sql'));
        self::assertSame('https://raw.githubusercontent.com/fork/openemr/' . self::HEAD . '/sql/a%20b%23c.sql', $this->requests[0]['url']);
        self::assertContains('Authorization: Bearer secret', $this->requests[0]['headers']);
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function repositoryProvider(): array
    {
        return [
            'owner and name' => ['openemr/openemr', true],
            'dots and dashes' => ['sjpadgett/oe-module-sentinel.v2', true],
            'no owner' => ['openemr', false],
            'path climbing' => ['openemr/..', false],
            'extra part' => ['openemr/openemr/pulls', false],
            'query' => ['openemr/openemr?x=1', false],
            'leading dash' => ['-x/openemr', false],
        ];
    }

    #[DataProvider('repositoryProvider')]
    public function testRepositoryNames(string $repository, bool $valid): void
    {
        self::assertSame($valid, GitHubClient::isRepository($repository));
    }

    public function testTheReviewerReadsEachSideAtItsOwnCommitAndNamesThePacksInTheReport(): void
    {
        $client = $this->client([
            ['filename' => 'controllers/C_Prescription.class.php', 'status' => 'modified'],
            ['filename' => 'library/globals.inc.php', 'status' => 'modified'],
        ], title: 'Fix `dose` @maintainers');
        $policies = new ModePolicies([ModeId::UsOnc->value => new UsOncPolicy(new CriteriaMap(), new TestResultRepository(), new SettingsRepository())]);
        $review = (new PullRequestReviewer($client, new ReviewImpact(new UpgradeImpact(new RuleMatcher(), $policies), $policies)))
            ->review('openemr/openemr', 42, self::packs(), new \DateTimeImmutable('2026-12-26'), [self::packs()[2]]);

        $urls = array_column($this->requests, 'url');
        self::assertContains('https://raw.githubusercontent.com/openemr/openemr/' . self::MERGE_BASE . '/library/globals.inc.php', $urls);
        self::assertContains('https://raw.githubusercontent.com/fork/openemr/' . self::HEAD . '/library/globals.inc.php', $urls);
        self::assertSame(2, $review->report->files);
        self::assertContains('MED-CODE', array_map(static fn ($r): string => $r->rule->id, $review->report->forMode(ModeId::UkEu)));
        self::assertContains('ONC-CPOE-CODE', array_map(static fn ($r): string => $r->rule->id, $review->report->forMode(ModeId::UsOnc)));
        self::assertStringStartsWith(MarkdownReport::MARKER, $review->markdown);
        self::assertStringContainsString('**Pull request:** [openemr/openemr#42](https://github.com/openemr/openemr/pull/42)', $review->markdown);
        self::assertStringContainsString('the versions approved on this OpenEMR site', $review->markdown);
        self::assertMatchesRegularExpression('/\*\*Not checked:\*\* onc-certified-criteria v\d+, waiting for approval on this site\./', $review->markdown);
        self::assertStringContainsString('`Fix ?dose? @maintainers`', $review->markdown, 'the title stays inside one code span, where a mention notifies no one');
    }

    /**
     * @param list<array<string, string>> $files      the first page of GitHub's file list
     * @param list<array<string, string>> $secondPage
     */
    private function client(array $files, array $secondPage = [], bool $compare = true, string $title = 'Fix dosing'): GitHubClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($files, $secondPage, $compare, $title): MockResponse {
            $this->record($url, $options);
            $json = static fn (array $data): MockResponse => new MockResponse(json_encode($data, JSON_THROW_ON_ERROR));
            return match (true) {
                str_contains($url, '/pulls/42/files') => $json(str_contains($url, 'page=2') ? $secondPage : $files),
                str_ends_with($url, '/pulls/42') => $json([
                    'title' => $title,
                    'state' => 'closed',
                    'merged_at' => '2026-12-20T10:00:00Z',
                    'user' => ['login' => 'someone'],
                    'base' => ['sha' => self::BASE],
                    'head' => ['sha' => self::HEAD, 'repo' => ['full_name' => 'fork/openemr']],
                ]),
                str_contains($url, '/compare/') => $compare ? $json(['merge_base_commit' => ['sha' => self::MERGE_BASE]]) : new MockResponse('', ['http_code' => 404]),
                str_starts_with($url, 'https://raw.githubusercontent.com/') => new MockResponse('<?php'),
                default => new MockResponse('', ['http_code' => 500]),
            };
        });
        return new GitHubClient($http);
    }

    /**
     * @param array<mixed> $options
     */
    private function record(string $url, array $options): void
    {
        $headers = $options['headers'] ?? [];
        $this->requests[] = ['url' => $url, 'headers' => is_array($headers) ? array_values(array_filter($headers, is_string(...))) : []];
    }

    /**
     * @return list<RulePack>
     */
    private static function packs(): array
    {
        $packs = [];
        foreach (['uk_eu/uk-clinical-safety-core', 'uk_eu/uk-medicines-allergies', 'us_onc/onc-certified-criteria'] as $name) {
            $file = dirname(__DIR__, 2) . '/rulepacks/' . $name . '.yaml';
            $packs[] = (new RulePackParser())->parse((string) file_get_contents($file), $file);
        }
        return $packs;
    }
}
