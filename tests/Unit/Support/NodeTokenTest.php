<?php

namespace Tests\Unit\Support;

use App\Support\NodeToken;
use PHPUnit\Framework\TestCase;

class NodeTokenTest extends TestCase
{
    public function test_header_wins_over_the_query_parameter(): void
    {
        $this->assertSame(
            'from-header',
            NodeToken::fromRequest('from-header', 'from-query')
        );
    }

    public function test_the_query_parameter_remains_supported(): void
    {
        $this->assertSame('from-query', NodeToken::fromRequest(null, 'from-query'));
        $this->assertSame('from-query', NodeToken::fromRequest('', 'from-query'));
        $this->assertSame('from-query', NodeToken::fromRequest('   ', 'from-query'));
    }

    public function test_a_missing_or_malformed_token_yields_null(): void
    {
        $this->assertNull(NodeToken::fromRequest(null, null));
        $this->assertNull(NodeToken::fromRequest('', ''));
        $this->assertNull(NodeToken::fromRequest(['a'], ['b']), 'arrays are not a token');
        $this->assertNull(NodeToken::fromRequest(123, 456));
    }

    public function test_whitespace_is_trimmed(): void
    {
        $this->assertSame('secret', NodeToken::fromRequest('  secret  ', null));
    }

    public function test_matching_uses_the_configured_value(): void
    {
        $this->assertTrue(NodeToken::matches('secret', 'secret'));
        $this->assertFalse(NodeToken::matches('Secret', 'secret'), 'comparison is case sensitive');
        $this->assertFalse(NodeToken::matches('secre', 'secret'));
        $this->assertFalse(NodeToken::matches('secret', 'secret '), 'no implicit trimming');
    }

    public function test_an_unset_or_missing_token_never_matches(): void
    {
        $this->assertFalse(NodeToken::matches(null, 'secret'));
        $this->assertFalse(NodeToken::matches('', ''));
        $this->assertFalse(NodeToken::matches('secret', null));
        $this->assertFalse(NodeToken::matches('secret', ''), 'an uninstalled panel has no token');
        $this->assertFalse(NodeToken::matches('secret', ['secret']));
    }
}
