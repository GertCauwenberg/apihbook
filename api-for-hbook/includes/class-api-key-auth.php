<?php
/**
 * Read-scope API key authentication (brief v2 §6).
 *
 * One hashed read key stored in wp_options, checked in REST permission
 * callbacks. Quote/book scopes are Phase 2 concerns; the scope vocabulary
 * is fixed now so keys do not need reissuing later.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class ApiKeyAuth
{
    public const SCOPE_READ = 'read';
    public const SCOPE_QUOTE = 'quote';
    public const SCOPE_BOOK = 'book';

    private const OPTION_NAME = 'hbook_ai_api_keys';

    /**
     * Create a key for the given scopes; returns the plaintext key once.
     *
     * @param list<string> $scopes
     * @throws \InvalidArgumentException on unknown scope
     */
    public function createKey(array $scopes = [self::SCOPE_READ]): string
    {
        $validScopes = [self::SCOPE_READ, self::SCOPE_QUOTE, self::SCOPE_BOOK];
        foreach ($scopes as $scope) {
            if (!in_array($scope, $validScopes, true)) {
                throw new \InvalidArgumentException("unknown scope: {$scope}");
            }
        }
        $plaintext = 'hai_' . bin2hex(random_bytes(24));
        $keys = $this->loadKeys();
        $keys[] = [
            'hash' => $this->hash($plaintext),
            'scopes' => array_values(array_unique($scopes)),
            'created' => gmdate('c'),
        ];
        \update_option(self::OPTION_NAME, $keys, false);
        return $plaintext;
    }

    /**
     * Validate an incoming key against the store (constant-time compare).
     *
     * @param string $key plaintext key from the Authorization header
     * @param string $scope required scope
     */
    public function authorize(string $key, string $scope = self::SCOPE_READ): bool
    {
        if ($key === '') {
            return false;
        }
        $candidate = $this->hash($key);
        foreach ($this->loadKeys() as $entry) {
            $stored = (string) ($entry['hash'] ?? '');
            if ($stored !== '' && hash_equals($stored, $candidate)) {
                return in_array($scope, (array) ($entry['scopes'] ?? []), true);
            }
        }
        return false;
    }

    /**
     * Extract the key from an Authorization header value.
     */
    public function keyFromHeader(?string $header): string
    {
        if ($header === null) {
            return '';
        }
        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches)) {
            return trim($matches[1]);
        }
        return '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadKeys(): array
    {
        $keys = \get_option(self::OPTION_NAME, []);
        return is_array($keys) ? array_values($keys) : [];
    }

    private function hash(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }
}
