<?php

/**
 * Reports which clinical safety and US ONC rules a pull request triggers,
 * without OpenEMR running and without checking out or running the change.
 *
 *   php bin/pr-impact.php --repo=/path/to/openemr --pr=16205 --remote=upstream --base=upstream/master
 *   php bin/pr-impact.php --repo=/path/to/openemr --base=upstream/master --head=my-branch
 *
 * Needs symfony/yaml and symfony/process: from the OpenEMR checkout this module is installed in, or
 * from the autoload file named by --autoload.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Modules\Sentinel\Domain\ChangeKind;
use OpenEMR\Modules\Sentinel\Domain\ModeId;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\CriteriaMap;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestResultRepository;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncPolicy;
use OpenEMR\Modules\Sentinel\Review\GitException;
use OpenEMR\Modules\Sentinel\Review\GitRepository;
use OpenEMR\Modules\Sentinel\Review\MarkdownReport;
use OpenEMR\Modules\Sentinel\Review\ReviewImpact;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\Upgrade\UpgradeImpact;
use OpenEMR\Modules\Sentinel\Workflow\ModePolicies;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$options = getopt('', ['repo:', 'base:', 'head:', 'pr:', 'remote:', 'modes:', 'format:', 'autoload:']);
$option = static function (string $name, string $default = '') use ($options): string {
    $value = $options[$name] ?? $default;
    return is_string($value) ? $value : $default;
};
$fail = static function (string $message, int $code): never {
    fwrite(STDERR, $message . "\n");
    exit($code);
};

$autoload = $option('autoload', dirname(__DIR__, 5) . '/vendor/autoload.php');
if (!is_file($autoload)) {
    $fail('symfony/yaml and symfony/process are needed: run this from a module installed in OpenEMR, or pass --autoload=<vendor/autoload.php>', 1);
}
require $autoload;
spl_autoload_register(static function (string $class): void {
    $prefix = 'OpenEMR\\Modules\\Sentinel\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

$repo = $option('repo');
$base = $option('base');
$head = $option('head');
$pr = $option('pr');
$format = $option('format', 'markdown');
if ($repo === '' || $base === '' || ($head === '') === ($pr === '') || ($pr !== '' && !ctype_digit($pr)) || !in_array($format, ['markdown', 'json'], true)) {
    $fail('Usage: php bin/pr-impact.php --repo=<openemr git checkout> --base=<branch or commit> (--head=<branch or commit> | --pr=<number> [--remote=origin]) [--modes=uk_eu,us_onc] [--format=markdown|json] [--autoload=<file>]', 2);
}
$modes = [];
foreach (explode(',', $option('modes', 'uk_eu,us_onc')) as $name) {
    $modes[] = ModeId::tryFrom(trim($name)) ?? $fail('Unknown mode: ' . $name, 2);
}

$packs = [];
$parser = new RulePackParser();
$found = glob(dirname(__DIR__) . '/rulepacks/*/*.yaml');
foreach ($found === false ? [] : $found as $file) {
    $yaml = file_get_contents($file);
    $pack = $yaml === false ? $fail('Could not read ' . $file, 1) : $parser->parse($yaml, $file);
    if (in_array($pack->mode, $modes, true)) {
        $packs[] = $pack;
    }
}

$policies = new ModePolicies([ModeId::UsOnc->value => new UsOncPolicy(new CriteriaMap(), new TestResultRepository(), new SettingsRepository())]);
$git = new GitRepository($repo);
try {
    $to = $pr === '' ? $git->commit($head) : $git->fetchPullRequest($option('remote', 'origin'), (int) $pr);
    $from = $git->mergeBase($git->commit($base), $to);
    $files = $git->changedFiles($from, $to);
    $read = static fn (string $path): array => [
        'before' => ($files[$path] ?? null) === ChangeKind::Added ? '' : $git->read($from, $path),
        'after' => ($files[$path] ?? null) === ChangeKind::Removed ? '' : $git->read($to, $path),
    ];
    $report = (new ReviewImpact(new UpgradeImpact(new RuleMatcher(), $policies), $policies))->analyse($files, $read, $packs, new DateTimeImmutable());
} catch (GitException $e) {
    $fail($e->getMessage(), 1);
}
fwrite(STDOUT, $format === 'json' ? $report->toJson() : MarkdownReport::render($report));
