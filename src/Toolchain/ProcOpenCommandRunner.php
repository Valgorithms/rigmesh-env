<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Toolchain;

/**
 * Cross-OS blocking command runner for short CLI inspections (php -v, composer --version).
 * Avoids shell invocation by using proc_open() array form on PHP 8.6, while resolving
 * Windows .phar, non-Store .exe, and .bat/.cmd launchers so CreateProcessW succeeds.
 */
final class ProcOpenCommandRunner implements CommandRunnerInterface
{
    public function run(array $command): CommandResult
    {
        if ($command === []) {
            return new CommandResult(1, '', 'Empty command.');
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $command = self::resolveWindowsCommand($command);
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return new CommandResult(127, '', 'Failed to launch command: ' . $command[0]);
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($proc);

        return new CommandResult($exitCode, $stdout, $stderr);
    }

    /**
     * Resolve Windows executable launchers for proc_open(..., ['bypass_shell' => true]).
     *
     * For bare names (no directory separator):
     * 1. Prefer <cmd>.phar launched via the PHP binary.
     * 2. Prefer <cmd>.exe, skipping Microsoft Store WindowsApps alias stubs.
     * 3. Prefer <cmd>.bat or <cmd>.cmd launched via COMSPEC /d /c.
     *
     * For paths ending in .phar, .bat, or .cmd, wrap them in the appropriate launcher.
     *
     * @param list<string> $command
     * @param list<string>|null $pathDirs
     * @return list<string>
     */
    public static function resolveWindowsCommand(
        array $command,
        ?array $pathDirs = null,
        ?string $phpBinary = null,
        ?string $comSpec = null,
    ): array {
        if ($command === []) {
            return [];
        }

        $executable = $command[0];
        if ($executable === '') {
            return $command;
        }

        $args = array_slice($command, 1);
        $php = ($phpBinary !== null && $phpBinary !== '') ? $phpBinary : PHP_BINARY;
        $shell = ($comSpec !== null && $comSpec !== '') ? $comSpec : ((string) (getenv('COMSPEC') ?: 'cmd.exe'));
        $ext = strtolower(pathinfo($executable, PATHINFO_EXTENSION));

        if (strpbrk($executable, "\\/") !== false) {
            return match ($ext) {
                'phar' => [$php, $executable, ...$args],
                'bat', 'cmd' => [$shell, '/d', '/c', $executable, ...$args],
                default => $command,
            };
        }

        $dirs = $pathDirs ?? explode(PATH_SEPARATOR, (string) getenv('PATH'));
        $cleanDirs = [];
        foreach ($dirs as $dir) {
            $trimmed = trim($dir, " \t\"");
            if ($trimmed !== '') {
                $cleanDirs[] = rtrim($trimmed, "\\/");
            }
        }

        if ($ext === 'phar') {
            foreach ($cleanDirs as $dir) {
                $candidate = $dir . DIRECTORY_SEPARATOR . $executable;
                if (is_file($candidate)) {
                    return [$php, $candidate, ...$args];
                }
            }

            return [$php, $executable, ...$args];
        }

        if ($ext === 'bat' || $ext === 'cmd') {
            foreach ($cleanDirs as $dir) {
                $candidate = $dir . DIRECTORY_SEPARATOR . $executable;
                if (is_file($candidate)) {
                    return [$shell, '/d', '/c', $candidate, ...$args];
                }
            }

            return [$shell, '/d', '/c', $executable, ...$args];
        }

        if ($ext === 'exe') {
            foreach ($cleanDirs as $dir) {
                $candidate = $dir . DIRECTORY_SEPARATOR . $executable;
                if (!self::isWindowsAppsStub($candidate) && is_file($candidate)) {
                    return [$candidate, ...$args];
                }
            }

            return $command;
        }

        $firstPhar = null;
        $firstExe = null;
        $firstScript = null;

        foreach ($cleanDirs as $dir) {
            if ($firstPhar === null) {
                $pharCandidate = $dir . DIRECTORY_SEPARATOR . $executable . '.phar';
                if (is_file($pharCandidate)) {
                    $firstPhar = $pharCandidate;
                }
            }

            if ($firstExe === null) {
                $exeCandidate = $dir . DIRECTORY_SEPARATOR . $executable . '.exe';
                if (!self::isWindowsAppsStub($exeCandidate) && is_file($exeCandidate)) {
                    $firstExe = $exeCandidate;
                }
            }

            if ($firstScript === null) {
                foreach (['.bat', '.cmd'] as $scriptExt) {
                    $scriptCandidate = $dir . DIRECTORY_SEPARATOR . $executable . $scriptExt;
                    if (is_file($scriptCandidate)) {
                        $firstScript = $scriptCandidate;
                        break;
                    }
                }
            }
        }

        if ($firstPhar !== null) {
            return [$php, $firstPhar, ...$args];
        }

        if ($firstExe !== null) {
            return [$firstExe, ...$args];
        }

        if ($firstScript !== null) {
            return [$shell, '/d', '/c', $firstScript, ...$args];
        }

        return $command;
    }

    public static function isWindowsAppsStub(string $path): bool
    {
        return str_contains(strtolower(str_replace('/', '\\', $path)), '\\microsoft\\windowsapps\\');
    }
}
