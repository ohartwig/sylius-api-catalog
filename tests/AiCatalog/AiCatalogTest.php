<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusApiCatalog\Tests\AiCatalog;

use Koh\SyliusAgentContracts\Context\AgentContext;
use Koh\SyliusAgentContracts\Context\AgentContextFactoryInterface;
use Koh\SyliusAgentContracts\Http\AgentJsonResponder;
use Koh\SyliusAgentContracts\Model\AgentEndpoint;
use Koh\SyliusAgentContracts\Model\AgentSkill;
use Koh\SyliusAgentContracts\Model\ApiCatalogEntry;
use Koh\SyliusAgentContracts\Model\LinkTarget;
use Koh\SyliusAgentContracts\Provider\AgentEndpointProviderInterface;
use Koh\SyliusAgentContracts\Provider\AgentSkillProviderInterface;
use Koh\SyliusAgentContracts\Provider\ApiCatalogEntryProviderInterface;
use Koh\SyliusAgentContracts\Registry\AgentEndpointRegistry;
use Koh\SyliusAgentContracts\Registry\AgentSkillRegistry;
use Koh\SyliusAgentContracts\Registry\ApiCatalogRegistry;
use Koh\SyliusApiCatalog\AiCatalog\AiCatalogBuilder;
use Koh\SyliusApiCatalog\Controller\AiCatalogController;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Channel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The document is checked against what consumers validate: the ai-catalog
 * Level 2 structure (specVersion, host, entries with identifier, type and
 * exactly one of url/data) and the ARD discovery terms.
 */
final class AiCatalogTest extends TestCase
{
    public function testTheDocumentHasTheDiscoverableCatalogStructure(): void
    {
        $catalog = $this->catalog();

        self::assertSame('0.9', $catalog['specVersion']);
        self::assertSame('Tabakhaus', $catalog['host']['displayName']);
        self::assertSame('shop.example.com', $catalog['host']['identifier']);
        self::assertNotEmpty($catalog['entries']);

        foreach ($catalog['entries'] as $entry) {
            self::assertMatchesRegularExpression('/^urn:air:shop\.example\.com:[^:]+(:[^:]+)?$/', $entry['identifier']);
            self::assertNotSame('', $entry['displayName']);
            self::assertNotSame('', $entry['type']);
            self::assertArrayHasKey('url', $entry);
            self::assertArrayNotHasKey('data', $entry, 'exactly one of url or data');
            self::assertStringStartsWith('https://shop.example.com/', $entry['url']);
        }
    }

    public function testIdentifiersAreUnique(): void
    {
        $ids = array_column($this->catalog()['entries'], 'identifier');

        self::assertSame($ids, array_values(array_unique($ids)));
    }

    public function testProtocolCardsCarryTheCatalogMediaTypes(): void
    {
        $entries = $this->byIdentifier();

        self::assertSame('application/mcp-server-card+json', $entries['urn:air:shop.example.com:mcp']['type']);
        self::assertSame('https://shop.example.com/.well-known/mcp/server-card.json', $entries['urn:air:shop.example.com:mcp']['url']);
        self::assertSame('application/a2a-agent-card+json', $entries['urn:air:shop.example.com:a2a']['type']);
        self::assertSame('application/json', $entries['urn:air:shop.example.com:ucp']['type']);
    }

    /** Each skill stands on its own, at the URL the agent-skills bundle serves. */
    public function testSkillsAreListedOneByOne(): void
    {
        $skill = $this->byIdentifier()['urn:air:shop.example.com:skills/catalogue-search:skill'];

        self::assertSame('application/agent-skills+md', $skill['type']);
        self::assertSame('https://shop.example.com/.well-known/agent-skills/catalogue-search/SKILL.md', $skill['url']);
        self::assertSame(['commerce', 'search'], $skill['tags']);
        self::assertCount(2, $skill['representativeQueries']);
    }

