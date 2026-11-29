# API for HBOOK

Plugin for Wordpress
AI-facing REST API for the HBook booking plugin — availability, pricing, quotes and quote-committed reservation creation.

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
