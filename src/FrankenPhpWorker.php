<?php

declare(strict_types=1);

namespace MonkeysLegion\Runtime;

use Closure;
use LogicException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

final readonly class FrankenPhpWorker
{
    /**
     * @param Closure(): ServerRequestInterface $createRequest Called inside the native request callback.
     * @param (Closure(ResponseInterface, ?ServerRequestInterface): void)|null $emitResponse
     * @param (Closure(Closure(): void): bool)|null $acceptRequest Defaults to FrankenPHP; override for fixtures.
     */
    public function __construct(
        private RequestHandlerInterface $handler,
        private Closure $createRequest,
        private ResponseFactoryInterface $responses,
        private WorkerLimits $limits = new WorkerLimits(),
        private ?Closure $emitResponse = null,
        private ?Closure $acceptRequest = null,
    ) {
    }

    public function run(): void
    {
        $accept = $this->acceptRequest;
        if ($accept === null) {
            if (!function_exists('frankenphp_handle_request')) {
                throw new LogicException('FrankenPhpWorker requires FrankenPHP in worker mode.');
            }
            $accept = \frankenphp_handle_request(...);
        }
        $emit = $this->emitResponse ?? new SapiResponseEmitter();
        $failure = null;
        $serve = function () use ($emit, &$failure): void {
            $request = null;
            try {
                try {
                    $request = ($this->createRequest)();
                    $response = $this->handler->handle($request);
                } catch (Throwable $error) {
                    $failure = $error;
                    $response = $this->responses->createResponse(500);
                }
                $emit($response, $request);
            } catch (Throwable $error) {
                // Never send another response after emission has started.
                $failure = $error;
            }
        };

        $completed = 0;
        while (true) {
            $keepRunning = $accept($serve);
            if ($failure !== null) {
                // Leave the native callback normally so FrankenPHP can finish the response first.
                throw $failure;
            }
            if (!$keepRunning || $this->limits->shouldRecycle(++$completed)) {
                return;
            }
        }
    }
}
