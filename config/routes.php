<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

use Koh\SyliusApiCatalog\Controller\AiCatalogController;
use Koh\SyliusApiCatalog\Controller\ApiCatalogController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->add('koh_api_catalog', '/.well-known/api-catalog')
        ->controller(ApiCatalogController::class)
        ->methods(['GET', 'HEAD']);

    // ARD's well-known path, and the ai-catalog path it replaced: consumers
    // may still consult the older one, and today's scanners only do.
    $routes->add('koh_ai_catalog_ard', '/.well-known/ard.json')
        ->controller(AiCatalogController::class)
        ->methods(['GET', 'HEAD']);

    $routes->add('koh_ai_catalog', '/.well-known/ai-catalog.json')
        ->controller(AiCatalogController::class)
        ->methods(['GET', 'HEAD']);
};
