<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Updater;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Dto\ReleaseInfo;
use Valgorithms\Rigmesh\Protocol\Dto\UpdateCheckResult;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

final class AutoUpdater
{
    public function __construct(
        private readonly ReleaseFetcherInterface $fetcher,
        private readonly UpdatePolicy $policy = new UpdatePolicy(),
    ) {
    }

    public function check(
        string $repository,
        string $currentVersion,
        ?string $assetPattern = null,
    ): UpdateCheckResult {
        if (!$this->policy->enabled) {
            return new UpdateCheckResult(
                repository: $repository,
                currentVersion: $currentVersion,
                latestVersion: null,
                updateAvailable: false,
                status: 'skipped',
                message: 'Auto-update checks are disabled by policy.',
                provenance: Provenance::Measured,
            );
        }

        try {
            $release = $this->fetcher->fetchLatest($repository, $this->policy->allowPrerelease, $assetPattern);
        } catch (Throwable $e) {
            return new UpdateCheckResult(
                repository: $repository,
                currentVersion: $currentVersion,
                latestVersion: null,
                updateAvailable: false,
                status: 'error',
                message: PrivacySanitizer::sanitizeString($e->getMessage()),
                provenance: Provenance::Measured,
            );
        }

        if ($release === null) {
            return new UpdateCheckResult(
                repository: $repository,
                currentVersion: $currentVersion,
                latestVersion: null,
                updateAvailable: false,
                status: 'no_release',
                message: 'No matching GitHub Release found.',
                provenance: Provenance::Measured,
            );
        }

        $isNewer = SemVer::isNewer($release->version, $currentVersion);

        return new UpdateCheckResult(
            repository: $repository,
            currentVersion: SemVer::normalize($currentVersion),
            latestVersion: SemVer::normalize($release->version),
            updateAvailable: $isNewer,
            status: $isNewer ? 'update_available' : 'up_to_date',
            release: $release,
            message: $isNewer
                ? "Update {$release->tagName} is available (current " . SemVer::normalize($currentVersion) . ').'
                : 'Already running latest release.',
            provenance: Provenance::Measured,
        );
    }

    /**
     * @param array<string, string> $repoVersions map of owner/repo => current version
     * @return array<string, mixed>
     */
    public function checkMany(array $repoVersions): array
    {
        $results = [];
        $updatesAvailable = 0;

        foreach ($repoVersions as $repo => $version) {
            $check = $this->check($repo, $version);
            if ($check->updateAvailable) {
                $updatesAvailable++;
            }
            $results[$repo] = $check->toArray();
        }

        /** @var array<string, mixed> */
        return PrivacySanitizer::sanitizeArray([
            'schema' => 'rigmesh.update.report.v1',
            'channel' => $this->policy->channel,
            'updates_available' => $updatesAvailable,
            'repositories' => $results,
            'provenance' => Provenance::Measured->value,
        ]);
    }

    public function downloadAndVerify(ReleaseInfo $release, string $stagingDir): string
    {
        if ($release->assetUrl === null || $release->assetUrl === '' || $release->assetName === null || $release->assetName === '') {
            throw new InvalidArgumentException('Release has no downloadable asset metadata.');
        }

        $safeName = basename($release->assetName);
        if ($safeName === '' || $safeName === '.' || $safeName === '..' || $safeName !== $release->assetName) {
            throw new InvalidArgumentException('Release asset name contains invalid path segments.');
        }

        if ($this->policy->requireChecksum && ($release->sha256 === null || trim($release->sha256) === '')) {
            throw new RuntimeException('Missing required SHA-256 checksum for release asset.');
        }

        if (!is_dir($stagingDir) && !mkdir($stagingDir, 0750, true) && !is_dir($stagingDir)) {
            throw new RuntimeException("Unable to create staging directory '{$stagingDir}'.");
        }

        $dest = rtrim($stagingDir, '/\\') . DIRECTORY_SEPARATOR . $safeName;
        $this->fetcher->downloadToFile($release->assetUrl, $dest);

        if ($release->sha256 !== null && trim($release->sha256) !== '') {
            if (!ChecksumVerifier::verifyFile($dest, $release->sha256)) {
                @unlink($dest);
                throw new RuntimeException('Release asset SHA-256 checksum verification failed.');
            }
        }

        return $dest;
    }

    /**
     * Atomically swap a verified artifact into place and roll back automatically if $healthCheck fails.
     *
     * @param callable(string): bool $healthCheck
     * @return array{applied: bool, rolled_back: bool, backup_path: ?string, error: ?string}
     */
    public function applyAtomically(string $verifiedPath, string $targetPath, callable $healthCheck): array
    {
        if (!is_file($verifiedPath)) {
            throw new InvalidArgumentException("Verified artifact does not exist: '{$verifiedPath}'.");
        }

        $targetDir = dirname($targetPath);
        if (!is_dir($targetDir) && !mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            throw new RuntimeException("Unable to create target directory '{$targetDir}'.");
        }

        $backupPath = null;
        if (is_file($targetPath)) {
            $backupPath = $targetPath . '.bak';
            if (is_file($backupPath)) {
                @unlink($backupPath);
            }
            if (!rename($targetPath, $backupPath)) {
                throw new RuntimeException("Failed to back up existing target '{$targetPath}'.");
            }
        }

        if (!rename($verifiedPath, $targetPath)) {
            if ($backupPath !== null && is_file($backupPath)) {
                @rename($backupPath, $targetPath);
            }
            throw new RuntimeException("Failed to move verified update into '{$targetPath}'.");
        }

        $healthy = false;
        $error = null;
        try {
            $healthy = (bool) $healthCheck($targetPath);
        } catch (Throwable $e) {
            $healthy = false;
            $error = PrivacySanitizer::sanitizeString($e->getMessage());
        }

        if ($healthy) {
            return [
                'applied' => true,
                'rolled_back' => false,
                'backup_path' => $backupPath,
                'error' => null,
            ];
        }

        @unlink($targetPath);
        $rolledBack = false;
        if ($backupPath !== null && is_file($backupPath)) {
            $rolledBack = @rename($backupPath, $targetPath);
        }

        return [
            'applied' => false,
            'rolled_back' => $rolledBack,
            'backup_path' => $backupPath,
            'error' => $error ?? 'Post-update health check failed.',
        ];
    }
}
