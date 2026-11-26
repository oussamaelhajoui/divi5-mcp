<?php
namespace Divi5Mcp\Tests\Mcp;

use Divi5Mcp\Guard\Guard;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Mcp\Transport;
use Divi5Mcp\Tests\FakeAccess;
use PHPUnit\Framework\TestCase;

final class TransportTest extends TestCase
{
    private function transport(): Transport
    {
        $registry = new ToolRegistry();
        $registry->register(new Tool('echo', 'Echo text', ['text' => ['type' => 'string']], ['text'], 'site', Tool::RISK_READ, 'read', function (array $args) {
            return $args['text'];
        }));
        $registry->register(new Tool('data', 'Return data', [], [], 'site', Tool::RISK_READ, 'read', function (array $args) {
            return ['a' => 1, 'url' => 'https://x.test/é'];
        }));
        $registry->register(new Tool('fails', 'Throws', [], [], 'site', Tool::RISK_READ, 'read', function (array $args) {
            throw new ToolException('No post with ID 7.');
        }));
        $registry->register(new Tool('crashes', 'Crashes', [], [], 'site', Tool::RISK_READ, 'read', function (array $args) {
            throw new \LogicException('boom');
        }));
        $registry->register(new Tool('hidden', 'Admin only', [], [], 'inspect', Tool::RISK_READ, 'manage_options', function (array $args) {
            return 'secret';
        }));

        $guard = new Guard(new FakeAccess(['site'], ['read']));

        return new Transport($registry, $guard, ['name' => 'divi5-mcp', 'version' => '0.1.0']);
    }

