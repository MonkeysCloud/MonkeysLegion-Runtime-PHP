<?php

declare(strict_types=1);

namespace MonkeysLegion\Runtime;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Spiral\RoadRunner\Http\PSR7Worker;
use Throwable;

final readonly class RoadRunnerWorker
{
    public function __construct(
        private RequestHandlerInterface $handler,
        private PSR7Worker $worker,
        private ResponseFactoryInterface $responses,
        private WorkerLimits $limits = new WorkerLimits(),
    ) {
    }

    public function run(): void
    {
        $completed = 0;
        // Keep request data in PSR-7 rather than overwriting $_SERVER.
        while (($request = $this->worker->waitRequest(false)) !== null) {
            try {
                $response = $this->handler->handle($request);
            } catch (Throwable $error) {
                $this->worker->respond($this->responses->createResponse(500));
                // Retire through the relay protocol before surfacing the failure;
                // an immediate exit can lose a request assigned just after the 500.
                $this->retire();
                throw $error;
            }
            $this->worker->respond($response);
            unset($request, $response);
            if ($this->limits->shouldRecycle(++$completed)) {
                $this->retire();
                return;
            }
        }
    }

    private function retire(): void
    {
        $relay = $this->worker->getWorker();
        // stop() is a reply to an outstanding job, not a second frame after respond().
        // Wait for the next job without decoding it. RoadRunner redispatches it untouched,
        // then sends this worker a stop command. It may also shut down while we wait.
        if ($relay->waitPayload() === null) {
            return;
        }
        $relay->stop();
        if ($relay->waitPayload() !== null) {
            throw new RuntimeException('RoadRunner sent another job after the worker asked to stop.');
        }
    }
}
