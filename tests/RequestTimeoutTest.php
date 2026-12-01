<?php

declare(strict_types=1);

namespace Keboola\ManageApi\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Keboola\ManageApi\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class RequestTimeoutTest extends TestCase
{
    public function testTimeoutsAreForwardedToGuzzle(): void
    {
        $options = $this->sendThroughMockHandler(['timeout' => 120, 'connect_timeout' => 2.5]);

        self::assertSame(120, $options['timeout']);
        self::assertSame(2.5, $options['connect_timeout']);
    }

    public function testTimeoutsAreNotSetWhenAbsent(): void
    {
        $options = $this->sendThroughMockHandler([]);

        self::assertArrayNotHasKey('timeout', $options);
        self::assertArrayNotHasKey('connect_timeout', $options);
    }

    public function testSlowResponseFailsWithTimeout(): void
    {
        // The kernel completes the TCP handshake on listen(), but nothing ever answers.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertNotFalse($server, $errorMessage ?? '');
        $address = stream_socket_get_name($server, false);
        self::assertNotFalse($address);

        $client = new Client([
            'url' => 'http://' . $address,
            'token' => 'manage-token',
            'backoffMaxTries' => 0,
            'timeout' => 0.5,
            'connect_timeout' => 0.5,
        ]);

        $startedAt = microtime(true);
        try {
            $client->verifyToken();
            self::fail('The request must time out.');
        } catch (ConnectException $e) {
            self::assertMatchesRegularExpression('/timed out|timeout/i', $e->getMessage());
        } finally {
            fclose($server);
        }
        self::assertLessThan(5.0, microtime(true) - $startedAt);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidTimeoutProvider(): iterable
    {
        yield 'negative timeout' => ['timeout', -1];
        yield 'string timeout' => ['timeout', '10'];
        yield 'negative connect_timeout' => ['connect_timeout', -0.1];
        yield 'bool connect_timeout' => ['connect_timeout', true];
    }

    #[DataProvider('invalidTimeoutProvider')]
    public function testInvalidTimeoutIsRejected(string $key, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($key . ' must be a non-negative number of seconds');

        new Client([
            'url' => 'https://connection.example',
            'token' => 'manage-token',
            $key => $value,
        ]);
    }

    /**
     * @param array<string, mixed> $timeoutConfig
     * @return array<string, mixed>
     */
    private function sendThroughMockHandler(array $timeoutConfig): array
    {
        /** @var array<int, array{request: RequestInterface, response: ResponseInterface|null, error: mixed, options: array<string, mixed>}> $container */
        $container = [];
        $client = new Client([
            'url' => 'https://connection.example',
            'token' => 'manage-token',
            'handler' => new MockHandler([
                new Response(200, ['Content-Type' => 'application/json'], '{"id":1}'),
            ]),
            'middlewares' => [Middleware::history($container)],
        ] + $timeoutConfig);

        $client->verifyToken();

        return $container[0]['options'];
    }
}
