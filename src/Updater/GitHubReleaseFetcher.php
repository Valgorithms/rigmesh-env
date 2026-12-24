<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Updater;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Dto\ReleaseInfo;

final class GitHubReleaseFetcher implements ReleaseFetcherInterface
{
    public function __construct(
        private readonly string $apiBaseUrl = 'https://api.github.com',
        private readonly int $timeoutSeconds = 20,
        private readonly ?string $token = null,
    ) {
    }

    public function fetchLatest(
        string $repository,
        bool $allowPrerelease = false,
        ?string $assetPattern = null,
    ): ?ReleaseInfo {
        if (preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repository) !== 1) {
            throw new InvalidArgumentException("Invalid GitHub repository '{$repository}'.");
        }

        $base = rtrim($this->apiBaseUrl, '/');
        if ($allowPrerelease) {
            $payload = $this->httpGetJson("{$base}/repos/{$repository}/releases");
            if (!is_array($payload) || $payload === []) {
                return null;
            }
            $release = null;
            foreach ($payload as $row) {
                if (is_array($row) && empty($row['draft'])) {
                    $release = $row;
                    break;
                }
            }
        } else {
            $release = $this->httpGetJson("{$base}/repos/{$repository}/releases/latest");
        }

        if (!is_array($release) || !isset($release['tag_name'])) {
            return null;
        }

        $tag = (string) $release['tag_name'];
        $version = SemVer::normalize($tag);
        $assets = is_array($release['assets'] ?? null) ? $release['assets'] : [];
        $selected = self::selectAssetAndChecksum($assets, $assetPattern);
        $assetName = $selected['asset_name'];
        $assetUrl = $selected['asset_url'];
        $checksumAssetUrl = $selected['checksum_url'];
        $sha256 = null;

        if ($checksumAssetUrl !== null && $assetName !== null && $assetName !== '') {
            $checksumText = $this->httpGetRaw($checksumAssetUrl);
            $digests = ChecksumVerifier::parseChecksumFile($checksumText);
            $sha256 = $digests[$assetName] ?? null;
        }

        return new ReleaseInfo(
            repository: $repository,
            tagName: $tag,
            version: $version,
            assetName: $assetName,
            assetUrl: $assetUrl,
            sha256: $sha256,
            releaseUrl: isset($release['html_url']) ? (string) $release['html_url'] : null,
            prerelease: (bool) ($release['prerelease'] ?? false),
            publishedAt: isset($release['published_at']) ? (string) $release['published_at'] : null,
            notes: isset($release['body']) ? (string) $release['body'] : null,
        );
    }

    /**
     * Scan all release assets so SHA256SUMS is always captured even when it sorts after a matched asset.
     *
     * @param array<mixed> $assets
     * @return array{asset_name: ?string, asset_url: ?string, checksum_url: ?string}
     */
    public static function selectAssetAndChecksum(array $assets, ?string $assetPattern = null): array
    {
        $hasPattern = $assetPattern !== null && $assetPattern !== '';
        $checksumAssetUrl = null;
        $patternMatch = null;
        $preferredFallback = null;
        $otherFallback = null;
        $manifestFallback = null;

        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            $downloadUrl = (string) ($asset['browser_download_url'] ?? '');
            if ($name === '' || $downloadUrl === '') {
                continue;
            }

            if (strcasecmp($name, 'SHA256SUMS.txt') === 0 || strcasecmp($name, 'SHA256SUMS') === 0) {
                $checksumAssetUrl = $downloadUrl;
                continue;
            }

            if ($hasPattern) {
                if ($patternMatch === null && @preg_match($assetPattern, $name) === 1) {
                    $patternMatch = ['name' => $name, 'url' => $downloadUrl];
                }
                continue;
            }

            $lower = strtolower($name);
            if ($lower === 'release-manifest.json') {
                $manifestFallback ??= ['name' => $name, 'url' => $downloadUrl];
                continue;
            }

            $isSignedApk = str_ends_with($lower, '.apk') && !str_contains($lower, '-unsigned');
            $isPackage = str_ends_with($lower, '.tar.gz')
                || str_ends_with($lower, '.zip')
                || $isSignedApk
                || str_ends_with($lower, '.exe')
                || str_ends_with($lower, '.dll')
                || str_ends_with($lower, '.so');

            if ($isPackage) {
                $preferredFallback ??= ['name' => $name, 'url' => $downloadUrl];
            } else {
                $otherFallback ??= ['name' => $name, 'url' => $downloadUrl];
            }
        }

        $chosen = $hasPattern
            ? $patternMatch
            : ($preferredFallback ?? $otherFallback ?? $manifestFallback);

        return [
            'asset_name' => $chosen !== null ? $chosen['name'] : null,
            'asset_url' => $chosen !== null ? $chosen['url'] : null,
            'checksum_url' => $checksumAssetUrl,
        ];
    }

    public function downloadToFile(string $url, string $destinationPath): void
    {
        if (!str_starts_with($url, 'https://')) {
            throw new InvalidArgumentException('Refusing non-HTTPS release download URL.');
        }

        $fp = fopen($destinationPath, 'wb');
        if ($fp === false) {
            throw new RuntimeException("Unable to open destination file '{$destinationPath}'.");
        }

        $ch = curl_init($url);
        if ($ch === false) {
            fclose($fp);
            throw new RuntimeException('Failed to initialize cURL handle.');
        }

        $opts = [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_FAILONERROR => true,
            CURLOPT_HTTPHEADER => $this->buildHeaders('application/octet-stream'),
        ];
        if (defined('CURLSSLOPT_NATIVE_CA')) {
            $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($ch, $opts);

        $ok = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        fclose($fp);

        if ($ok === false || $status >= 400) {
            @unlink($destinationPath);
            throw new RuntimeException("Release download failed (HTTP {$status}): {$err}");
        }
    }

    /**
     * @return array<mixed>|null
     */
    private function httpGetJson(string $url): ?array
    {
        $raw = $this->httpGetRaw($url);
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Malformed JSON response from GitHub Releases API.', 0, $e);
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function httpGetRaw(string $url): string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL handle.');
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => $this->buildHeaders('application/vnd.github+json'),
        ];
        if (defined('CURLSSLOPT_NATIVE_CA')) {
            $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($ch, $opts);

        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (!is_string($body)) {
            throw new RuntimeException("GitHub Releases request failed: {$err}");
        }
        if ($status === 404) {
            return '{}';
        }
        if ($status >= 400) {
            throw new RuntimeException("GitHub Releases API returned HTTP {$status}.");
        }

        return $body;
    }

    /**
     * @return list<string>
     */
    private function buildHeaders(string $accept): array
    {
        $headers = [
            'User-Agent: rigmesh-updater',
            "Accept: {$accept}",
            'X-GitHub-Api-Version: 2022-11-28',
        ];

        $token = $this->token ?? (getenv('GITHUB_TOKEN') !== false ? (string) getenv('GITHUB_TOKEN') : '');
        if ($token !== '') {
            $headers[] = "Authorization: Bearer {$token}";
        }

        return $headers;
    }
}
