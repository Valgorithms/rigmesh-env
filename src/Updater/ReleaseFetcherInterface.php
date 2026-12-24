<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Env\Updater;

use Valgorithms\Rigmesh\Protocol\Dto\ReleaseInfo;

interface ReleaseFetcherInterface
{
    public function fetchLatest(
        string $repository,
        bool $allowPrerelease = false,
        ?string $assetPattern = null,
    ): ?ReleaseInfo;

    public function downloadToFile(string $url, string $destinationPath): void;
}
