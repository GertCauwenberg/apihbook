#!/usr/bin/env bash
# Install WordPress and activate both plugins.
#
# This configures a DISPOSABLE TEST RIG (development environment type, test
# mu-plugin, admin/admin credentials) — it refuses to run outside docker or
# an explicitly flagged rig.
#
# Prerequisite (host): extract the supplied archive once —
#   mkdir -p docker/.hbook-src && unzip -qo hbook.zip -d docker/.hbook-src
# (the extracted tree is gitignored and mounted read-only into containers).
#
# Run once per environment:
#   docker compose -f docker/docker-compose.yml run --rm cli /scripts/install-wp.sh
set -euo pipefail

# Refuse to run against anything but the disposable rig.
if [ ! -f /.dockerenv ] && [ "${HBOOK_AI_TEST_RIG:-}" != "1" ]; then
    echo "ERROR: install-wp.sh configures a disposable TEST rig" >&2
    echo "       (dev environment type, test mu-plugin, admin/admin)." >&2
    echo "       Refusing to run outside docker. To override:" >&2
    echo "       HBOOK_AI_TEST_RIG=1 $0" >&2
    exit 1
fi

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

# 4. Multilingual rig (Polylang): the integration supports language-aware
#    text and booking language (brief v2 fixture matrix "Multilingual" row).
wp plugin install polylang --activate >/dev/null 2>&1 || true
wp eval-file /scripts/setup-polylang.php

# 5. Seed baseline options the composition reads.
wp option update hb_currency USD >/dev/null 2>&1 || true
wp option update hb_price_precision decimals >/dev/null 2>&1 || true
wp option update hb_display_price yes >/dev/null 2>&1 || true
 
# 6. Test/staging environment: the HTTPS guard only applies to
#    production environment types.
wp config set WP_ENVIRONMENT_TYPE development >/dev/null 2>&1 || true

# 7. Test-rig glue (mu-plugin): container-local loopback URL and rate-limit
#    headroom for e2e traffic. Staging/test only — never deploy this file.
mkdir -p wp-content/mu-plugins
cat > wp-content/mu-plugins/hbook-ai-test-env.php <<'MUPLUGIN'
<?php
/**
 * Test-rig environment glue for the hbook-ai integration (staging only).
 *
 * - Loopback: admin_url() carries the host-side port mapping (8080), which is
 *   unreachable from inside this container where Apache listens on :80.
 * - Rate limits: e2e clients exercise more requests per minute than the
 *   production defaults allow; the limiter itself is tested with explicit
 *   low limits in RequestGuardDifferentialTest.
 */
if (!in_array(wp_get_environment_type(), ['development', 'local'], true)) {
    return; // never weaken a real environment
}
add_filter('hbook_ai_admin_ajax_url', static function (): string {
    return 'http://localhost/wp-admin/admin-ajax.php';
});
add_filter('hbook_ai_rate_limits', static function (array $limits): array {
    return array_merge($limits, [
        'read' => 100000,
        'quote' => 10000,
        'book' => 10000,
        'ip' => 1000000,
    ]);
});
MUPLUGIN

echo "Environment ready."
