#!/usr/bin/env bash
# Install WordPress and activate both plugins.
#
# Prerequisite (host): extract the supplied archive once —
#   mkdir -p docker/.hbook-src && unzip -qo hbook.zip -d docker/.hbook-src
# (the extracted tree is gitignored and mounted read-only into containers).
#
# Run once per environment:
#   docker compose -f docker/docker-compose.yml run --rm cli /scripts/install-wp.sh
set -euo pipefail

WP_ROOT="${HBOOK_AI_WP_ROOT:-/var/www/html}"
HBOOK_SRC="${WP_ROOT}/wp-content/plugins/hbook"

cd "$WP_ROOT"

# 1. Verify the read-only HBook source mount.
if [ ! -f "$HBOOK_SRC/hbook.php" ]; then
    echo "ERROR: HBook source not mounted at $HBOOK_SRC." >&2
    echo "Extract it on the host first:" >&2
    echo "  mkdir -p docker/.hbook-src && unzip -qo hbook.zip -d docker/.hbook-src" >&2
    exit 1
fi

# 2. WordPress core install (no-op when already installed).
if ! wp core is-installed 2>/dev/null; then
    wp core install \
        --url="http://localhost:8080" \
        --title="HBook AI Test" \
        --admin_user="admin" \
        --admin_password="admin" \
        --admin_email="admin@example.invalid" \
        --skip-email
    echo "WordPress installed."
fi

# 3. Activate plugins (HBook first: our plugin expects its classes).
wp plugin activate hbook
wp plugin activate api-for-hbook

# 4. Seed baseline options the composition reads.
wp option update hb_currency USD >/dev/null 2>&1 || true
wp option update hb_price_precision decimals >/dev/null 2>&1 || true
wp option update hb_display_price yes >/dev/null 2>&1 || true

# 5. Test/staging environment: the HTTPS guard only applies to
#    production environment types.
wp config set WP_ENVIRONMENT_TYPE development >/dev/null 2>&1 || true

echo "Environment ready."
