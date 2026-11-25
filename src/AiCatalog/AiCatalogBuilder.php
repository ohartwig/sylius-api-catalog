<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusApiCatalog\AiCatalog;

use Koh\SyliusAgentContracts\Context\AgentContext;
use Koh\SyliusAgentContracts\Model\AgentEndpoint;
use Koh\SyliusAgentContracts\Model\AgentSkill;
use Koh\SyliusAgentContracts\Registry\AgentEndpointRegistry;
use Koh\SyliusAgentContracts\Registry\AgentSkillRegistry;
use Koh\SyliusAgentContracts\Registry\ApiCatalogRegistry;

/**
 * Projects the registries into an AI Catalog (ai-catalog.io, v0.9) whose
 * entries also carry the ARD discovery terms (agenticresourcediscovery.org).
 *
 * The same registries feed the RFC 9727 linkset; this is a third serialisation
 * of them, which is why it lives next to the linkset rather than in a package
 * of its own. Like the linkset, it knows none of the bundles: an entry appears
 * because a bundle registered an endpoint, a skill or a describedby link.
 *
 * What it leaves out, on purpose:
 *  - OAuth and Web Bot Auth metadata. They are how a client authenticates to
 *    the artefacts listed here, not artefacts of their own; a client finds
 *    them through the 401 of the resource it calls.
 *  - Endpoints without a protocol (a plain JSON API, auth.md). The linkset,
 *    which is listed, describes those.
 *  - The agent-skills index. Each skill is listed by itself instead, with the
 *    media type the catalog defines for it; the index has none.
 */
final class AiCatalogBuilder
{
    public const SPEC_VERSION = '0.9';

    /** Protocol tokens not listed as entries of their own (see the class comment). */
    private const EXCLUDED_PROTOCOLS = ['oauth2', 'web-bot-auth', 'agent-skills'];

    /** The catalog's known types (ai-catalog §Catalog Entry), per protocol token. */
    private const PROTOCOL_TYPES = [
        'mcp' => 'application/mcp-server-card+json',
        'a2a' => 'application/a2a-agent-card+json',
    ];

    /** Agent-skills artifact types (AgentSkill::$type) to catalog media types. */
    private const SKILL_TYPES = [
        'skill-md' => 'application/agent-skills+md',
        'archive' => 'application/agent-skills+zip',
    ];

    /**
     * ARD representativeQueries per protocol: what a user asks that this
     * artefact answers. A registry builds its semantic index from them.
     * `%shop%` is replaced with the channel name.
     */
    public const DEFAULT_QUERIES = [
        'mcp' => [
            'search the %shop% catalogue',
            'look up price and availability of a product at %shop%',
            'manage the %shop% product catalogue as a shop administrator',
        ],
        'a2a' => [
            'ask %shop% which products it carries',
            'find a product at %shop% and prepare a cart for it',
        ],
        'ucp' => [
            'search %shop% products over the Universal Commerce Protocol',
            'hand a product selection to the buyer\'s cart at %shop%',
        ],
        'acp' => [
            'build a cart at %shop% for the buyer to check out',
            'start an Agentic Commerce Protocol checkout at %shop%',
        ],
        'poppy' => [
            'let my personal agent sign in to %shop% on my behalf',
            'start a Personal Agent Protocol session with %shop%',
        ],
        'api-catalog' => [
            'which APIs does %shop% offer',
            'find the OpenAPI description of the %shop% agent API',
        ],
        'llms' => [
            'what does %shop% sell',
            'summarise the %shop% shop and its categories',
        ],
    ];

    /**
     * @param array<string, list<string>> $queries overrides DEFAULT_QUERIES per key
     */
    public function __construct(
        private readonly AgentEndpointRegistry $endpoints,
        private readonly AgentSkillRegistry $skills,
        private readonly ApiCatalogRegistry $apiCatalog,
        private readonly array $queries = [],
    ) {
    }

