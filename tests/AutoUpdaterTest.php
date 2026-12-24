<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Env\Updater\AutoUpdater;
use Valgorithms\Rigmesh\Env\Updater\ChecksumVerifier;
use Valgorithms\Rigmesh\Env\Updater\ReleaseFetcherInterface;
use Valgorithms\Rigmesh\Env\Updater\SemVer;
use Valgorithms\Rigmesh\Env\Updater\UpdatePolicy;
use Valgorithms\Rigmesh\Protocol\Dto\ReleaseInfo;

final class AutoUpdaterTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/rigmesh-updater-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0750, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testSemVerComparisonAndBumping(): void
    {
        self::assertSame('1.2.3', SemVer::normalize('v1.2.3'));
        self::assertTrue(SemVer::isNewer('0.2.0', 'v0.1.9'));
        self::assertFalse(SemVer::isNewer('0.1.0-alpha.1', '0.1.0'));
        self::assertSame('1.2.4', SemVer::bump('v1.2.3', 'patch'));
        self::assertSame('1.3.0', SemVer::bump('1.2.3', 'minor'));
        self::assertSame('2.0.0', SemVer::bump('1.2.3', 'major'));
    }

    public function testChecksumParsingAndVerification(): void
    {
        $payloadPath = $this->tempDir . '/sample.tar.gz';
        file_put_contents($payloadPath, 'rigmesh-release-bytes');
        $digest = hash_file('sha256', $payloadPath);
        self::assertIsString($digest);

        $sums = ChecksumVerifier::parseChecksumFile(
            "# comment\n" . strtoupper($digest) . "  sample.tar.gz\n" . str_repeat('b', 64) . " *other.apk\n"
        );
        self::assertSame($digest, $sums['sample.tar.gz']);
        self::assertSame(str_repeat('b', 64), $sums['other.apk']);
        self::assertTrue(ChecksumVerifier::verifyFile($payloadPath, $digest));
        self::assertFalse(ChecksumVerifier::verifyFile($payloadPath, str_repeat('0', 64)));
    }

    public function testCheckManySanitizesErrorsAndReportsUpdates(): void
    {
        $fetcher = new class implements ReleaseFetcherInterface {
            public function fetchLatest(string $repository, bool $allowPrerelease = false, ?string $assetPattern = null): ?ReleaseInfo
            {
                if ($repository === 'Valgorithms/rigmesh-bad') {
                    throw new RuntimeException('Failed connecting to 192.168.1.44');
                }

                return new ReleaseInfo(
                    repository: $repository,
                    tagName: 'v0.2.0',
                    version: '0.2.0',
                    assetName: 'pkg.tar.gz',
                    assetUrl: 'https://example.invalid/pkg.tar.gz',
                    sha256: str_repeat('a', 64),
                );
            }

            public function downloadToFile(string $url, string $destinationPath): void
            {
            }
        };

        $updater = new AutoUpdater($fetcher);
        $report = $updater->checkMany([
            'Valgorithms/rigmesh-protocol' => '0.1.0',
            'Valgorithms/rigmesh-env' => '0.2.0',
            'Valgorithms/rigmesh-bad' => '0.1.0',
        ]);

        self::assertSame('rigmesh.update.report.v1', $report['schema']);
        self::assertSame(1, $report['updates_available']);
        self::assertSame('update_available', $report['repositories']['Valgorithms/rigmesh-protocol']['status']);
        self::assertSame('up_to_date', $report['repositories']['Valgorithms/rigmesh-env']['status']);
        self::assertSame('error', $report['repositories']['Valgorithms/rigmesh-bad']['status']);
        self::assertStringNotContainsString('192.168.1.44', $report['repositories']['Valgorithms/rigmesh-bad']['message']);
    }

    public function testDownloadAndVerifyRejectsMissingChecksumAndTamperedBytes(): void
    {
        $fetcher = new class implements ReleaseFetcherInterface {
            public string $content = 'valid-bytes';

            public function fetchLatest(string $repository, bool $allowPrerelease = false, ?string $assetPattern = null): ?ReleaseInfo
            {
                return null;
            }

            public function downloadToFile(string $url, string $destinationPath): void
            {
                file_put_contents($destinationPath, $this->content);
            }
        };

        $updater = new AutoUpdater($fetcher, new UpdatePolicy(requireChecksum: true));
        $noChecksum = new ReleaseInfo(
            repository: 'Valgorithms/rigmesh-env',
            tagName: 'v0.2.0',
            version: '0.2.0',
            assetName: 'rigmesh-env.tar.gz',
            assetUrl: 'https://example.invalid/rigmesh-env.tar.gz',
            sha256: null,
        );

        try {
            $updater->downloadAndVerify($noChecksum, $this->tempDir . '/stage-missing');
            self::fail('Expected missing checksum rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Missing required SHA-256', $e->getMessage());
        }

        $badDigest = new ReleaseInfo(
            repository: 'Valgorithms/rigmesh-env',
            tagName: 'v0.2.0',
            version: '0.2.0',
            assetName: 'rigmesh-env.tar.gz',
            assetUrl: 'https://example.invalid/rigmesh-env.tar.gz',
            sha256: hash('sha256', 'expected-other-bytes'),
        );
        $stageBad = $this->tempDir . '/stage-bad';
        try {
            $updater->downloadAndVerify($badDigest, $stageBad);
            self::fail('Expected checksum mismatch rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('verification failed', $e->getMessage());
            self::assertFileDoesNotExist($stageBad . '/rigmesh-env.tar.gz');
        }

        $goodDigest = new ReleaseInfo(
            repository: 'Valgorithms/rigmesh-env',
            tagName: 'v0.2.0',
            version: '0.2.0',
            assetName: 'rigmesh-env.tar.gz',
            assetUrl: 'https://example.invalid/rigmesh-env.tar.gz',
            sha256: hash('sha256', 'valid-bytes'),
        );
        $verified = $updater->downloadAndVerify($goodDigest, $this->tempDir . '/stage-ok');
        self::assertFileExists($verified);
    }

    public function testApplyAtomicallySucceedsAndRollsBackOnFailedHealthCheck(): void
    {
        $fetcher = new class implements ReleaseFetcherInterface {
            public function fetchLatest(string $repository, bool $allowPrerelease = false, ?string $assetPattern = null): ?ReleaseInfo
            {
                return null;
            }

            public function downloadToFile(string $url, string $destinationPath): void
            {
            }
        };

        $updater = new AutoUpdater($fetcher);
        $target = $this->tempDir . '/bin/rigmesh-env';
        mkdir(dirname($target), 0750, true);
        file_put_contents($target, 'v1');

        $good = $this->tempDir . '/good';
        file_put_contents($good, 'v2');
        $resOk = $updater->applyAtomically($good, $target, static fn (string $p): bool => file_get_contents($p) === 'v2');
        self::assertTrue($resOk['applied']);
        self::assertFalse($resOk['rolled_back']);
        self::assertSame('v2', file_get_contents($target));

        $bad = $this->tempDir . '/bad';
        file_put_contents($bad, 'broken-v3');
        $resBad = $updater->applyAtomically($bad, $target, static fn (string $p): bool => false);
        self::assertFalse($resBad['applied']);
        self::assertTrue($resBad['rolled_back']);
        self::assertSame('v2', file_get_contents($target));
    }

    public function testGitHubReleaseFetcherSelectsAssetsWithoutSkippingChecksumsOrPickingManifest(): void
    {
        $winAssets = [
            ['name' => 'release-manifest.json', 'browser_download_url' => 'https://example.invalid/manifest.json'],
            ['name' => 'rigmesh-hid-bridge-v0.3.0-windows-x86_64.exe', 'browser_download_url' => 'https://example.invalid/hid.exe'],
            ['name' => 'rigmesh-peripherals-v0.3.0.tar.gz', 'browser_download_url' => 'https://example.invalid/periph.tar.gz'],
            ['name' => 'SHA256SUMS.txt', 'browser_download_url' => 'https://example.invalid/SHA256SUMS.txt'],
        ];

        $matchedWin = \Valgorithms\Rigmesh\Env\Updater\GitHubReleaseFetcher::selectAssetAndChecksum(
            $winAssets,
            '/windows-x86_64\.exe$/'
        );
        self::assertSame('rigmesh-hid-bridge-v0.3.0-windows-x86_64.exe', $matchedWin['asset_name']);
        self::assertSame('https://example.invalid/SHA256SUMS.txt', $matchedWin['checksum_url']);

        $umbrellaAssets = [
            ['name' => 'release-manifest.json', 'browser_download_url' => 'https://example.invalid/manifest.json'],
            ['name' => 'rigmesh-v0.10.0.tar.gz', 'browser_download_url' => 'https://example.invalid/rigmesh.tar.gz'],
            ['name' => 'SHA256SUMS.txt', 'browser_download_url' => 'https://example.invalid/SHA256SUMS.txt'],
        ];
        $matchedUmbrella = \Valgorithms\Rigmesh\Env\Updater\GitHubReleaseFetcher::selectAssetAndChecksum($umbrellaAssets);
        self::assertSame('rigmesh-v0.10.0.tar.gz', $matchedUmbrella['asset_name']);
        self::assertSame('https://example.invalid/SHA256SUMS.txt', $matchedUmbrella['checksum_url']);

        $androidAssets = [
            ['name' => 'release-manifest.json', 'browser_download_url' => 'https://example.invalid/manifest.json'],
            ['name' => 'rigmesh-android-v0.4.0-release-unsigned.apk', 'browser_download_url' => 'https://example.invalid/unsigned.apk'],
            ['name' => 'rigmesh-android-v0.4.0-release.apk', 'browser_download_url' => 'https://example.invalid/signed.apk'],
            ['name' => 'SHA256SUMS.txt', 'browser_download_url' => 'https://example.invalid/SHA256SUMS.txt'],
        ];
        $matchedAndroid = \Valgorithms\Rigmesh\Env\Updater\GitHubReleaseFetcher::selectAssetAndChecksum($androidAssets);
        self::assertSame('rigmesh-android-v0.4.0-release.apk', $matchedAndroid['asset_name']);
        self::assertSame('https://example.invalid/SHA256SUMS.txt', $matchedAndroid['checksum_url']);

        $unmatched = \Valgorithms\Rigmesh\Env\Updater\GitHubReleaseFetcher::selectAssetAndChecksum(
            $winAssets,
            '/macos-arm64\.tar\.gz$/'
        );
        self::assertNull($unmatched['asset_name']);
        self::assertNull($unmatched['asset_url']);
        self::assertSame('https://example.invalid/SHA256SUMS.txt', $unmatched['checksum_url']);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
