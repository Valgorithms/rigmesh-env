<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env;

use Valgorithms\Rigmesh\Env\Toolchain\ToolchainProviderInterface;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

final class EnvDoctor
{
    /**
     * @param list<ToolchainProviderInterface> $providers
     */
    public function __construct(
        private readonly array $providers,
        private readonly ?OsEnvironment $osEnv = null,
        private readonly Provenance $provenance = Provenance::Measured,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function run(): array
    {
        $osEnv = $this->osEnv ?? HostOsDetector::detect();
        $toolchains = [];
        $allHealthy = true;

        foreach ($this->providers as $provider) {
            $info = $provider->inspect();
            $toolchains[$provider->name()] = $info;
            if (!($info['healthy'] ?? false)) {
                $allHealthy = false;
            }
        }

        $report = [
            'schema' => 'rigmesh.env.doctor.v1',
            'provenance' => $this->provenance->value,
            'os_env' => $osEnv->value,
            'healthy' => $allHealthy,
            'toolchains' => $toolchains,
        ];

        /** @var array<string, mixed> */
        return PrivacySanitizer::sanitizeArray($report);
    }
}
