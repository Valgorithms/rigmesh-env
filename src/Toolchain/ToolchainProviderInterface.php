<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Toolchain;

interface ToolchainProviderInterface
{
    public function name(): string;

    /**
     * @return array<string, mixed>
     */
    public function inspect(): array;
}
