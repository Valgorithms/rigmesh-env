<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Toolchain;

/**
 * Optional Python worker runtime inspection (used by ML hardware backends like OpenVINO/ONNX).
 */
final class PythonToolchainProvider implements ToolchainProviderInterface
{
    /**
     * @param list<string> $command
     */
    public function __construct(
        private readonly CommandRunnerInterface $runner,
        private readonly array $command = ['py', '-3', '--version'],
    ) {
    }

    public function name(): string
    {
        return 'python';
    }

    public function inspect(): array
    {
        $result = $this->runner->run($this->command);
        $raw = trim($result->stdout !== '' ? $result->stdout : $result->stderr);
        $version = null;
        if ($result->exitCode === 0 && preg_match('/Python\s+([0-9]+\.[0-9]+\.[0-9]+)/i', $raw, $m) === 1) {
            $version = $m[1];
        }

        return [
            'available' => $result->exitCode === 0 && $version !== null,
            'version' => $version,
            'healthy' => $result->exitCode === 0 && $version !== null && version_compare($version, '3.11.0', '>='),
        ];
    }
}
