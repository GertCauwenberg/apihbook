<?php
/**
 * Unit tests for ApiKeyAuth (scope validation, header parsing — the
 * storage-backed paths run in the differential suite inside WordPress).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi\Tests;

use HBookAiApi\ApiKeyAuth;
use PHPUnit\Framework\TestCase;

final class ApiKeyAuthTest extends TestCase
{
    public function testKeyFromHeaderExtractsBearerToken(): void
    {
        $auth = new ApiKeyAuth();
        $this->assertSame('hai_abc', $auth->keyFromHeader('Bearer hai_abc'));
        $this->assertSame('hai_abc', $auth->keyFromHeader('bearer hai_abc'));
        $this->assertSame('hai_abc', $auth->keyFromHeader('  Bearer   hai_abc  '));
    }

    public function testKeyFromHeaderRejectsOtherSchemes(): void
    {
        $auth = new ApiKeyAuth();
        $this->assertSame('', $auth->keyFromHeader(null));
        $this->assertSame('', $auth->keyFromHeader(''));
        $this->assertSame('', $auth->keyFromHeader('Basic dXNlcjpwYXNz'));
        $this->assertSame('', $auth->keyFromHeader('hai_abc'));
    }

    public function testEmptyKeyNeverAuthorizes(): void
    {
        $auth = new ApiKeyAuth();
        $this->assertFalse($auth->authorize(''));
    }

    /**
     * createKey validates scopes against the known vocabulary (M2); the
     * storage-backed success path needs WordPress and is covered by the
     * differential suite.
     */
    public function testUnknownScopeRejected(): void
    {
        $auth = new ApiKeyAuth();
        $this->expectException(\InvalidArgumentException::class);
        $auth->createKey(['admin']);
    }
}
