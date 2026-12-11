<?php

namespace Tests\Unit;

use App\Support\Masker;
use PHPUnit\Framework\TestCase;

class MaskerTest extends TestCase
{
    public function testAuthorizationHeaderIsMasked(): void
    {
        $masked = Masker::headers([
            'Authorization' => 'secret-token',
            'Accept'        => 'application/json',
            'Set-Cookie'    => ['a=1', 'b=2'],
        ]);

        $this->assertSame('***', $masked['Authorization']);
        $this->assertSame('application/json', $masked['Accept']);
        $this->assertSame('***', $masked['Set-Cookie']);
    }

    public function testTokenIsRemovedFromText(): void
    {
        $this->assertSame(
            'GET https://x/?k=*** failed',
            Masker::text('GET https://x/?k=secret-token failed', 'secret-token'),
        );
        $this->assertSame('plain', Masker::text('plain', null));
        $this->assertSame('plain', Masker::text('plain', ''));
    }
}
