<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusApiCatalog\Controller;

use Koh\SyliusAgentContracts\Context\AgentContextFactoryInterface;
use Koh\SyliusAgentContracts\Http\AgentJsonResponder;
use Koh\SyliusApiCatalog\AiCatalog\AiCatalogBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves the AI Catalog at /.well-known/ard.json and /.well-known/ai-catalog.json.
 *
 * Two paths, one document: ARD names ard.json as the well-known location and
 * ai-catalog.json as its predecessor, which consumers may still consult — and
 * the scanners in use today look only there.
 *
 * Served as application/json rather than application/ai-catalog+json. The
 * catalog spec admits a generic JSON type (§Link Relation Discovery, step 4),
 * and consumers that check for JSON by exact media type would otherwise skip it.
 */
final class AiCatalogController
{
    public const CONTENT_TYPE = 'application/json';

    public function __construct(
        private readonly AiCatalogBuilder $builder,
        private readonly AgentContextFactoryInterface $contextFactory,
        private readonly AgentJsonResponder $responder,
        private readonly bool $enabled = true,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->enabled) {
            throw new NotFoundHttpException('The AI catalog is disabled.');
        }

        $catalog = $this->builder->build($this->contextFactory->create());

        // Same reasoning as the linkset: an empty catalog claims the origin
        // offers nothing, which is not what "nothing is installed" means.
        if (null === $catalog) {
            throw new NotFoundHttpException('No AI catalog entries are registered.');
        }

        return $this->responder->respond($catalog, self::CONTENT_TYPE, request: $request);
    }
}
