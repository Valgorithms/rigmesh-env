<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env;

final readonly class PhpVersionAssessment
{
    public function __construct(
        public string $installedVersion,
        public string $latestVersion,
        public string $status,
        public bool $compliant,
        public string $message,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'installed_version' => $this->installedVersion,
            'latest_version' => $this->latestVersion,
            'status' => $this->status,
            'compliant' => $this->compliant,
            'message' => $this->message,
        ];
    }
}
