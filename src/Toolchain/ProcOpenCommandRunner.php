<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Toolchain;

/**
 * Cross-OS blocking command runner for short CLI inspections (php -v, composer --version).
 * Avoids shell invocation by using proc_open() array form on PHP 8.6.
 */
final class ProcOpenCommandRunner implements CommandRunnerInterface
{
    public function run(array $command): CommandResult
    {
        if ($command === []) {
            return new CommandResult(1, '', 'Empty command.');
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
}
