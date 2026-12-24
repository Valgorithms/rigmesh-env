<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env;

use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;

final class HostOsDetector
{
    /**
     * @param array<string, mixed>|null $env
     */
    public static function detect(?string $osFamily = null, ?string $procVersion = null, ?array $env = null): OsEnvironment
    {
        $family = $osFamily ?? PHP_OS_FAMILY;

        if ($family === 'Android') {
            return OsEnvironment::Android;
        }
        if ($family === 'Windows') {
            return OsEnvironment::Windows;
        }
        if ($family === 'Darwin') {
            return OsEnvironment::MacOs;
        }
        if ($family === 'Linux') {
            $androidRoot = $env !== null ? (string) ($env['ANDROID_ROOT'] ?? '') : (string) (getenv('ANDROID_ROOT') ?: '');
            $androidData = $env !== null ? (string) ($env['ANDROID_DATA'] ?? '') : (string) (getenv('ANDROID_DATA') ?: '');
            if ($androidRoot !== '' || $androidData !== '') {
                return OsEnvironment::Android;
            }

            $kernel = $procVersion;
            if ($kernel === null && is_readable('/proc/version')) {
                $kernel = (string) file_get_contents('/proc/version');
            }
            if ($kernel !== null && stripos($kernel, 'android') !== false) {
                return OsEnvironment::Android;
            }
            if ($kernel !== null && stripos($kernel, 'microsoft') !== false) {
                return OsEnvironment::Wsl2;
            }

            return OsEnvironment::LinuxNative;
        }

        return OsEnvironment::Unknown;
    }
}
