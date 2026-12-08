<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusApiCatalog\Controller;

use Koh\SyliusAgentContracts\Context\AgentContextFactoryInterface;
use Koh\SyliusAgentContracts\Http\AgentJsonResponder;
use Koh\SyliusAgentContracts\Registry\ApiCatalogRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the RFC 9727 API catalog.
 *
 * The linkset is assembled from every installed bundle, which is the whole
 * reason this package can exist separately from the APIs it describes.
 */
final class ApiCatalogController
{
    public const CONTENT_TYPE = 'application/linkset+json';

    /** Profile URI registered by RFC 9727 §7.3, signalled per §4.2. */
    public const PROFILE = 'https://www.rfc-editor.org/info/rfc9727';

    public function __construct(
        private readonly ApiCatalogRegistry $registry,
        private readonly AgentContextFactoryInterface $contextFactory,
        private readonly AgentJsonResponder $responder,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $context = $this->contextFactory->create();
        $entries = $this->registry->all($context);

        // RFC 9727 §2: a publisher supporting the well-known URI SHALL resolve
        // GET with a catalog document. With no API bundle installed that is a
        // valid, empty linkset (RFC 9264) rather than a 404, so a client can
        // tell "supports the URI, lists nothing yet" from "does not support it".
        $response = $this->responder->respond(
            ['linkset' => array_map(static fn ($entry): array => $entry->toArray(), $entries)],
            self::CONTENT_TYPE.'; profile="'.self::PROFILE.'"',
            request: $request,
        );

        // RFC 9727 §2: HEAD (and GET) carry the api-catalog link relation of §3.
        $response->headers->set('Link', \sprintf(
            '<%s>; rel="api-catalog"; type="%s"',
            $context->url('/.well-known/api-catalog'),
            self::CONTENT_TYPE,
        ));

        return $response;
    }
}
