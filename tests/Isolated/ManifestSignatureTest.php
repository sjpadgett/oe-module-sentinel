<?php

/**
 * Tests for release manifest signatures: signing, trusted keys, refusing
 * unsigned uploads, and the US ONC certified-build check.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\Sentinel\Tests\Isolated;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\Sentinel\Modes\Readiness\CheckStatus;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\CriteriaMap;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\TestResultRepository;
use OpenEMR\Modules\Sentinel\Modes\UsOnc\UsOncMode;
use OpenEMR\Modules\Sentinel\Operations\OperationHealth;
use OpenEMR\Modules\Sentinel\Operations\OperationRepository;
use OpenEMR\Modules\Sentinel\Reports\ReportCurrency;
use OpenEMR\Modules\Sentinel\Reports\ReportRepository;
use OpenEMR\Modules\Sentinel\Rules\RuleMatcher;
use OpenEMR\Modules\Sentinel\Rules\RulePackParser;
use OpenEMR\Modules\Sentinel\Rules\RulePackRepository;
use OpenEMR\Modules\Sentinel\Scan\ScanHealth;
use OpenEMR\Modules\Sentinel\Settings\SettingsRepository;
use OpenEMR\Modules\Sentinel\State\StateRepository;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestException;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestSignature;
use OpenEMR\Modules\Sentinel\Upgrade\ManifestStore;
use OpenEMR\Modules\Sentinel\Upgrade\ReleaseManifest;
use OpenEMR\Modules\Sentinel\Upgrade\TrustedKeys;
use OpenEMR\Modules\Sentinel\Workflow\FindingRepository;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

final class ManifestSignatureTest extends TestCase
{
    private string $dir;

    private string $secret;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sentinel-sign-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/keys', 0700, true);
        mkdir($this->dir . '/manifests', 0700, true);
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        file_put_contents($this->dir . '/keys/release.pub', "# test key\n" . base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");
    }

    protected function tearDown(): void
    {
        foreach (['keys', 'manifests'] as $sub) {
            $files = glob($this->dir . '/' . $sub . '/*');
            foreach ($files === false ? [] : $files as $file) {
                unlink($file);
            }
            rmdir($this->dir . '/' . $sub);
        }
        rmdir($this->dir);
    }

    private static function manifest(): ReleaseManifest
    {
        return new ReleaseManifest('8.1.0', '2026-12-08T00:00:00+00:00', ['src/A.php' => str_repeat('a', 64)]);
    }

    private function keys(): TrustedKeys
    {
        return new TrustedKeys([$this->dir . '/keys']);
    }

    public function testSignedManifestIsTrustedAfterARoundTrip(): void
    {
        $read = ReleaseManifest::fromJson(self::manifest()->signedWith($this->secret)->toJson());
        self::assertNull($read->signedBy);
        self::assertSame('release', $this->keys()->check($read)->signedBy);
    }

    public function testUnsignedOrUnknownKeyIsNotTrusted(): void
    {
        self::assertNull($this->keys()->check(ReleaseManifest::fromJson(self::manifest()->toJson()))->signedBy);

        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $read = $this->keys()->check(ReleaseManifest::fromJson(self::manifest()->signedWith($other)->toJson()));
        self::assertNull($read->signedBy);
        self::assertSame(ManifestSignature::keyId(sodium_crypto_sign_publickey_from_secretkey($other)), $read->signature?->keyId);
    }

    public function testEditedContentWithARecomputedChecksumIsRefused(): void
    {
        // An attacker edits a hash, recomputes the checksum, and keeps the original signature.
        $signed = self::manifest()->signedWith($this->secret);
        $data = json_decode($signed->toJson(), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $edited = new ReleaseManifest('8.1.0', '2026-12-08T00:00:00+00:00', ['src/A.php' => str_repeat('b', 64)]);
        $data['files'] = $edited->files;
        $data['sha256'] = $edited->checksum();
        $this->expectException(ManifestException::class);
        $this->keys()->check(ReleaseManifest::fromJson(json_encode($data, JSON_THROW_ON_ERROR)));
    }

    public function testUploadOnlyAcceptsATrustedSignature(): void
    {
        $store = new ManifestStore([$this->dir . '/manifests'], $this->keys());
        foreach ([self::manifest()->toJson(), self::manifest()->signedWith(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))->toJson()] as $json) {
            try {
                $store->save($json);
                self::fail('An unsigned or untrusted manifest was accepted');
            } catch (ManifestException) {
                self::assertSame([], $store->all());
            }
        }
        self::assertSame('release', $store->save(self::manifest()->signedWith($this->secret)->toJson())->signedBy);
        self::assertSame('release', $store->load('8.1.0')?->signedBy);
        self::assertSame('release', $store->all()[0]['signed_by']);
    }

    public function testCertifiedBuildCheckIgnoresAnUnsignedManifest(): void
    {
        // A manifest put straight into the folder, bypassing the upload check.
        file_put_contents($this->dir . '/manifests/' . ReleaseManifest::fileName('8.1.0'), self::manifest()->toJson());
        $clock = self::createStub(ClockInterface::class);
        $packs = new RulePackRepository([$this->dir], new RulePackParser(), new NullLogger());
        $health = new ScanHealth($packs, $clock);
        $currency = new ReportCurrency(new ReportRepository(), new StateRepository(), $packs, new FindingRepository(), new RuleMatcher(), $health, '8.1.0');
        $mode = new UsOncMode(new SettingsRepository(), new OEGlobalsBag(), $clock, '8.1.0', new ManifestStore([$this->dir . '/manifests'], $this->keys()), new CriteriaMap(), new TestResultRepository(), $currency, $health, new OperationHealth($packs, new OperationRepository(), $health, $clock));
        // ONC-01 itself; building the whole check list reads settings from the database.
        $result = (new \ReflectionMethod($mode, 'certifiedBuild'))->invoke($mode);
        self::assertInstanceOf(\OpenEMR\Modules\Sentinel\Modes\Readiness\CheckResult::class, $result);
        self::assertSame(CheckStatus::NotChecked, $result->status);
        self::assertStringContainsString('not signed by a key this site trusts', $result->detail);
    }
}
