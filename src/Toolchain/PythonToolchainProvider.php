<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Toolchain;

/**
 * Optional Python worker runtime inspection (used by ML hardware backends like OpenVINO/ONNX).
 */
final class PythonToolchainProvider implements ToolchainProviderInterface
{
    private const array DEFAULT_WINDOWS_COMMAND = ['py', '-3', '--version'];

    /**
     * @param list<string> $command
     * @param list<list<string>>|null $fallbackCommands
     */
    public function __construct(
        private readonly CommandRunnerInterface $runner,
        private readonly array $command = self::DEFAULT_WINDOWS_COMMAND,
        private readonly ?array $fallbackCommands = null,
    ) {
    }

    public function name(): string
    {
        return 'python';
    }

    public function inspect(): array
    {
        $candidates = [$this->command, ...$this->resolveFallbackCommands()];

        foreach ($candidates as $candidate) {
            $result = $this->runner->run($candidate);
            $raw = trim($result->stdout !== '' ? $result->stdout : $result->stderr);
            if ($result->exitCode === 0 && preg_match('/Python\s+([0-9]+\.[0-9]+\.[0-9]+)/i', $raw, $m) === 1) {
                $version = $m[1];

                return [
                    'available' => true,
                    'version' => $version,
                    'healthy' => version_compare($version, '3.11.0', '>='),
                ];
            }
        }

        return [
            'available' => false,
            'version' => null,
            'healthy' => false,
        ];
    }

    /**
     * @return list<list<string>>
     */
    private function resolveFallbackCommands(): array
    {
        if ($this->fallbackCommands !== null) {
            return $this->fallbackCommands;
        }

        if (PHP_OS_FAMILY !== 'Windows' || $this->command !== self::DEFAULT_WINDOWS_COMMAND) {
            return [];
        }

        $fallbacks = [['py', '--version']];
        foreach (self::discoverWindowsPythonExecutables() as $pythonExe) {
            $fallbacks[] = [$pythonExe, '--version'];
        }

        return $fallbacks;
    }

    /**
     * Discover real (non-WindowsApps) python.exe binaries on Windows PATH and
     * under %LOCALAPPDATA%\Programs\Python\Python3*\python.exe.
     *
     * @param list<string>|null $pathDirs
     * @return list<string>
     */
    public static function discoverWindowsPythonExecutables(
        ?array $pathDirs = null,
        ?string $localAppData = null,
    ): array {
        $found = [];
        $seen = [];

        $addIfReal = static function (string $candidate) use (&$found, &$seen): void {
            if (ProcOpenCommandRunner::isWindowsAppsStub($candidate) || !is_file($candidate)) {
                return;
            }
            $key = strtolower(str_replace('/', '\\', $candidate));
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $found[] = $candidate;
        };

        $dirs = $pathDirs ?? explode(PATH_SEPARATOR, (string) getenv('PATH'));
        foreach ($dirs as $dir) {
            $trimmed = trim($dir, " \t\"");
            if ($trimmed === '') {
                continue;
            }
            $addIfReal(rtrim($trimmed, "\\/") . DIRECTORY_SEPARATOR . 'python.exe');
        }

        $appData = $localAppData ?? ((string) (getenv('LOCALAPPDATA') ?: ''));
        if ($appData !== '') {
            $pattern = rtrim($appData, "\\/")
                . DIRECTORY_SEPARATOR . 'Programs'
                . DIRECTORY_SEPARATOR . 'Python'
                . DIRECTORY_SEPARATOR . 'Python3*'
                . DIRECTORY_SEPARATOR . 'python.exe';
            $matches = glob($pattern) ?: [];
            usort($matches, static fn (string $a, string $b): int => strnatcasecmp($b, $a));
            foreach ($matches as $match) {
                $addIfReal($match);
            }
        }

        return $found;
    }
}
