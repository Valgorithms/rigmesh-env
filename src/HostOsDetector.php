<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env;

use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;

final class HostOsDetector
{
    public static function detect(?string $osFamily = null, ?string $procVersion = null): OsEnvironment
    {
        $family = $osFamily ?? PHP_OS_FAMILY;

        if ($family === 'Windows') {
            return OsEnvironment::Windows;
        }
        if ($family === 'Darwin') {
            return OsEnvironment::MacOs;
        }
        if ($family === 'Linux') {
            $kernel = $procVersion;
            if ($kernel === null && is_readable('/proc/version')) {
                $kernel = (string) file_get_contents('/proc/version');
            }
            if ($kernel !== null && stripos($kernel, 'microsoft') !== false) {
                return OsEnvironment::Wsl2;
            }

            return OsEnvironment::LinuxNative;
        }

        return OsEnvironment::Unknown;
    }
}
