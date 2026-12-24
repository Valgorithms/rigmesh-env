<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Toolchain;

interface CommandRunnerInterface
{
    /**
     * @param list<string> $command
     */
    public function run(array $command): CommandResult;
}
