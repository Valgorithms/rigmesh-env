<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Toolchain;

final readonly class CommandResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr = '',
    ) {
    }
}
