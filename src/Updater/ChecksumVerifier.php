<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Updater;

use InvalidArgumentException;

final class ChecksumVerifier
{
    /**
     * Parse GNU sha256sum output lines (`<64-hex>  <filename>` or `<64-hex> *<filename>`).
     *
     * @return array<string, string> map of basename => lowercase sha256 hex digest
     */
    public static function parseChecksumFile(string $contents): array
    {
        $map = [];
        $lines = preg_split('/\r\n|\r|\n/', $contents) ?: [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (preg_match('/^([0-9a-fA-F]{64})\s+\*?(.+)$/', $trimmed, $m) === 1) {
                $digest = strtolower($m[1]);
                $file = basename(trim($m[2]));
                if ($file !== '' && $file !== '.' && $file !== '..') {
                    $map[$file] = $digest;
                }
            }
        }

        return $map;
    }

    public static function verifyFile(string $filePath, string $expectedSha256): bool
    {
        $expected = strtolower(trim($expectedSha256));
        if (preg_match('/^[0-9a-f]{64}$/', $expected) !== 1) {
            throw new InvalidArgumentException('Expected SHA-256 digest must be 64 hex characters.');
        }
        if (!is_file($filePath) || !is_readable($filePath)) {
            return false;
        }

        $actual = hash_file('sha256', $filePath);
        if (!is_string($actual)) {
            return false;
        }

        return hash_equals($expected, strtolower($actual));
    }
}