    /**
     * Null when nothing is registered.
     *
     * @return array{specVersion: string, host: array<string, string>, entries: list<array<string, mixed>>}|null
     */
    public function build(AgentContext $context): ?array
    {
        $publisher = $this->publisher($context);
        $shop = $context->channel->getName() ?? (string) $context->channel->getCode();

        $entries = [];
        $hasSkillsIndex = false;

        foreach ($this->endpoints->all($context) as $endpoint) {
            if ('agent-skills' === $endpoint->protocol) {
                $hasSkillsIndex = true;
            }

            if (null === $endpoint->protocol || \in_array($endpoint->protocol, self::EXCLUDED_PROTOCOLS, true)) {
                continue;
            }

            $entries[] = $this->entry(
                identifier: \sprintf('urn:air:%s:%s', $publisher, $endpoint->protocol),
                displayName: $endpoint->title,
                type: self::PROTOCOL_TYPES[$endpoint->protocol] ?? $endpoint->contentType,
                url: $this->absolute($context, $endpoint),
                description: $endpoint->description,
                queries: $this->queries($endpoint->protocol, $shop),
            );
        }

        // A skill's default URL is the one the agent-skills bundle serves; it
        // exists only where that bundle registered its index.
        if ($hasSkillsIndex) {
            foreach ($this->skills->all($context) as $skill) {
                $entry = $this->skill($context, $publisher, $skill, $shop);
                if (null !== $entry) {
                    $entries[] = $entry;
                }
            }
        }

        $catalogEntries = $this->apiCatalog->all($context);
        if ([] !== $catalogEntries) {
            $entries[] = $this->entry(
                identifier: \sprintf('urn:air:%s:api-catalog', $publisher),
                displayName: 'API catalog',
                type: 'application/linkset+json',
                url: $context->url('/.well-known/api-catalog'),
                description: 'RFC 9727 linkset of every API this shop serves.',
                queries: $this->queries('api-catalog', $shop),
            );
        }

        // Documents describing the shop as a whole (llms.txt and friends) are
        // registered as describedby links of the origin itself.
        $listed = array_column($entries, 'url');
        foreach ($catalogEntries as $catalogEntry) {
            if (rtrim($catalogEntry->anchor, '/') !== rtrim($context->baseUrl, '/')) {
                continue;
            }

            foreach ($catalogEntry->describedBy as $target) {
                if (\in_array($target->href, $listed, true)) {
                    continue;
                }

                $name = basename((string) parse_url($target->href, \PHP_URL_PATH));
                $entries[] = $this->entry(
                    identifier: \sprintf('urn:air:%s:%s', $publisher, $name),
                    displayName: null === $catalogEntry->title ? $name : \sprintf('%s (%s)', $catalogEntry->title, $name),
                    type: $target->type ?? 'application/octet-stream',
                    url: $target->href,
                    description: null,
                    queries: $this->queries(str_starts_with($name, 'llms') ? 'llms' : $name, $shop),
                );
                $listed[] = $target->href;
            }
        }

        if ([] === $entries) {
            return null;
        }

        return [
            'specVersion' => self::SPEC_VERSION,
            'host' => [
                'displayName' => $shop,
                // A domain name, which ai-catalog admits as a host identifier.
                // Not did:web: that would promise a DID document this origin
                // does not serve.
                'identifier' => $publisher,
                'documentationUrl' => $context->url('/'),
            ],
            'entries' => $entries,
        ];
    }

    /** @return array<string, mixed>|null */
    private function skill(AgentContext $context, string $publisher, AgentSkill $skill, string $shop): ?array
    {
        $type = self::SKILL_TYPES[$skill->type] ?? null;
        if (null === $type) {
            return null;
        }

        $queries = $this->queries('skill:'.$skill->id, $shop);
        if ([] === $queries) {
            $queries = [
                \sprintf('%s at %s', $skill->name, $shop),
                $skill->description,
            ];
        }

        return $this->entry(
            identifier: \sprintf('urn:air:%s:skills/%s:skill', $publisher, $skill->id),
            displayName: $skill->name,
            type: $type,
            url: $skill->url ?? $context->url('/.well-known/agent-skills/'.$skill->id.'/SKILL.md'),
            description: $skill->description,
            queries: $queries,
            tags: $skill->tags,
        );
    }

    /**
     * @param list<string> $queries
     * @param list<string> $tags
     *
     * @return array<string, mixed>
     */
    private function entry(
        string $identifier,
        string $displayName,
        string $type,
        string $url,
        ?string $description,
        array $queries,
        array $tags = [],
    ): array {
        $entry = [
            'identifier' => $identifier,
            'displayName' => $displayName,
            'type' => $type,
            'url' => $url,
        ];

        if (null !== $description && '' !== $description) {
            $entry['description'] = $description;
        }

        if ([] !== $tags) {
            $entry['tags'] = $tags;
        }

        if ([] !== $queries) {
            $entry['representativeQueries'] = $queries;
        }

        return $entry;
    }

    /** @return list<string> */
    private function queries(string $key, string $shop): array
    {
        $queries = $this->queries[$key] ?? self::DEFAULT_QUERIES[$key] ?? [];

        return array_map(static fn (string $q): string => str_replace('%shop%', $shop, $q), $queries);
    }

    private function absolute(AgentContext $context, AgentEndpoint $endpoint): string
    {
        return str_starts_with($endpoint->path, 'http') ? $endpoint->path : $context->url($endpoint->path);
    }

    /**
     * The {publisher} segment of urn:air: the channel's host, from the context
     * rather than the request so a Host header cannot rename the publisher.
     */
    private function publisher(AgentContext $context): string
    {
        $host = parse_url($context->baseUrl, \PHP_URL_HOST);

        return \is_string($host) && '' !== $host ? strtolower($host) : (string) $context->channel->getCode();
    }
}
