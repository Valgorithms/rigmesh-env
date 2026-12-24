<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Tests;

use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Env\EnvDoctor;
use Valgorithms\Rigmesh\Env\HostOsDetector;
use Valgorithms\Rigmesh\Env\PhpIniBuilder;
use Valgorithms\Rigmesh\Env\PhpVersionPolicy;
use Valgorithms\Rigmesh\Env\Toolchain\CommandResult;
use Valgorithms\Rigmesh\Env\Toolchain\CommandRunnerInterface;
use Valgorithms\Rigmesh\Env\Toolchain\ComposerToolchainProvider;
use Valgorithms\Rigmesh\Env\Toolchain\PhpToolchainProvider;
use Valgorithms\Rigmesh\Env\Toolchain\PythonToolchainProvider;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

final class EnvTest extends TestCase
{
    public function testHostOsDetectorDistinguishesWsl2FromNativeLinux(): void
    {
        self::assertSame(OsEnvironment::Windows, HostOsDetector::detect('Windows'));
        self::assertSame(OsEnvironment::MacOs, HostOsDetector::detect('Darwin'));
        self::assertSame(
            OsEnvironment::Wsl2,
            HostOsDetector::detect('Linux', 'Linux version 6.18.58.1-microsoft-standard-WSL2')
        );
        self::assertSame(
            OsEnvironment::LinuxNative,
            HostOsDetector::detect('Linux', 'Linux version 6.12.0-generic (buildd@ubuntu)')
        );
        self::assertSame(OsEnvironment::Android, HostOsDetector::detect('Android'));
        self::assertSame(
            OsEnvironment::Android,
            HostOsDetector::detect('Linux', 'Linux version 6.1.0-generic', ['ANDROID_ROOT' => '/system'])
        );
        self::assertSame(
            OsEnvironment::Android,
            HostOsDetector::detect('Linux', 'Linux version 6.1.75-android14-11-g1234', [])
        );
    }

    public function testPhpVersionPolicyEnforcesLatestStableBranch(): void
    {
        $policy = new PhpVersionPolicy('8.6.1');

        $ok = $policy->assess('8.6.1');
        self::assertTrue($ok->compliant);
        self::assertSame('up_to_date', $ok->status);

        $patchBehind = $policy->assess('8.6.0');
        self::assertFalse($patchBehind->compliant);
        self::assertSame('patch_behind', $patchBehind->status);

        $oldBranch = $policy->assess('8.5.12');
        self::assertFalse($oldBranch->compliant);
        self::assertSame('unsupported_branch', $oldBranch->status);
    }

    public function testPhpIniBuilderGeneratesOsSpecificConfigAndFlagsMissingExtensions(): void
    {
        $builder = new PhpIniBuilder();
        $winIni = $builder->build(OsEnvironment::Windows, '512M', 'C:\\certs\\cacert.pem', ['zstd']);
        self::assertStringContainsString('extension_dir = "ext"', $winIni);
        self::assertStringContainsString('extension=sodium', $winIni);
        self::assertStringContainsString('extension=zstd', $winIni);

        $linuxIni = $builder->build(OsEnvironment::LinuxNative, '256M');
        self::assertStringNotContainsString('extension_dir = "ext"', $linuxIni);
        self::assertStringContainsString('memory_limit = 256M', $linuxIni);

        self::assertSame(['sodium'], $builder->missingRequiredExtensions(['curl', 'mbstring', 'openssl', 'sockets', 'zip']));
    }

    public function testEnvDoctorSanitizesPathsAndUsesInjectedRunnersOffline(): void
    {
        $fakeRunner = new class implements CommandRunnerInterface {
            public function run(array $command): CommandResult
            {
                return match ($command[0] ?? '') {
                    'composer' => new CommandResult(0, 'Composer version 2.9.8 2026-05-13 09:28:38'),
                    'py' => new CommandResult(0, 'Python 3.13.1'),
                    default => new CommandResult(1, '', 'not found'),
                };
            }
        };

        $doctor = new EnvDoctor(
            providers: [
                new PhpToolchainProvider(
                    policy: new PhpVersionPolicy('8.6.1'),
                    versionOverride: '8.6.1',
                    loadedExtensionsOverride: ['curl', 'mbstring', 'openssl', 'sockets', 'sodium', 'zip'],
                    binaryPathOverride: 'C:\\Users\\alice\\php\\php.exe',
                ),
                new ComposerToolchainProvider($fakeRunner),
                new PythonToolchainProvider($fakeRunner, ['py', '-3', '--version']),
            ],
            osEnv: OsEnvironment::Windows,
            provenance: Provenance::Simulated,
        );

        $report = $doctor->run();

        self::assertTrue($report['healthy']);
        self::assertSame('simulated', $report['provenance']);
        self::assertSame('windows', $report['os_env']);
        self::assertSame('2.9.8', $report['toolchains']['composer']['version']);
        self::assertSame('3.13.1', $report['toolchains']['python']['version']);
        self::assertStringNotContainsString('alice', (string) $report['toolchains']['php']['binary']);
        self::assertStringContainsString('[REDACTED_USER]', (string) $report['toolchains']['php']['binary']);
    }
}
