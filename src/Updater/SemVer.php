<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Updater;

use InvalidArgumentException;

final class SemVer
{
    public static function normalize(string $version): string
    {
        $clean = ltrim(trim($version), 'vV');
        if ($clean === '') {
            throw new InvalidArgumentException('Version string cannot be empty.');
        }

        return $clean;
    }

    /**
     * @return array{major: int, minor: int, patch: int, prerelease: ?string}
     */
    public static function parse(string $version): array
    {
        $normalized = self::normalize($version);
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)(?:-([0-9A-Za-z.-]+))?(?:\+[0-9A-Za-z.-]+)?$/', $normalized, $m) !== 1) {
            throw new InvalidArgumentException("Invalid SemVer string: '{$version}'.");
        }

        return [
            'major' => (int) $m[1],
            'minor' => (int) $m[2],
            'patch' => (int) $m[3],
            'prerelease' => isset($m[4]) && $m[4] !== '' ? $m[4] : null,
        ];
    }

    public static function compare(string $a, string $b): int
    {
        $pa = self::parse($a);
        $pb = self::parse($b);

        foreach (['major', 'minor', 'patch'] as $part) {
            if ($pa[$part] !== $pb[$part]) {
                return $pa[$part] <=> $pb[$part];
            }
        }

        if ($pa['prerelease'] === $pb['prerelease']) {
            return 0;
        }
        if ($pa['prerelease'] === null) {
            return 1;
        }
        if ($pb['prerelease'] === null) {
            return -1;
        }

        return version_compare($pa['prerelease'], $pb['prerelease']);
    }

    public static function isNewer(string $candidate, string $current): bool
    {
        return self::compare($candidate, $current) > 0;
    }

    public static function bump(string $version, string $level): string
    {
        $parsed = self::parse($version);

        return match ($level) {
            'major' => ($parsed['major'] + 1) . '.0.0',
            'minor' => $parsed['major'] . '.' . ($parsed['minor'] + 1) . '.0',
            'patch' => $parsed['major'] . '.' . $parsed['minor'] . '.' . ($parsed['patch'] + 1),
            default => throw new InvalidArgumentException("Invalid SemVer bump level: '{$level}'."),
        };
    }
}
