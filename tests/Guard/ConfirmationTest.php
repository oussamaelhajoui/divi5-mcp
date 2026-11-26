<?php
namespace Divi5Mcp\Tests\Guard;

use Divi5Mcp\Guard\CallObserver;
use Divi5Mcp\Guard\Confirmation;
use Divi5Mcp\Guard\Guard;
use Divi5Mcp\Guard\MemoryConfirmationStore;
use Divi5Mcp\Guard\MemoryRateLimiter;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Mcp\Transport;
use Divi5Mcp\Tests\FakeAccess;
use PHPUnit\Framework\TestCase;

final class RecordingObserver implements CallObserver
{
    /** @var array finished events (and started ones completed in place) */
    public $events = [];
    /** @var array started events by id */
    public $started = [];

    public function started(array $event): ?int
    {
        $this->started[] = $event;
        return count($this->started);
    }

    public function finished(?int $id, array $event): void
    {
        $event['row'] = $id;
        $this->events[] = $event;
    }
}

final class ConfirmationTest extends TestCase
{
    /** @var MemoryConfirmationStore */
    private $store;
    /** @var int */
    private $now = 1000000;
    /** @var int */
    private $runs = 0;
    /** @var RecordingObserver */
    private $observer;
    /** @var MemoryRateLimiter */
    private $limiter;
    /** @var int */
    private $perHour = 100;

    protected function setUp(): void
    {
        $this->store = new MemoryConfirmationStore();
        $this->observer = new RecordingObserver();
        $this->runs = 0;
        $this->limiter = new MemoryRateLimiter();
    }

    private function transport(int $userId = 7, bool $withConfirmation = true, ?CallObserver $observer = null): Transport
    {
        $registry = new ToolRegistry();
        $registry->register(new Tool('wipe', 'Wipes a thing.', ['target' => ['type' => 'string']], ['target'], 'site', Tool::RISK_DANGEROUS, 'read', function (array $args) {
            $this->runs++;
            return ['wiped' => $args['target'], 'saw_code' => array_key_exists('confirmation_code', $args)];
        }, function (array $args) {
            if ($args['target'] === 'forbidden') {
                throw new ToolException('That target is protected.');
            }
            return ['summary' => 'Wipes ' . $args['target'] . '.', 'cannot_be_undone' => 'Everything.'];
        }));
        $registry->register(new Tool('nuke', 'No preview callable.', [], [], 'site', Tool::RISK_DANGEROUS, 'read', function () {
            $this->runs++;
            return 'nuked';
        }));
        $registry->register(new Tool('save', 'A write.', [], [], 'site', Tool::RISK_WRITE, 'read', function () {
            $this->runs++;
            return 'saved';
        }));
        $registry->register(new Tool('look', 'A read.', [], [], 'site', Tool::RISK_READ, 'read', function () {
            return 'looked';
        }));
        $registry->register((new Tool('peek', 'Read, audited when loud.', [], [], 'site', Tool::RISK_READ, 'read', function () {
            return 'peeked';
        }))->withAuditWhen(function (array $args) {
            return !empty($args['loud']);
        }));
        $confirmation = $withConfirmation ? new Confirmation($this->store, $userId, function () {
            return $this->now;
        }, null, 'user' . $userId) : null;
        return new Transport($registry, new Guard(new FakeAccess(['site'], ['read'])), ['name' => 't', 'version' => '1'], $confirmation, $observer ?: $this->observer, $this->limiter, $this->perHour);
    }

