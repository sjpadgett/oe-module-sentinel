<?php

/**
 * Reads a pull request from GitHub over HTTPS, for sites with no git checkout.
 *
 * Only GitHub's description of the change and the text of the files a rule
 * needs are read. Nothing is checked out and no code from the change is run.
 *
 * Without a token GitHub allows 60 API requests an hour from one address. A
 * report takes two, plus one for every 100 files; file text comes from
 * raw.githubusercontent.com, which that limit does not count.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Review;

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final readonly class GitHubClient
{
    private const API = 'https://api.github.com';
    private const RAW = 'https://raw.githubusercontent.com';
    private const AGENT = 'OpenEMR-Clinical-Safety-Sentinel';

    /** GitHub lists 100 files a page and 3,000 at most. */
    private const PAGE_SIZE = 100;
    private const MAX_PAGES = 30;

    /**
     * @param string $token a GitHub token, or empty to read public repositories without one
     */
    public function __construct(
        private HttpClientInterface $http,
        private string $token = '',
    ) {
    }

    /**
     * Whether a repository name is owner/name as GitHub allows them.
     */
    public static function isRepository(string $repository): bool
    {
        return preg_match('~^[A-Za-z0-9][A-Za-z0-9-]{0,38}/[A-Za-z0-9._-]{1,100}$~', $repository) === 1
            && !str_ends_with($repository, '/.') && !str_ends_with($repository, '/..');
    }

    /**
     * @throws GitHubException
     */
    public function pullRequest(string $repository, int $number): GitHubPullRequest
    {
        if (!self::isRepository($repository) || $number < 1) {
            throw new GitHubException('Give the repository as owner/name and a pull request number.');
        }
        $pull = $this->api('/repos/' . $repository . '/pulls/' . $number, 'GitHub has no pull request ' . $number . ' in ' . $repository . ', or the repository is private and Sentinel has no token for it.');
        $base = self::map($pull, 'base');
        $head = self::map($pull, 'head');
        $baseSha = self::sha(self::text($base, 'sha'));
        $headSha = self::sha(self::text($head, 'sha'));
        $headRepository = self::text(self::map($head, 'repo'), 'full_name');

        $files = [];
        $truncated = false;
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $list = $this->api('/repos/' . $repository . '/pulls/' . $number . '/files?per_page=' . self::PAGE_SIZE . '&page=' . $page, 'GitHub did not list the files of pull request ' . $number . '.');
            foreach ($list as $file) {
                if (is_array($file)) {
                    $files = [...$files, ...self::changes($file)];
                }
            }
            if (count($list) < self::PAGE_SIZE) {
                break;
            }
            $truncated = $page === self::MAX_PAGES;
        }

        return new GitHubPullRequest(
            $repository,
            $number,
            self::text($pull, 'title'),
            self::text(self::map($pull, 'user'), 'login'),
            self::text($pull, 'merged_at') !== '' ? 'merged' : (self::text($pull, 'state') === 'open' ? 'open' : 'closed'),
            self::isRepository($headRepository) ? $headRepository : $repository,
            $headSha,
            $this->mergeBase($repository, $baseSha, $headSha),
            $files,
            $truncated,
        );
    }

    /**
     * A file's text at a commit.
     *
     * @throws GitHubException
     */
    public function read(string $repository, string $sha, string $path): string
    {
        $url = self::RAW . '/' . $repository . '/' . self::sha($sha) . '/' . implode('/', array_map(rawurlencode(...), explode('/', $path)));
        $response = $this->send('GET', $url, []);
        $status = $this->status($response);
        if ($status !== 200) {
            throw new GitHubException(self::failure($response, $status, 'GitHub did not return ' . $path . ' at ' . substr($sha, 0, 12) . '.'));
        }
        return $this->content($response);
    }

    /**
     * Open pull requests in a repository, newest activity first.
     *
     * @param string $label only pull requests with this label; empty for any
     * @param string $terms more search words or qualifiers, as typed on GitHub
     * @return list<GitHubSearchHit>
     * @throws GitHubException
     */
    public function search(string $repository, string $label, string $terms, int $limit = 50): array
    {
        if (!self::isRepository($repository)) {
            throw new GitHubException('Give the repository as owner/name.');
        }
        $query = self::searchQuery($repository, $label, $terms);
        $found = $this->api('/search/issues?' . http_build_query(['q' => $query, 'sort' => 'updated', 'order' => 'desc', 'per_page' => max(1, min(100, $limit))]), 'GitHub has no repository ' . $repository . ', or it is private and Sentinel has no token for it.');
        $hits = [];
        foreach (self::map($found, 'items') as $item) {
            if (!is_array($item) || !is_int($item['number'] ?? null)) {
                continue;
            }
            $labels = [];
            foreach (self::map($item, 'labels') as $l) {
                if (is_array($l) && self::text($l, 'name') !== '') {
                    $labels[] = self::text($l, 'name');
                }
            }
            $hits[] = new GitHubSearchHit(
                $repository,
                $item['number'],
                self::text($item, 'title'),
                self::text(self::map($item, 'user'), 'login'),
                self::text($item, 'updated_at'),
                ($item['draft'] ?? false) === true,
                $labels,
            );
        }
        return $hits;
    }

    /**
     * The search GitHub runs: open pull requests in the repository, with the label and any extra terms.
     */
    public static function searchQuery(string $repository, string $label, string $terms): string
    {
        $label = trim(str_replace(['"', "\r", "\n"], '', $label));
        $terms = trim(str_replace(["\r", "\n"], ' ', $terms));
        return 'repo:' . $repository . ' is:pr is:open'
            . ($label === '' ? '' : ' label:"' . $label . '"')
            . ($terms === '' ? '' : ' ' . $terms);
    }

    /**
     * The commit a pull request's branch is at now.
     *
     * @throws GitHubException
     */
    public function headSha(string $repository, int $number): string
    {
        $pull = $this->api('/repos/' . $repository . '/pulls/' . $number, 'GitHub has no pull request ' . $number . ' in ' . $repository . '.');
        return self::sha(self::text(self::map($pull, 'head'), 'sha'));
    }

    /**
     * Post a report as a comment on a pull request. The token's own earlier
     * comment holding the marker is updated instead, so each pull request
     * carries one report that follows its latest push.
     *
     * @return string the comment's address on GitHub
     * @throws GitHubException
     */
    public function comment(string $repository, int $number, string $body, string $marker): string
    {
        if ($this->token === '') {
            throw new GitHubException('Commenting needs a GitHub token with write access to pull requests. Add one in Settings.');
        }
        $login = self::text($this->api('/user', ''), 'login');
        $existing = null;
        for ($page = 1; $page <= 10 && $existing === null; $page++) {
            $list = $this->api('/repos/' . $repository . '/issues/' . $number . '/comments?per_page=100&page=' . $page, 'GitHub has no pull request ' . $number . ' in ' . $repository . '.');
            foreach ($list as $c) {
                if (is_array($c) && is_int($c['id'] ?? null) && str_contains(self::text($c, 'body'), $marker) && $login !== '' && self::text(self::map($c, 'user'), 'login') === $login) {
                    $existing = $c['id'];
                    break;
                }
            }
            if (count($list) < 100) {
                break;
            }
        }
        $forbidden = 'GitHub would not let the token in Settings comment on ' . $repository . '#' . $number . '.';
        $answer = $existing === null
            ? $this->api('/repos/' . $repository . '/issues/' . $number . '/comments', $forbidden, 'POST', ['body' => $body])
            : $this->api('/repos/' . $repository . '/issues/comments/' . $existing, $forbidden, 'PATCH', ['body' => $body]);
        $url = self::text($answer, 'html_url');
        return str_starts_with($url, 'https://github.com/') ? $url : 'https://github.com/' . $repository . '/pull/' . $number;
    }

    /**
     * Where the branch left its base. The base commit when GitHub cannot compare the two.
     */
    private function mergeBase(string $repository, string $baseSha, string $headSha): string
    {
        try {
            $compare = $this->api('/repos/' . $repository . '/compare/' . $baseSha . '...' . $headSha . '?per_page=1', '');
            $sha = self::text(self::map($compare, 'merge_base_commit'), 'sha');
            return preg_match('/^[0-9a-f]{40}$/', $sha) === 1 ? $sha : $baseSha;
        } catch (GitHubException) {
            return $baseSha;
        }
    }

    /**
     * @param array<mixed> $file one entry of GitHub's file list
     * @return array<string, ChangeKind>
     */
    private static function changes(array $file): array
    {
        $path = self::text($file, 'filename');
        if ($path === '') {
            return [];
        }
        $previous = self::text($file, 'previous_filename');
        return match (self::text($file, 'status')) {
            'added', 'copied' => [$path => ChangeKind::Added],
            'removed' => [$path => ChangeKind::Removed],
            'renamed' => $previous === '' ? [$path => ChangeKind::Added] : [$previous => ChangeKind::Removed, $path => ChangeKind::Added],
            default => [$path => ChangeKind::Modified],
        };
    }

    /**
     * A GitHub API answer as an array.
     *
     * @param string                    $notFound what to say when GitHub answers 404
     * @param ?array<string, string>    $body     sent as JSON
     * @return array<mixed>
     * @throws GitHubException
     */
    private function api(string $path, string $notFound, string $method = 'GET', ?array $body = null): array
    {
        $response = $this->send($method, self::API . $path, ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'], $body);
        $status = $this->status($response);
        if ($status < 200 || $status > 299) {
            throw new GitHubException(self::failure($response, $status, $notFound));
        }
        try {
            $data = json_decode($this->content($response), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new GitHubException('GitHub sent an answer Sentinel could not read.', 0, $e);
        }
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, string>  $headers
     * @param ?array<string, string> $body sent as JSON
     * @throws GitHubException
     */
    private function send(string $method, string $url, array $headers, ?array $body = null): ResponseInterface
    {
        if ($this->token !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }
        $options = [
            'headers' => ['User-Agent' => self::AGENT, ...$headers],
            'timeout' => 30,
            'max_redirects' => 3,
        ];
        if ($body !== null) {
            $options['json'] = $body;
        }
        try {
            return $this->http->request($method, $url, $options);
        } catch (ExceptionInterface $e) {
            throw new GitHubException('This server could not reach GitHub.', 0, $e);
        }
    }

    /**
     * @throws GitHubException
     */
    private function status(ResponseInterface $response): int
    {
        try {
            return $response->getStatusCode();
        } catch (ExceptionInterface $e) {
            throw new GitHubException('This server could not reach GitHub.', 0, $e);
        }
    }

    /**
     * @throws GitHubException
     */
    private function content(ResponseInterface $response): string
    {
        try {
            return $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new GitHubException('GitHub stopped answering part way through.', 0, $e);
        }
    }

    /**
     * What to tell the person, from the status and GitHub's rate limit headers.
     */
    private static function failure(ResponseInterface $response, int $status, string $notFound): string
    {
        try {
            $headers = $response->getHeaders(false);
        } catch (ExceptionInterface) {
            $headers = [];
        }
        if (in_array($status, [403, 429], true) && ($headers['x-ratelimit-remaining'][0] ?? '') === '0') {
            $reset = $headers['x-ratelimit-reset'][0] ?? '';
            return 'GitHub\'s limit on requests from this server is used up' . (ctype_digit($reset) ? ' until ' . gmdate('H:i', (int) $reset) . ' UTC' : '') . '. Add a GitHub token in Settings to raise it.';
        }
        return match ($status) {
            401 => 'GitHub refused the token in Settings. Replace it or remove it.',
            403 => 'GitHub refused: the token in Settings lacks the access this needs, or the conversation is locked.',
            422 => 'GitHub could not run that search. Check the label and search words.',
            404 => $notFound !== '' ? $notFound : 'GitHub found nothing at that address.',
            default => 'GitHub answered with status ' . $status . '.',
        };
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function map(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        return is_array($value) ? $value : [];
    }

    /**
     * @param array<mixed> $data
     */
    private static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /**
     * @throws GitHubException when it is not a full commit SHA
     */
    private static function sha(string $sha): string
    {
        if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
            throw new GitHubException('GitHub did not name the pull request\'s commits.');
        }
        return $sha;
    }
}
