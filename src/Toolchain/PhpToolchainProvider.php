<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Toolchain;

use Valgorithms\Rigmesh\Env\PhpIniBuilder;
use Valgorithms\Rigmesh\Env\PhpVersionPolicy;

final class PhpToolchainProvider implements ToolchainProviderInterface
{
    public function __construct(
        private readonly PhpVersionPolicy $policy = new PhpVersionPolicy(),
        private readonly PhpIniBuilder $iniBuilder = new PhpIniBuilder(),
        private readonly ?string $versionOverride = null,
        /** @var list<string>|null */
        private readonly ?array $loadedExtensionsOverride = null,
        private readonly ?string $binaryPathOverride = null,
    ) {
    }

    public function name(): string
    {
        return 'php';
    }

    public function inspect(): array
    {
        $version = $this->versionOverride ?? PHP_VERSION;
        $extensions = $this->loadedExtensionsOverride ?? get_loaded_extensions();
        sort($extensions, SORT_NATURAL | SORT_FLAG_CASE);

        $assessment = $this->policy->assess($version);
        $missingRequired = $this->iniBuilder->missingRequiredExtensions($extensions);

        return [
            'available' => true,
            'binary' => $this->binaryPathOverride ?? PHP_BINARY,
            'sapi' => PHP_SAPI,
            'version' => $assessment->toArray(),
            'missing_required_extensions' => $missingRequired,
            'loaded_extensions_count' => count($extensions),
            'healthy' => $assessment->compliant && $missingRequired === [],
        ];
    }
}
