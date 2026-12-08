<!--
SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
SPDX-License-Identifier: MIT
-->

# koh/sylius-api-catalog

The [RFC 9727](https://www.rfc-editor.org/rfc/rfc9727) API catalog at
`/.well-known/api-catalog`, plus the `Link` headers that advertise it.

Both live here because RFC 9727 §3 names the Link header as the discovery route
for the catalog: they are the same data in two serialisations, and splitting them
would mean two packages sharing one registry and normalising it twice.

## Install

```bash
composer require koh/sylius-api-catalog
```

```php
// config/bundles.php
Koh\SyliusApiCatalog\KohSyliusApiCatalogBundle::class => ['all' => true],
```

```yaml
# config/routes/koh_agent.yaml
koh_api_catalog:
    resource: '@KohSyliusApiCatalogBundle/config/routes.php'
```

## Configure

```yaml
# config/packages/koh_api_catalog.yaml
koh_api_catalog:
    link_headers: true
    ttl: 3600
```

## What it lists

Whatever the installed bundles register. Install `koh/sylius-mcp-oauth` and the
MCP endpoint appears with its metadata and `/auth.md`; install
`koh/sylius-llms-txt` and the shop gains a `describedby` link. This package
knows none of them.

Add your own by implementing `ApiCatalogEntryProviderInterface` from
`koh/sylius-agent-contracts` — container-wide autoconfiguration picks it up, so a
service in your `App\` namespace needs no wiring.

With nothing registered the route still returns **200** with an empty linkset
(`{"linkset": []}`): RFC 9727 §2 requires the well-known URI to resolve to a
catalog document. The response is `application/linkset+json` with the RFC 9727
`profile` parameter, and GET and HEAD both carry the `api-catalog` `Link`
header (§2, §3).

## Link headers

```text
Link: </.well-known/api-catalog>; rel="api-catalog"; type="application/linkset+json",
      </openapi.json>; rel="service-desc"; type="application/json",
      </auth.md>; rel="service-doc"; type="text/markdown"
```

Emitted on HTML pages so an agent that lands anywhere finds the machine-readable
surface without knowing to look for `/.well-known/api-catalog`.

Headers are **appended, never replaced** — Sylius sets `rel="preload"` and API
Platform the Hydra documentation link on the same response, and clobbering those
breaks the storefront. The assembled line is cached per channel and locale;
walking every provider on each page view would charge ordinary shoppers for a
discovery feature.

## AI Catalog (ARD)

The same registries also feed an [AI Catalog](https://ai-catalog.io/) (v0.9)
whose entries carry the [ARD](https://agenticresourcediscovery.org/) discovery
terms, served at:

| Path | Why |
|---|---|
| `/.well-known/ard.json` | ARD's well-known location |
| `/.well-known/ai-catalog.json` | its predecessor, which consumers may still consult and scanners do |

One entry per registered agent endpoint with a protocol (MCP server card,
A2A agent card, UCP, ACP, Poppy), one per agent skill, the RFC 9727 linkset,
and the documents registered as `describedby` of the origin (llms.txt).
OAuth and Web Bot Auth metadata are left out — they are how a client
authenticates to the listed artefacts, not artefacts — and so are endpoints
without a protocol, which the linkset describes.

Identifiers are `urn:air:<channel host>:<name>`; the host comes from the
channel, never the request. Known entries carry two or three ARD
`representativeQueries` naming the shop; replace them per key:

```yaml
koh_api_catalog:
    ai_catalog:
        enabled: true
        representative_queries:
            mcp: ['search the %shop% humidor', 'check stock of a cigar at %shop%']
            skill:catalogue-search: ['find a cigar by name at %shop%']
```

Served as `application/json` (the catalog spec admits a generic JSON type),
with CORS open like every discovery document. Nothing registered is 404.
Point crawlers at it with `Agentmap:` in robots.txt (koh/sylius-robots-txt,
option `agentmaps`).

## Decommission

Remove the `composer require`, the bundle entry, the route import and
`config/packages/koh_api_catalog.yaml`. Cached header lines expire on their own.

## Security

Report vulnerabilities privately — see [SECURITY.md](SECURITY.md). Advisories
are published as CSAF 2.0 at <https://ole-hartwig.eu/.well-known/csaf/>.

The family threat model, covering this package, is at
<https://github.com/ohartwig/sylius-agent-ready/blob/main/docs/threat-model.md>.

## Licence

MIT — see [LICENSE](LICENSE).
