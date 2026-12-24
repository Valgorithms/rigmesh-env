<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Updater;

final readonly class UpdatePolicy
{
    public function __construct(
        public bool $enabled = true,
        public bool $autoApply = false,
        public bool $requireChecksum = true,
        public bool $allowPrerelease = false,
        public string $channel = 'stable',
    ) {
    }
}
