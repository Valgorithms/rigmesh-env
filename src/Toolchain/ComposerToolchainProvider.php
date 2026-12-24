<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Toolchain;

final class ComposerToolchainProvider implements ToolchainProviderInterface
{
    /**
     * @param list<string> $command
     */
    public function __construct(
        private readonly CommandRunnerInterface $runner,
        private readonly array $command = ['composer', '--version', '--no-ansi'],
    ) {
    }

    public function name(): string
    {
        return 'composer';
    }

    public function inspect(): array
    {
        $result = $this->runner->run($this->command);
        $version = null;
        if ($result->exitCode === 0 && preg_match('/Composer version\s+([0-9]+\.[0-9]+\.[0-9]+)/i', $result->stdout, $m) === 1) {
            $version = $m[1];
        }

        return [
            'available' => $result->exitCode === 0,
            'version' => $version,
            'healthy' => $result->exitCode === 0 && $version !== null,
        ];
    }
}