    /** Without the index there is no bundle serving the default skill URL. */
    public function testSkillsAreLeftOutWithoutTheSkillsIndex(): void
    {
        $catalog = $this->catalog(endpoints: [new AgentEndpoint('/.well-known/mcp/server-card.json', 'MCP server card', protocol: 'mcp')]);

        self::assertSame(
            ['urn:air:shop.example.com:mcp', 'urn:air:shop.example.com:api-catalog', 'urn:air:shop.example.com:llms.txt', 'urn:air:shop.example.com:llms-full.txt'],
            array_column($catalog['entries'], 'identifier'),
        );
    }

    public function testTheLinksetAndTheShopDocumentsAreListed(): void
    {
        $entries = $this->byIdentifier();

        self::assertSame('application/linkset+json', $entries['urn:air:shop.example.com:api-catalog']['type']);
        self::assertSame('https://shop.example.com/.well-known/api-catalog', $entries['urn:air:shop.example.com:api-catalog']['url']);
        self::assertSame('text/plain', $entries['urn:air:shop.example.com:llms.txt']['type']);
        self::assertSame('Shop overview (llms.txt)', $entries['urn:air:shop.example.com:llms.txt']['displayName']);
        self::assertSame('text/markdown', $entries['urn:air:shop.example.com:llms-full.txt']['type']);
    }

    /**
     * Authentication metadata and plain APIs are reached through what is
     * listed; listing them as artefacts would invite an agent to "use" them.
     */
    public function testAuthPlumbingAndProtocolLessEndpointsAreNotListed(): void
    {
        $urls = array_column($this->catalog()['entries'], 'url');

        self::assertNotContains('https://shop.example.com/.well-known/oauth-protected-resource', $urls);
        self::assertNotContains('https://shop.example.com/.well-known/http-message-signatures-directory', $urls);
        self::assertNotContains('https://shop.example.com/auth.md', $urls);
        self::assertNotContains('https://shop.example.com/.well-known/agent-skills/index.json', $urls);
    }

    public function testKnownEntriesCarryRepresentativeQueriesNamingTheShop(): void
    {
        $queries = $this->byIdentifier()['urn:air:shop.example.com:mcp']['representativeQueries'];

        self::assertGreaterThanOrEqual(2, \count($queries));
        self::assertLessThanOrEqual(5, \count($queries));
        self::assertStringContainsString('Tabakhaus', $queries[0]);
    }

    public function testConfiguredQueriesReplaceTheDefault(): void
    {
        $builder = new AiCatalogBuilder(
            new AgentEndpointRegistry([$this->endpointProvider($this->endpoints())]),
            new AgentSkillRegistry([]),
            new ApiCatalogRegistry([]),
            ['mcp' => ['find %shop% cigars', 'order pipe tobacco']],
        );

        $entries = array_column((array) $builder->build($this->context())['entries'], null, 'identifier');

        self::assertSame(['find Tabakhaus cigars', 'order pipe tobacco'], $entries['urn:air:shop.example.com:mcp']['representativeQueries']);
    }

