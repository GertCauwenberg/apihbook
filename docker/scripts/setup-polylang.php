<?php
/**
 * Rig setup: configure Polylang languages for the test WordPress
 * (staging-only — run from docker/scripts/install-wp.sh).
 *
 * Languages: English (en_US, default) + French (fr_FR) — deterministic
 * fixtures for the multilingual differential tests. Idempotent.
 *
 * (No declare(strict_types): wp eval-file eval()s this file.)
 */

if (!function_exists('pll_get_post')) {
    echo "polylang not active — skipping language setup\n";
    return;
}

$wanted = [
    ['locale' => 'en_US', 'term_group' => 0],
    ['locale' => 'fr_FR', 'term_group' => 1],
];

$existing = pll_languages_list(['fields' => 'locale']);
$group = count((array) $existing);
foreach ($wanted as $language) {
    if (in_array($language['locale'], (array) $existing, true)) {
        continue;
    }
    $result = PLL()->model->languages->add($language);
    // Polylang returns WP_Error both for failures and (empty) as success.
    if (is_wp_error($result) && $result->has_errors()) {
        echo "failed to add {$language['locale']}: " . $result->get_error_message() . "\n";
        return;
    }
}

// English is the canonical (default) language: HBook's get_all_accom_ids()
// keeps only default-language posts as canonical accommodation ids.
$default = PLL()->model->languages->update_default('en');
if (is_wp_error($default) && $default->has_errors()) {
    echo 'failed to set default language: ' . $default->get_error_message() . "\n";
    return;
}

echo 'languages: ' . implode(', ', pll_languages_list(['fields' => 'slug']))
    . ' (default: ' . pll_default_language('locale') . ")\n";
