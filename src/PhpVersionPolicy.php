<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env;

/**
 * Enforces running only the latest stable PHP branch for security assurance.
 */
final class PhpVersionPolicy
{
    public const string DEFAULT_LATEST_VERSION = '8.6.1';

    public function __construct(
        private readonly string $latestStableVersion = self::DEFAULT_LATEST_VERSION,
    ) {
    }

    public function latestStableVersion(): string
    {
        return $this->latestStableVersion;
    }

    public function assess(string $installedVersion): PhpVersionAssessment
    {
        $installedNorm = self::normalize($installedVersion);
        $latestNorm = self::normalize($this->latestStableVersion);

        [$iMaj, $iMin] = self::majorMinor($installedNorm);
        [$lMaj, $lMin] = self::majorMinor($latestNorm);

        if (version_compare($installedNorm, $latestNorm, '>=')) {
            return new PhpVersionAssessment(
                installedVersion: $installedNorm,
                latestVersion: $latestNorm,
                status: 'up_to_date',
                compliant: true,
                message: "PHP {$installedNorm} meets the latest stable target ({$latestNorm}).",
            );
        }

        if ($iMaj === $lMaj && $iMin === $lMin) {
            return new PhpVersionAssessment(
                installedVersion: $installedNorm,
                latestVersion: $latestNorm,
                status: 'patch_behind',
                compliant: false,
                message: "PHP {$installedNorm} is behind security/maintenance patch {$latestNorm}; upgrade prioritized.",
            );
        }

        return new PhpVersionAssessment(
            installedVersion: $installedNorm,
            latestVersion: $latestNorm,
            status: 'unsupported_branch',
            compliant: false,
            message: "PHP {$installedNorm} is on an older branch; rigmesh requires the latest branch ({$lMaj}.{$lMin}, currently {$latestNorm}).",
        );
    }

    private static function normalize(string $version): string
    {
        $clean = ltrim(trim($version), 'vV');
        if (preg_match('/^(\d+\.\d+\.\d+)/', $clean, $m) === 1) {
            return $m[1];
        }

        return $clean;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function majorMinor(string $version): array
    {
        $parts = explode('.', $version);

        return [(int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0)];
    }
}