    private function call(string $method, array $params = [], $id = 1): ?array
    {
        return $this->transport()->handle(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
    }

    public function testInitializeEchoesSupportedProtocolVersion(): void
    {
        $response = $this->call('initialize', ['protocolVersion' => '2025-06-18']);

        $this->assertSame('2.0', $response['jsonrpc']);
        $this->assertSame(1, $response['id']);
        $this->assertSame('2025-06-18', $response['result']['protocolVersion']);
        $this->assertSame('divi5-mcp', $response['result']['serverInfo']['name']);
        $this->assertStringContainsString('"capabilities":{"tools":{}}', json_encode($response));
    }

    public function testInitializeFallsBackToLatestVersionForUnknownRequest(): void
    {
        $response = $this->call('initialize', ['protocolVersion' => '1999-01-01']);

        $this->assertSame('2025-11-25', $response['result']['protocolVersion']);
    }

    public function testNotificationReturnsNull(): void
    {
        $response = $this->transport()->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $this->assertNull($response);
    }

    public function testPingReturnsEmptyObject(): void
    {
        $this->assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', json_encode($this->call('ping')));
    }

    public function testToolsListHidesToolsTheGuardDenies(): void
    {
        $tools = $this->call('tools/list')['result']['tools'];
        $names = array_column($tools, 'name');

        $this->assertSame(['echo', 'data', 'fails', 'crashes'], $names);
        $this->assertSame('Echo text', $tools[0]['description']);
        $this->assertSame(['text'], $tools[0]['inputSchema']['required']);
    }

    public function testToolsCallReturnsStringOutputAsText(): void
    {
        $result = $this->call('tools/call', ['name' => 'echo', 'arguments' => ['text' => 'hallo']])['result'];

        $this->assertFalse($result['isError']);
        $this->assertSame([['type' => 'text', 'text' => 'hallo']], $result['content']);
    }

    public function testToolsCallEncodesArrayOutputAsReadableJson(): void
    {
        $text = $this->call('tools/call', ['name' => 'data'])['result']['content'][0]['text'];

        $this->assertSame(['a' => 1, 'url' => 'https://x.test/é'], json_decode($text, true));
        $this->assertStringContainsString('https://x.test/é', $text);
    }

    public function testToolExceptionBecomesErrorResult(): void
    {
        $result = $this->call('tools/call', ['name' => 'fails'])['result'];

        $this->assertTrue($result['isError']);
        $this->assertSame('No post with ID 7.', $result['content'][0]['text']);
    }

    public function testUnexpectedThrowableBecomesErrorResultNamingTheTool(): void
    {
        $result = $this->call('tools/call', ['name' => 'crashes'])['result'];

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('crashes', $result['content'][0]['text']);
        $this->assertStringContainsString('boom', $result['content'][0]['text']);
    }

    public function testCallingGuardedToolReturnsErrorResult(): void
    {
        $result = $this->call('tools/call', ['name' => 'hidden'])['result'];

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('"inspect"', $result['content'][0]['text']);
    }

    public function testUnknownToolIsInvalidParams(): void
    {
        $response = $this->call('tools/call', ['name' => 'nope']);

        $this->assertSame(-32602, $response['error']['code']);
        $this->assertStringContainsString('nope', $response['error']['message']);
    }

    public function testUnknownMethodIsMethodNotFound(): void
    {
        $response = $this->call('resources/list');

        $this->assertSame(-32601, $response['error']['code']);
        $this->assertSame(1, $response['id']);
    }

    private function transportWithTool(callable $handler): Transport
    {
        $registry = new ToolRegistry();
        $registry->register(new Tool('probe', 'Probe', [], [], 'site', Tool::RISK_READ, 'read', $handler));

        return new Transport($registry, new Guard(new FakeAccess(['site'], ['read'])), ['name' => 'divi5-mcp', 'version' => '0.1.0']);
    }

    public function testArrayWithInvalidUtf8IsSubstitutedNotEmptied(): void
    {
        $transport = $this->transportWithTool(function (array $args) {
            return ['title' => "caf\xC3"];
        });
        $response = $transport->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'probe']]);
        $result = $response['result'];

        $this->assertFalse($result['isError']);
        $this->assertNotSame('', $result['content'][0]['text']);
        $this->assertSame(['title' => "caf\u{FFFD}"], json_decode($result['content'][0]['text'], true));
        $this->assertNotFalse(json_encode($response));
    }

    public function testStringWithInvalidUtf8IsSubstitutedNotPassedThrough(): void
    {
        $transport = $this->transportWithTool(function (array $args) {
            return "caf\xC3";
        });
        $response = $transport->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'probe']]);
        $result = $response['result'];

        $this->assertFalse($result['isError']);
        $this->assertStringStartsWith('caf', $result['content'][0]['text']);
        $this->assertNotFalse(json_encode($response));
    }

    public function testOutputThatCannotBeEncodedIsAnErrorNamingTheTool(): void
    {
        $transport = $this->transportWithTool(function (array $args) {
            return ['value' => NAN];
        });
        $response = $transport->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'probe']]);
        $result = $response['result'];

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('probe', $result['content'][0]['text']);
        $this->assertNotFalse(json_encode($response));
    }

    public function testHandlerGetsObjectFormArgumentsAsSecondParameter(): void
    {
        $transport = $this->transportWithTool(function (array $args, $raw = null) {
            return ['assoc' => json_encode($args['attrs']), 'raw' => json_encode($raw->attrs), 'isObject' => $raw instanceof \stdClass];
        });
        $body = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"probe","arguments":{"attrs":{"style":[],"o":{}}}}}';
        $response = $transport->handle(json_decode($body, true), json_decode($body));

        $data = json_decode($response['result']['content'][0]['text'], true);
        $this->assertSame('{"style":[],"o":[]}', $data['assoc']); // assoc decoding cannot tell [] from {}
        $this->assertSame('{"style":[],"o":{}}', $data['raw']);
        $this->assertTrue($data['isObject']);
    }

    public function testOneParameterHandlerStillWorksAndRawIsNullWithoutRawMessage(): void
    {
        $one = $this->transportWithTool(function (array $args) {
            return 'one:' . count($args);
        });
        $body = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"probe","arguments":{"a":1}}}';
        $this->assertSame('one:1', $one->handle(json_decode($body, true), json_decode($body))['result']['content'][0]['text']);

        $two = $this->transportWithTool(function (array $args, $raw = 'unset') {
            return var_export($raw, true);
        });
        $this->assertSame('NULL', $two->handle(json_decode($body, true))['result']['content'][0]['text']);
    }

    /** @dataProvider invalidMessages */
    public function testInvalidMessagesAreRejected($message): void
    {
        $response = $this->transport()->handle($message);

        $this->assertSame(-32600, $response['error']['code']);
        $this->assertNull($response['id']);
    }

    public function invalidMessages(): array
    {
        return [
            'not an array' => ['hello'],
            'batch' => [[['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']]],
            'wrong version' => [['jsonrpc' => '1.0', 'id' => 1, 'method' => 'ping']],
            'no method' => [['jsonrpc' => '2.0', 'id' => 1]],
        ];
    }

    public function testParseError(): void
    {
        $response = Transport::parseError();

        $this->assertSame(-32700, $response['error']['code']);
        $this->assertNull($response['id']);
        $this->assertStringContainsString('the call was probably cut off; send a smaller layout, one section per call', $response['error']['message']);
    }
}