    private function call(string $tool, array $args, int $userId = 7): array
    {
        $response = $this->transport($userId)->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]);
        $result = $response['result'];
        return ['error' => $result['isError'], 'text' => $result['content'][0]['text'], 'data' => json_decode($result['content'][0]['text'], true)];
    }

    public function testFirstCallPreviewsAndDoesNotExecute(): array
    {
        $first = $this->call('wipe', ['target' => 'a']);

        $this->assertFalse($first['error']);
        $this->assertSame(0, $this->runs);
        $this->assertTrue($first['data']['requires_confirmation']);
        $this->assertStringStartsWith('PREVIEW (nothing has changed yet): Wipes a.', $first['data']['preview']['summary']);
        $this->assertSame('Everything.', $first['data']['preview']['cannot_be_undone']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first['data']['confirmation_code']);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->now + 600), $first['data']['expires_at']);
        $this->assertStringContainsString('wait for their go-ahead', $first['data']['next_step']);
        $this->assertArrayNotHasKey('confirmation', $first['data'], 'there is only one tier');
        $this->assertCount(1, $this->store->records);
        $record = reset($this->store->records);
        $this->assertSame(hash('sha256', $first['data']['confirmation_code']), key($this->store->records));
        $this->assertStringNotContainsString($first['data']['confirmation_code'], json_encode($record));
        $this->assertSame('preview', $this->observer->events[0]['outcome']);
        return $first;
    }

    public function testSecondCallExecutesOnceWithoutTheCodeInArguments(): void
    {
        $code = $this->call('wipe', ['target' => 'a'])['data']['confirmation_code'];
        $second = $this->call('wipe', ['target' => 'a', 'confirmation_code' => $code]);

        $this->assertFalse($second['error'], $second['text']);
        $this->assertSame(1, $this->runs);
        $this->assertSame(['wiped' => 'a', 'saw_code' => false], $second['data']);
        $this->assertSame([], $this->store->records);
        $this->assertSame('ok', $this->observer->events[1]['outcome']);
        $this->assertArrayNotHasKey('confirmation_code', $this->observer->events[1]['arguments']);
    }

    public function testReplayIsRefused(): void
    {
        $code = $this->call('wipe', ['target' => 'a'])['data']['confirmation_code'];
        $this->call('wipe', ['target' => 'a', 'confirmation_code' => $code]);
        $replay = $this->call('wipe', ['target' => 'a', 'confirmation_code' => $code]);

        $this->assertTrue($replay['error']);
        $this->assertStringContainsString('already used', $replay['text']);
        $this->assertStringContainsString('WITHOUT confirmation_code', $replay['text']);
        $this->assertSame(1, $this->runs);
        $this->assertSame('refused', $this->observer->events[2]['outcome']);
    }

    public function testChangedArgumentsAreRefusedAndConsumeTheCode(): void
    {
        $code = $this->call('wipe', ['target' => 'a'])['data']['confirmation_code'];
        $changed = $this->call('wipe', ['target' => 'b', 'confirmation_code' => $code]);
        $this->assertTrue($changed['error']);
        $this->assertStringContainsString('arguments differ', $changed['text']);

        $original = $this->call('wipe', ['target' => 'a', 'confirmation_code' => $code]);
        $this->assertTrue($original['error'], 'a code is single use, also after a failed attempt');
        $this->assertSame(0, $this->runs);
    }

    public function testOtherUserIsRefused(): void
    {
        $code = $this->call('wipe', ['target' => 'a'], 7)['data']['confirmation_code'];
        $other = $this->call('wipe', ['target' => 'a', 'confirmation_code' => $code], 8);

        $this->assertTrue($other['error']);
        $this->assertStringContainsString('another user', $other['text']);
        $this->assertSame(0, $this->runs);
    }

    public function testOtherToolIsRefused(): void
    {
        $code = $this->call('nuke', [])['data']['confirmation_code'];
        $other = $this->call('wipe', ['target' => 'a', 'confirmation_code' => $code]);
        $this->assertTrue($other['error']);
        $this->assertStringContainsString('another tool', $other['text']);
    }

    public function testExpiredCodeIsRefused(): void
    {
        $code = $this->call('wipe', ['target' => 'a'])['data']['confirmation_code'];
        $this->now += 601;
        $late = $this->call('wipe', ['target' => 'a', 'confirmation_code' => $code]);

        $this->assertTrue($late['error']);
        $this->assertStringContainsString('expired', $late['text']);
        $this->assertSame(0, $this->runs);
    }

    public function testMalformedAndUnknownCodesAreRefused(): void
    {
        $bad = $this->call('wipe', ['target' => 'a', 'confirmation_code' => 'yes']);
        $this->assertTrue($bad['error']);
        $this->assertStringContainsString('not valid', $bad['text']);
        $unknown = $this->call('wipe', ['target' => 'a', 'confirmation_code' => str_repeat('ab', 16)]);
        $this->assertTrue($unknown['error']);
        $this->assertStringContainsString('unknown', $unknown['text']);
        $array = $this->call('wipe', ['target' => 'a', 'confirmation_code' => ['x']]);
        $this->assertTrue($array['error']);
        $this->assertSame(0, $this->runs);
    }

    public function testPreviewRefusalIssuesNoCode(): void
    {
        $refused = $this->call('wipe', ['target' => 'forbidden']);

        $this->assertTrue($refused['error']);
        $this->assertSame('That target is protected.', $refused['text']);
        $this->assertSame([], $this->store->records);
        $this->assertSame('refused', $this->observer->events[0]['outcome']);
    }

    public function testGenericPreviewForToolWithoutPreviewCallable(): void
    {
        $first = $this->call('nuke', []);
        $this->assertStringStartsWith(Confirmation::PREFIX, $first['data']['preview']['summary']);
        $this->assertStringContainsString('"nuke"', $first['data']['preview']['summary']);
        $this->assertSame(0, $this->runs);
        $second = $this->call('nuke', ['confirmation_code' => $first['data']['confirmation_code']]);
        $this->assertSame('nuked', $second['text']);
    }

    public function testNonDangerousToolsAreUnaffected(): void
    {
        $this->assertSame('saved', $this->call('save', [])['text']);
        $this->assertSame('looked', $this->call('look', [])['text']);
        $this->assertSame(1, $this->runs);
        $this->assertSame([], $this->store->records);
        $this->assertCount(1, $this->observer->events, 'reads are not observed');
        $this->assertSame('save', $this->observer->events[0]['tool']);
        $this->assertSame('write', $this->observer->events[0]['risk']);
        $this->assertSame('started', $this->observer->started[0]['outcome'], 'a started row is written before the handler runs');
        $this->assertSame(1, $this->observer->events[0]['row'], 'and completed afterwards');
    }

    public function testAuditedReadIsLogged(): void
    {
        $this->call('peek', []);
        $this->assertSame([], $this->observer->events);
        $this->call('peek', ['loud' => true]);
        $this->assertSame('peek', $this->observer->events[0]['tool']);
        $this->assertSame('ok', $this->observer->events[0]['outcome']);
    }

    public function testConfirmationBindingRefusesAChangedFile(): void
    {
        $fingerprint = 'aaa';
        $registry = new ToolRegistry();
        $registry->register((new Tool('swap', 'Swaps.', ['id' => ['type' => 'string']], ['id'], 'site', Tool::RISK_DANGEROUS, 'read', function () {
            $this->runs++;
            return 'swapped';
        }))->withConfirmationBinding(function () use (&$fingerprint) {
            return $fingerprint;
        }));
        $transport = new Transport($registry, new Guard(new FakeAccess(['site'], ['read'])), ['name' => 't', 'version' => '1'], new Confirmation($this->store, 7, function () {
            return $this->now;
        }), $this->observer, $this->limiter, $this->perHour);
        $call = function (array $args) use ($transport) {
            $r = $transport->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'swap', 'arguments' => $args]])['result'];
            return ['error' => $r['isError'], 'text' => $r['content'][0]['text'], 'data' => json_decode($r['content'][0]['text'], true)];
        };
        $code = $call(['id' => 'x'])['data']['confirmation_code'];
        $fingerprint = 'bbb'; // the file changed between preview and confirmation
        $refused = $call(['id' => 'x', 'confirmation_code' => $code]);
        $this->assertTrue($refused['error']);
        $this->assertStringContainsString('arguments differ', $refused['text']);
        $code = $call(['id' => 'x'])['data']['confirmation_code'];
        $this->assertSame('swapped', $call(['id' => 'x', 'confirmation_code' => $code])['text']);
        $this->assertSame(1, $this->runs);
    }

    public function testLostRaceDoesNotExecute(): void
    {
        $code = $this->call('wipe', ['target' => 'a'])['data']['confirmation_code'];
        $this->store->loseRace = true;
        $r = $this->call('wipe', ['target' => 'a', 'confirmation_code' => $code]);
        $this->assertTrue($r['error']);
        $this->assertStringContainsString('another request', $r['text']);
        $this->assertSame(0, $this->runs);
    }

    public function testHourlyLimitForDangerousCalls(): void
    {
        $this->perHour = 3;
        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse($this->call('wipe', ['target' => 'a'])['error']);
        }
        $over = $this->call('wipe', ['target' => 'a']);
        $this->assertTrue($over['error']);
        $this->assertStringContainsString('more than 3 calls', $over['text']);
        $this->assertSame('rate_limited', end($this->observer->events)['outcome']);
        $this->assertSame('saved', $this->call('save', [])['text'], 'non-dangerous tools are not limited');
    }

    public function testDangerousToolIsRefusedWithoutConfirmationService(): void
    {
        $response = $this->transport(7, false)->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'nuke', 'arguments' => []]]);
        $this->assertTrue($response['result']['isError']);
        $this->assertStringContainsString('nothing was done', $response['result']['content'][0]['text']);
        $this->assertSame(0, $this->runs);
    }

    public function testFailingObserverNeverBreaksTheCall(): void
    {
        $throwing = new class implements CallObserver {
            public function started(array $event): ?int
            {
                throw new \RuntimeException('disk full');
            }

            public function finished(?int $id, array $event): void
            {
                throw new \RuntimeException('disk full');
            }
        };
        $response = $this->transport(7, true, $throwing)->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'save', 'arguments' => []]]);
        $this->assertFalse($response['result']['isError']);
        $this->assertSame('saved', $response['result']['content'][0]['text']);
    }

    public function testDangerousSchemaAndDescription(): void
    {
        $tool = new Tool('x', 'Does x.', [], [], 'site', Tool::RISK_DANGEROUS, 'read', function () {
        });
        $this->assertSame('string', $tool->inputSchema()['properties']['confirmation_code']['type']);
        $this->assertStringContainsString(Tool::CONFIRMATION_SENTENCE, $tool->description);
        $this->assertStringContainsString('wait for their go-ahead in the chat', $tool->description);
        $this->assertStringNotContainsString('site owner', $tool->description);
        $read = new Tool('y', 'Does y.', [], [], 'site', Tool::RISK_READ, 'read', function () {
        });
        $this->assertEquals(new \stdClass(), $read->inputSchema()['properties']);
        $this->assertSame('Does y.', $read->description);
    }

    public function testArgumentsHashIsCanonical(): void
    {
        $a = Confirmation::argumentsHash(['b' => 1, 'a' => ['y' => 2, 'x' => [3, 1]], 'confirmation_code' => 'zz']);
        $b = Confirmation::argumentsHash(['a' => ['x' => [3, 1], 'y' => 2], 'b' => 1]);
        $this->assertSame($a, $b);
        $this->assertNotSame($a, Confirmation::argumentsHash(['a' => ['x' => [1, 3], 'y' => 2], 'b' => 1]), 'list order matters');
        $this->assertNotSame($a, Confirmation::argumentsHash(['a' => ['x' => [3, 1], 'y' => 2], 'b' => '1']), 'types matter');
        $this->assertSame(Confirmation::argumentsHash(['o' => (object) ['b' => 1, 'a' => 2]]), Confirmation::argumentsHash(['o' => ['a' => 2, 'b' => 1]]));
    }

    public function testArgumentsHashIsAKeyedHmacNotAPlainHash(): void
    {
        $args = ['user_id' => 5, 'password' => 'Groene-Tafel-82-Lamp'];
        $json = (string) json_encode(['password' => 'Groene-Tafel-82-Lamp', 'user_id' => 5], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $keyed = Confirmation::argumentsHash($args, 'secret-salt');
        $this->assertSame(hash_hmac('sha256', $json, 'secret-salt'), $keyed);
        $this->assertNotSame(hash('sha256', $json), $keyed, 'not guessable offline without the key');
        $this->assertNotSame($keyed, Confirmation::argumentsHash($args, 'other-salt'));

        // A record stored under one key is not redeemable under another, and the store never holds the plain hash.
        $store = new MemoryConfirmationStore();
        $now = function () {
            return 1000;
        };
        $issued = (new Confirmation($store, 7, $now, null, 'u', 'secret-salt'))->issue('pw', $args);
        $record = reset($store->records);
        $this->assertSame($keyed, $record['args']);
        try {
            (new Confirmation($store, 7, $now, null, 'u', 'other-salt'))->redeem('pw', $args, $issued['confirmation_code']);
            $this->fail('expected a refusal');
        } catch (ToolException $e) {
            $this->assertStringContainsString('arguments differ', $e->getMessage());
        }
    }

    public function testCallerCannotSupplyReservedArguments(): void
    {
        $tool = (new Tool('swap', 'Swaps.', [], [], 'site', Tool::RISK_DANGEROUS, 'read', function () {
        }))->withConfirmationBinding(function () {
            return 'server-value';
        });
        $this->assertSame('server-value', $tool->confirmationArguments(['id' => 'x'])['__binding']);
        foreach (['__binding', '__other'] as $reserved) {
            try {
                $tool->confirmationArguments(['id' => 'x', $reserved => 'forged']);
                $this->fail('expected a refusal for ' . $reserved);
            } catch (ToolException $e) {
                $this->assertStringContainsString('reserved', $e->getMessage());
            }
        }
        $plain = new Tool('plain', 'Plain.', [], [], 'site', Tool::RISK_DANGEROUS, 'read', function () {
        });
        $this->expectException(ToolException::class);
        $plain->confirmationArguments(['__binding' => 'forged']);
    }
}
