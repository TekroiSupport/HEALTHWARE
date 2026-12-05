<?php

namespace Tests\Unit;

use App\Support\Like;
use PHPUnit\Framework\TestCase;

class LikeTest extends TestCase
{
    public function test_typed_wildcards_match_themselves(): void
    {
        $this->assertSame('100[%] [_]x [[]a]', Like::escapeFor('sqlsrv', '100% _x [a]'));
        $this->assertSame('100\\% \\_x \\\\', Like::escapeFor('mysql', '100% _x \\'));
        $this->assertSame('Sunrise', Like::escapeFor('sqlsrv', 'Sunrise'));
    }
}
