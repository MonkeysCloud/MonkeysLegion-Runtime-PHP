<?php

declare(strict_types=1);

namespace MonkeysLegion\Runtime\Tests;

use Closure;
use InvalidArgumentException;
use LogicException;
use MonkeysLegion\Runtime\FrankenPhpWorker;
use MonkeysLegion\Runtime\RoadRunnerWorker;
use MonkeysLegion\Runtime\WorkerLimits;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Payload;
use Spiral\RoadRunner\WorkerInterface;

final class WorkerTest extends TestCase
{
    /** @return iterable<string, array{string, WorkerLimits, list<string>}> */
    public static function lifecycles(): iterable
    {
        foreach (['frankenphp', 'roadrunner'] as $runtime) {
            yield "$runtime shutdown" => [$runtime, new WorkerLimits(), ['alice', 'bob', 'carol']];
            yield "$runtime request limit" => [$runtime, new WorkerLimits(maxRequests: 2), ['alice', 'bob']];
            yield "$runtime memory limit" => [$runtime, new WorkerLimits(maxMemoryBytes: 1), ['alice']];
        }
    }

    /** @param list<string> $expected */
    #[DataProvider('lifecycles')]
    public function testSequentialDispatch(string $runtime, WorkerLimits $limits, array $expected): void
    {
        $handled = [];
        $emitted = [];
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturnCallback(static function (ServerRequestInterface $request) use (&$handled) {
            $handled[] = $request;
            return new Response(201, ['Set-Cookie' => ['one=1', 'two=2']], (string) $request->getBody());
        });
        $requests = [];
        foreach (['alice', 'bob', 'carol'] as $identity) {
            $requests[] = (new ServerRequest('POST', '/probe', ['X-Identity' => $identity], $identity))
                ->withCookieParams(['session' => $identity]);
        }
        $run = $this->fixture($runtime, $handler, $requests, $limits, $emitted, count($expected));
        $run();

        self::assertSame(array_slice($requests, 0, count($expected)), $handled);
        self::assertSame($expected, array_map(static fn ($r) => (string) $r->getBody(), $emitted));
        foreach ($emitted as $response) {
            self::assertSame(201, $response->getStatusCode());
            self::assertSame(['one=1', 'two=2'], $response->getHeader('Set-Cookie'));
        }
    }

    /** @return iterable<array{string}> */
    public static function adapters(): iterable
    {
        yield ['frankenphp'];
        yield ['roadrunner'];
    }

    #[DataProvider('adapters')]
    public function testHandlerFailureIsNotRetried(string $runtime): void
    {
        $emitted = [];
        $failure = new RuntimeException('internal detail');
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->willThrowException($failure);
        $run = $this->fixture($runtime, $handler, [new ServerRequest('GET', '/'), new ServerRequest('GET', '/')],
            new WorkerLimits(), $emitted, 1, failed: true);

        try {
            $run();
            self::fail('Expected worker failure');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }
        self::assertCount(1, $emitted);
        self::assertSame(500, $emitted[0]->getStatusCode());
        self::assertSame('', (string) $emitted[0]->getBody());
    }

    #[DataProvider('adapters')]
    public function testNoResponseOnNativeShutdown(string $runtime): void
    {
        $emitted = [];
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->never())->method('handle');
        $this->fixture($runtime, $handler, [], new WorkerLimits(maxMemoryBytes: 1), $emitted, 0)();
        self::assertSame([], $emitted);
    }

    #[DataProvider('adapters')]
    public function testTransportFailureDoesNotSendFallback(string $runtime): void
    {
        $emitted = [];
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects($this->once())->method('handle')->willReturn(new Response());
        $failure = new RuntimeException('transport failure');
        $run = $this->fixture($runtime, $handler, [new ServerRequest('GET', '/')], new WorkerLimits(),
            $emitted, 1, failed: true, emitFailure: $failure);

        try {
            $run();
            self::fail('Expected transport failure');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }
        self::assertCount(1, $emitted);
    }

    public function testFrankenPhpWithoutExtensionFailsClearly(): void
    {
        if (function_exists('frankenphp_handle_request')) {
            self::markTestSkipped('Run this guard test under the PHP CLI without FrankenPHP.');
        }
        $worker = new FrankenPhpWorker(
            $this->createMock(RequestHandlerInterface::class),
            static fn () => new ServerRequest('GET', '/'),
            new Psr17Factory(),
        );
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires FrankenPHP in worker mode');
        $worker->run();
    }

    public function testInvalidLimitsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WorkerLimits(maxRequests: -1);
    }

    /**
     * @param list<ServerRequestInterface> $requests
     * @param list<ResponseInterface> $emitted
     * @return Closure(): void
     */
    private function fixture(
        string $runtime,
        RequestHandlerInterface $handler,
        array $requests,
        WorkerLimits $limits,
        array &$emitted,
        int $served,
        bool $failed = false,
        ?RuntimeException $emitFailure = null,
    ): Closure {
        $factory = new Psr17Factory();
        $emit = static function (ResponseInterface $response) use (&$emitted, $emitFailure): void {
            $emitted[] = $response;
            if ($emitFailure !== null) {
                throw $emitFailure;
            }
        };
        $recycles = !$failed && $served < count($requests);
        if ($runtime === 'frankenphp') {
            $accepts = 0;
            $inCallback = false;
            $current = null;
            $accept = static function (Closure $serve) use (&$requests, &$accepts, &$current, &$inCallback): bool {
                ++$accepts;
                $current = array_shift($requests);
                if ($current === null) {
                    return false;
                }
                $inCallback = true;
                $serve();
                $inCallback = false;
                return true;
            };
            $create = static function () use (&$current, &$inCallback): ServerRequestInterface {
                self::assertTrue($inCallback);
                return $current;
            };
            $worker = new FrankenPhpWorker($handler, $create, $factory, $limits, $emit, $accept);
            return static function () use ($worker, &$accepts, $served, $recycles, $failed): void {
                try {
                    $worker->run();
                } finally {
                    self::assertSame($served + ($recycles || $failed ? 0 : 1), $accepts);
                }
            };
        }

        $native = $this->createMock(WorkerInterface::class);
        $retires = $recycles || ($failed && $emitFailure === null);
        $native->expects($retires ? $this->once() : $this->never())->method('stop')
            ->willReturnCallback(static function () use (&$emitted, $served): void {
                self::assertCount($served, $emitted);
            });
        $native->expects($this->exactly($retires ? 2 : 0))->method('waitPayload')
            ->willReturnOnConsecutiveCalls(new Payload('untouched'), null);
        $worker = $this->createMock(PSR7Worker::class);
        $waitFor = array_slice($requests, 0, $served);
        if (!$failed && !$recycles) {
            $waitFor[] = null;
        }
        $worker->expects($this->exactly(count($waitFor)))->method('waitRequest')->with(false)
            ->willReturnOnConsecutiveCalls(...$waitFor);
        $worker->method('getWorker')->willReturn($native);
        $worker->method('respond')->willReturnCallback($emit);
        return (new RoadRunnerWorker($handler, $worker, $factory, $limits))->run(...);
    }
}
