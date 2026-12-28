# API for HBOOK

Plugin for Wordpress
AI-facing REST API for the HBook booking plugin — availability, pricing, quotes and quote-committed reservation creation.

## Plugin

`plugin/api-for-hbook/` — the API for HBook WordPress plugin exposing the
`hbook-ai/v1` REST API. 
API keys: `wp hbook-ai-key create --scope=quote --scope=book --client=agent-1`
(revoke with `wp hbook-ai-key revoke <key>`; reservation tokens via
`wp hbook-ai-token revoke <resa_id>`). Tested against HBook 2.2.1 and 2.2.2.
The catalog (`GET /accommodations`, `/accommodations/{id}`, `/languages`,
`/customer-fields`) is public — no key; everything else requires a Bearer
credential. In addition to API keys, the API accepts OAuth access tokens
(RS256 JWTs) from a configured authorization server (Settings > API for
HBook, issuer + audience — enter the issuer exactly as the server
publishes it, including Auth0's trailing slash) — that path lets guests
book through their own AI agents without an API key. Every 401 carries a
`WWW-Authenticate: Bearer resource_metadata=...` challenge pointing at the
RFC 9728 protected-resource metadata
(`GET /hbook-ai/v1/oauth-protected-resource.json`; `/.well-known/oauth-protected-resource`
with pretty permalinks), which advertises the authorization server.
Deactivating the plugin keeps all data; **deleting** it removes everything 
it created — its six `wp_hbook_ai_*` tables (incl. the audit/capture provenance), 
its options (API keys) and the cleanup cron — via `uninstall.php`. 
Back up first if the audit trail matters. HBook's own data is never touched.

## MCP & agentic discovery

`POST /wp-json/hbook-ai/v1/mcp` — Model Context Protocol endpoint for
agents (protocol revision 2026-07-28, streamable HTTP, stateless, one tool
per REST endpoint). Tool calls dispatch onto the REST routes: the same API
keys, scopes, rate limits and stable error envelopes apply.
`/.well-known/ard.json` advertises the MCP server and the REST API to
Agentic Resource Discovery (ARD) services; REST fallbacks are
`GET /hbook-ai/v1/ard.json` and `GET /hbook-ai/v1/openapi.json` (the
manifest needs pretty permalinks for the well-known path).


## Tests
### pure unit tests (host, no WordPress)
phpunit -c tests/phpunit.xml

### full suite inside the WordPress containers
mkdir -p docker/.hbook-src && unzip -qo hbook.zip -d docker/.hbook-src\
docker compose -f docker/docker-compose.yml up -d db wordpress\
docker compose -f docker/docker-compose.yml run --rm --entrypoint /bin/bash cli /scripts/install-wp.sh\
docker compose -f docker/docker-compose.yml run --rm phpunit all

## License

GNU General Public License v2 or later — see `LICENSE`.