    /** The publisher segment comes from the channel URL, not the Host header. */
    public function testThePublisherIsTheChannelHost(): void
    {
        $json = json_encode($this->catalog(), \JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('attacker', $json);
    }

    public function testNothingRegisteredMeansNoCatalog(): void
    {
        $builder = new AiCatalogBuilder(new AgentEndpointRegistry([]), new AgentSkillRegistry([]), new ApiCatalogRegistry([]));

        self::assertNull($builder->build($this->context()));

        $this->expectException(NotFoundHttpException::class);
        (new AiCatalogController($builder, $this->contextFactory(), new AgentJsonResponder()))(new Request());
    }

    public function testTheControllerServesJsonReadableCrossOrigin(): void
    {
        $response = ($this->controller())(Request::create('https://attacker.example/.well-known/ai-catalog.json'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        self::assertStringNotContainsString('attacker', (string) $response->getContent());
    }

    public function testADisabledCatalogIs404(): void
    {
        $this->expectException(NotFoundHttpException::class);

        (new AiCatalogController($this->builder(), $this->contextFactory(), new AgentJsonResponder(), false))(new Request());
    }

    /**
     * @param list<AgentEndpoint>|null $endpoints
     *
     * @return array{specVersion: string, host: array<string, string>, entries: list<array<string, mixed>>}
     */
    private function catalog(?array $endpoints = null): array
    {
        $catalog = $this->builder($endpoints)->build($this->context());
        self::assertNotNull($catalog);

        return $catalog;
    }

    /** @return array<string, array<string, mixed>> */
    private function byIdentifier(): array
    {
        return array_column($this->catalog()['entries'], null, 'identifier');
    }

    private function controller(): AiCatalogController
    {
        return new AiCatalogController($this->builder(), $this->contextFactory(), new AgentJsonResponder());
    }

    /** @param list<AgentEndpoint>|null $endpoints */
    private function builder(?array $endpoints = null): AiCatalogBuilder
    {
        return new AiCatalogBuilder(
            new AgentEndpointRegistry([$this->endpointProvider($endpoints ?? $this->endpoints())]),
            new AgentSkillRegistry([$this->skillProvider()]),
            new ApiCatalogRegistry([$this->linksetProvider()]),
        );
    }

    /** @return list<AgentEndpoint> */
    private function endpoints(): array
    {
        return [
            new AgentEndpoint('/.well-known/mcp/server-card.json', 'MCP server card', rel: 'describedby', protocol: 'mcp', description: 'Tools.'),
            new AgentEndpoint('/.well-known/agent-card.json', 'A2A Agent Card', protocol: 'a2a'),
            new AgentEndpoint('/.well-known/ucp', 'UCP profile', protocol: 'ucp'),
            new AgentEndpoint('/.well-known/agent-skills/index.json', 'Agent skills', protocol: 'agent-skills'),
            new AgentEndpoint('/.well-known/oauth-protected-resource', 'OAuth Protected Resource Metadata', protocol: 'oauth2'),
            new AgentEndpoint('/.well-known/http-message-signatures-directory', 'Web Bot Auth', protocol: 'web-bot-auth'),
            new AgentEndpoint('/auth.md', 'Agent registration', contentType: 'text/markdown', rel: 'service-doc'),
        ];
    }

    /** @param list<AgentEndpoint> $endpoints */
    private function endpointProvider(array $endpoints): AgentEndpointProviderInterface
    {
        return new class($endpoints) implements AgentEndpointProviderInterface {
            /** @param list<AgentEndpoint> $endpoints */
            public function __construct(private array $endpoints)
            {
            }

            public function getAgentEndpoints(AgentContext $context): iterable
            {
                return $this->endpoints;
            }
        };
    }

    private function skillProvider(): AgentSkillProviderInterface
    {
        return new class implements AgentSkillProviderInterface {
            public function getAgentSkills(AgentContext $context): iterable
            {
                yield new AgentSkill('catalogue-search', 'Catalogue search', 'Search the catalogue.', tags: ['commerce', 'search']);
            }
        };
    }

    private function linksetProvider(): ApiCatalogEntryProviderInterface
    {
        return new class implements ApiCatalogEntryProviderInterface {
            public function getApiCatalogEntries(AgentContext $context): iterable
            {
                yield new ApiCatalogEntry(
                    anchor: $context->baseUrl,
                    describedBy: [
                        new LinkTarget($context->url('/llms.txt'), 'text/plain'),
                        new LinkTarget($context->url('/llms-full.txt'), 'text/markdown'),
                    ],
                    title: 'Shop overview',
                );
                yield new ApiCatalogEntry(
                    anchor: $context->url('/ucp/v1'),
                    describedBy: [new LinkTarget($context->url('/.well-known/ucp'), 'application/json')],
                );
            }
        };
    }

    private function context(): AgentContext
    {
        $channel = new Channel();
        $channel->setCode('WEB_DE');
        $channel->setName('Tabakhaus');

        return new AgentContext($channel, 'https://shop.example.com', 'de_DE', ['de_DE']);
    }

    private function contextFactory(): AgentContextFactoryInterface
    {
        $factory = $this->createMock(AgentContextFactoryInterface::class);
        $factory->method('create')->willReturn($this->context());

        return $factory;
    }
}
