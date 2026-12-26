<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Tests;

use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Env\Toolchain\CommandResult;
use Valgorithms\Rigmesh\Env\Toolchain\CommandRunnerInterface;
use Valgorithms\Rigmesh\Env\Toolchain\ProcOpenCommandRunner;
use Valgorithms\Rigmesh\Env\Toolchain\PythonToolchainProvider;

final class WindowsToolchainTest extends TestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        $this->tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-env-win-' . bin2hex(random_bytes(6));
        mkdir($this->tempRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempRoot);
    }

    public function testResolveWindowsCommandPrefersPharOverExeAndBat(): void
    {
        $batDir = $this->makeDir('bat');
        $exeDir = $this->makeDir('exe');
        $pharDir = $this->makeDir('phar');

        $this->touchFile($batDir . DIRECTORY_SEPARATOR . 'composer.bat');
        $this->touchFile($exeDir . DIRECTORY_SEPARATOR . 'composer.exe');
        $pharPath = $this->touchFile($pharDir . DIRECTORY_SEPARATOR . 'composer.phar');

        $resolved = ProcOpenCommandRunner::resolveWindowsCommand(
            ['composer', '--version', '--no-ansi'],
            [$batDir, $exeDir, $pharDir],
            'C:\\php\\php.exe',
            'C:\\Windows\\System32\\cmd.exe',
        );

        self::assertSame(['C:\\php\\php.exe', $pharPath, '--version', '--no-ansi'], $resolved);
    }

    public function testResolveWindowsCommandPrefersNonStoreExeOverStoreStubAndScript(): void
    {
        $storeDir = $this->makeDir('Microsoft' . DIRECTORY_SEPARATOR . 'WindowsApps');
        $realDir = $this->makeDir('real');
        $batDir = $this->makeDir('bat');

        $this->touchFile($storeDir . DIRECTORY_SEPARATOR . 'python.exe');
        $realExe = $this->touchFile($realDir . DIRECTORY_SEPARATOR . 'python.exe');
        $this->touchFile($batDir . DIRECTORY_SEPARATOR . 'python.bat');

        $resolved = ProcOpenCommandRunner::resolveWindowsCommand(
            ['python', '--version'],
            [$storeDir, $realDir, $batDir],
            'C:\\php\\php.exe',
            'C:\\Windows\\System32\\cmd.exe',
        );

        self::assertSame([$realExe, '--version'], $resolved);
        self::assertSame(
            ['python', '--version'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['python', '--version'],
                [$storeDir],
                'C:\\php\\php.exe',
                'C:\\Windows\\System32\\cmd.exe',
            ),
        );
        self::assertSame(
            [$realExe, '--version'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['python.exe', '--version'],
                [$storeDir, $realDir],
                'C:\\php\\php.exe',
                'C:\\Windows\\System32\\cmd.exe',
            ),
        );
    }

    public function testResolveWindowsCommandWrapsBatCmdAndExplicitLauncherPaths(): void
    {
        $batDir = $this->makeDir('scripts-bat');
        $cmdDir = $this->makeDir('scripts-cmd');

        $batPath = $this->touchFile($batDir . DIRECTORY_SEPARATOR . 'composer.bat');
        $cmdPath = $this->touchFile($cmdDir . DIRECTORY_SEPARATOR . 'tool.cmd');

        self::assertSame(
            ['C:\\Windows\\System32\\cmd.exe', '/d', '/c', $batPath, '--version'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['composer', '--version'],
                [$batDir],
                'C:\\php\\php.exe',
                'C:\\Windows\\System32\\cmd.exe',
            ),
        );
        self::assertSame(
            ['C:\\Windows\\System32\\cmd.exe', '/d', '/c', $cmdPath, '--help'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['tool', '--help'],
                [$cmdDir],
                'C:\\php\\php.exe',
                'C:\\Windows\\System32\\cmd.exe',
            ),
        );
        self::assertSame(
            ['C:\\php\\php.exe', 'C:\\tools\\composer.phar', '--version'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['C:\\tools\\composer.phar', '--version'],
                [],
                'C:\\php\\php.exe',
                'C:\\Windows\\System32\\cmd.exe',
            ),
        );
        self::assertSame(
            ['C:\\Windows\\System32\\cmd.exe', '/d', '/c', 'C:\\tools\\composer.bat', '--version'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['C:\\tools\\composer.bat', '--version'],
                [],
                'C:\\php\\php.exe',
                'C:\\Windows\\System32\\cmd.exe',
            ),
        );
        self::assertSame(
            ['C:\\Windows\\System32\\cmd.exe', '/d', '/c', 'C:\\tools\\tool.CMD', '--version'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['C:\\tools\\tool.CMD', '--version'],
                [],
                'C:\\php\\php.exe',
                'C:\\Windows\\System32\\cmd.exe',
            ),
        );
        self::assertSame(
            ['C:\\Windows\\System32\\cmd.exe', '/d', '/c', 'composer.bat', '--version'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['composer.bat', '--version'],
                [],
                'C:\\php\\php.exe',
                'C:\\Windows\\System32\\cmd.exe',
            ),
        );
    }

    public function testResolveWindowsCommandPassesThroughUnknownAndExplicitExe(): void
    {
        self::assertSame(
            [],
            ProcOpenCommandRunner::resolveWindowsCommand([], [], 'C:\\php\\php.exe', 'cmd.exe'),
        );
        self::assertSame(
            ['unknown-rigmesh-cli', '--version'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['unknown-rigmesh-cli', '--version'],
                [$this->tempRoot],
                'C:\\php\\php.exe',
                'cmd.exe',
            ),
        );
        self::assertSame(
            ['C:\\Tools\\real.exe', '--version'],
            ProcOpenCommandRunner::resolveWindowsCommand(
                ['C:\\Tools\\real.exe', '--version'],
                [],
                'C:\\php\\php.exe',
                'cmd.exe',
            ),
        );
    }

    public function testPythonToolchainProviderFallsBackWhenPyMinusThreeFails(): void
    {
        $calls = [];
        $runner = new class ($calls) implements CommandRunnerInterface {
            /**
             * @param list<list<string>> $calls
             */
            public function __construct(private array &$calls)
            {
            }

            public function run(array $command): CommandResult
            {
                $this->calls[] = $command;

                return match ($command) {
                    ['py', '-3', '--version'] => new CommandResult(2, '', 'Unknown option: -3'),
                    ['py', '--version'] => new CommandResult(0, 'Python 3.13.1'),
                    default => new CommandResult(127, '', 'not found'),
                };
            }
        };

        $provider = new PythonToolchainProvider(
            $runner,
            ['py', '-3', '--version'],
            [['py', '--version']],
        );

        $info = $provider->inspect();

        self::assertSame([['py', '-3', '--version'], ['py', '--version']], $calls);
        self::assertSame(
            ['available' => true, 'version' => '3.13.1', 'healthy' => true],
            $info,
        );
    }

    public function testPythonToolchainProviderStopsAtFirstMatchedVersionAndFlagsOldVersion(): void
    {
        $calls = [];
        $runner = new class ($calls) implements CommandRunnerInterface {
            /**
             * @param list<list<string>> $calls
             */
            public function __construct(private array &$calls)
            {
            }

            public function run(array $command): CommandResult
            {
                $this->calls[] = $command;

                return match ($command) {
                    ['py', '-3', '--version'] => new CommandResult(2, '', 'Unknown option: -3'),
                    ['py', '--version'] => new CommandResult(0, 'Python 3.10.12'),
                    ['C:\\Python313\\python.exe', '--version'] => new CommandResult(0, 'Python 3.13.1'),
                    default => new CommandResult(127, '', 'not found'),
                };
            }
        };

        $provider = new PythonToolchainProvider(
            $runner,
            ['py', '-3', '--version'],
            [['py', '--version'], ['C:\\Python313\\python.exe', '--version']],
        );

        $info = $provider->inspect();

        self::assertSame([['py', '-3', '--version'], ['py', '--version']], $calls);
        self::assertSame(
            ['available' => true, 'version' => '3.10.12', 'healthy' => false],
            $info,
        );
    }

    public function testPythonToolchainProviderReturnsUnavailableWhenAllCandidatesFail(): void
    {
        $runner = new class implements CommandRunnerInterface {
            public function run(array $command): CommandResult
            {
                return new CommandResult(127, '', 'Failed to launch');
            }
        };

        $provider = new PythonToolchainProvider(
            $runner,
            ['py', '-3', '--version'],
            [['py', '--version']],
        );

        self::assertSame(
            ['available' => false, 'version' => null, 'healthy' => false],
            $provider->inspect(),
        );
    }

    public function testDiscoverWindowsPythonExecutablesSkipsStoreStubAndSortsNewestFirst(): void
    {
        $storeDir = $this->makeDir('Microsoft' . DIRECTORY_SEPARATOR . 'WindowsApps');
        $localAppData = $this->makeDir('LocalAppData');
        $py311Dir = $this->makeDir('LocalAppData' . DIRECTORY_SEPARATOR . 'Programs' . DIRECTORY_SEPARATOR . 'Python' . DIRECTORY_SEPARATOR . 'Python311');
        $py313Dir = $this->makeDir('LocalAppData' . DIRECTORY_SEPARATOR . 'Programs' . DIRECTORY_SEPARATOR . 'Python' . DIRECTORY_SEPARATOR . 'Python313');

        $this->touchFile($storeDir . DIRECTORY_SEPARATOR . 'python.exe');
        $py311 = $this->touchFile($py311Dir . DIRECTORY_SEPARATOR . 'python.exe');
        $py313 = $this->touchFile($py313Dir . DIRECTORY_SEPARATOR . 'python.exe');

        $found = PythonToolchainProvider::discoverWindowsPythonExecutables([$storeDir], $localAppData);

        self::assertSame([$py313, $py311], $found);
    }

    private function makeDir(string $relative): string
    {
        $path = $this->tempRoot . DIRECTORY_SEPARATOR . $relative;
        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }

        return $path;
    }

    private function touchFile(string $path): string
    {
        file_put_contents($path, '');

        return $path;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
