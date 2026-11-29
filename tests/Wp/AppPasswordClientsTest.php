<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\AppPasswordClients;
use PHPUnit\Framework\TestCase;

final class AppPasswordClientsTest extends TestCase
{
    public function testFirstCallIsRecorded(): void
    {
        $this->assertSame(['abc' => ['user_id' => 7, 'last_used' => 1000]], AppPasswordClients::record([], 'abc', 7, 1000));
    }

    public function testACallShortlyAfterTheLastOneWritesNothing(): void
    {
        $stored = ['abc' => ['user_id' => 7, 'last_used' => 1000]];
        $this->assertNull(AppPasswordClients::record($stored, 'abc', 7, 1000 + AppPasswordClients::WRITE_EVERY - 1));
        $later = AppPasswordClients::record($stored, 'abc', 7, 1000 + AppPasswordClients::WRITE_EVERY);
        $this->assertSame(1000 + AppPasswordClients::WRITE_EVERY, $later['abc']['last_used']);
    }

    public function testOldAndMalformedEntriesAreDropped(): void
    {
        $now = 10000000;
        $stored = [
            'old' => ['user_id' => 1, 'last_used' => $now - AppPasswordClients::ACTIVE_FOR - 1],
            'fresh' => ['user_id' => 2, 'last_used' => $now - 60],
            'broken' => 'x',
            '' => ['user_id' => 3, 'last_used' => $now],
            'nouser' => ['last_used' => $now],
        ];
        $this->assertSame(['fresh' => ['user_id' => 2, 'last_used' => $now - 60]], AppPasswordClients::clean($stored, $now));
    }

    public function testTheListIsCappedAndNewestFirst(): void
    {
        $stored = [];
        for ($i = 0; $i < AppPasswordClients::MAX + 5; $i++) {
            $stored['id' . $i] = ['user_id' => 1, 'last_used' => 5000 + $i];
        }
        $next = AppPasswordClients::record($stored, 'new', 2, 9000);
        $this->assertCount(AppPasswordClients::MAX, $next);
        $this->assertSame('new', array_key_first($next));
        $this->assertArrayNotHasKey('id0', $next);
    }
}
