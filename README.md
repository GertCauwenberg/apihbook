# API for HBOOK

Plugin for Wordpress
AI-facing REST API for the HBook booking plugin — availability, pricing, quotes and quote-committed reservation creation.

## Plugin

`plugin/api-for-hbook/` — the API for HBook WordPress plugin exposing the
`hbook-ai/v1` REST API. 
API keys: `wp hbook-ai-key create --scope=quote --scope=book --client=agent-1`
(revoke with `wp hbook-ai-key revoke <key>`; reservation tokens via
`wp hbook-ai-token revoke <resa_id>`). Tested against HBook 2.2.1 only.

## Tests
### pure unit tests (host, no WordPress)
phpunit -c tests/phpunit.xml

### full suite inside the WordPress containers
mkdir -p docker/.hbook-src && unzip -qo hbook.zip -d docker/.hbook-src
docker compose -f docker/docker-compose.yml up -d db wordpress
docker compose -f docker/docker-compose.yml run --rm --entrypoint /bin/bash cli /scripts/install-wp.sh
docker compose -f docker/docker-compose.yml run --rm phpunit all

## License

GNU General Public License v2 or later — see `LICENSE`.
