<?php

declare(strict_types=1);

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

return new class implements RequestHandlerInterface {
    private readonly string $boot;
    private int $count = 0;

    public function __construct()
    {
        $this->boot = bin2hex(random_bytes(8));
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getUri()->getPath() === '/slow') {
            error_log('fixture-slow-started');
            usleep(750_000);
        }
        if ($request->getUri()->getPath() === '/fail') {
            throw new RuntimeException('fixture failure');
        }

        return new Response(201, [
            'Content-Type' => 'application/json',
            'Set-Cookie' => ['one=1', 'two=2'],
        ], json_encode([
            'boot' => $this->boot,
            'count' => ++$this->count,
            'identity' => $request->getHeaderLine('X-Identity'),
            'cookie' => $request->getCookieParams()['probe'] ?? null,
            'body' => (string) $request->getBody(),
        ], JSON_THROW_ON_ERROR));
    }
};
