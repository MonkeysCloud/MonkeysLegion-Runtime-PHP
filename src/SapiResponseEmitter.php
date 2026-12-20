<?php

declare(strict_types=1);

namespace MonkeysLegion\Runtime;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final class SapiResponseEmitter
{
    private const BODY_CHUNK_BYTES = 8192;

    public function __invoke(ResponseInterface $response, ?ServerRequestInterface $request): void
    {
        $status = $response->getStatusCode();
        $stream = null;
        if ($request?->getMethod() !== 'HEAD' && $status >= 200 && !in_array($status, [204, 205, 304], true)) {
            $stream = $response->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
        }

        if (headers_sent()) {
            throw new RuntimeException('Cannot emit a PSR response after SAPI output has started.');
        }

        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                header("$name: $value", false);
            }
        }
        // PHP may change the status when a Location header is set.
        http_response_code($status);
        if ($stream !== null) {
            while (!$stream->eof()) {
                $chunk = $stream->read(self::BODY_CHUNK_BYTES);
                // Reading a stream can change its EOF state.
                if ($chunk === '' && !$stream->eof()) { // @phpstan-ignore booleanNot.alwaysTrue
                    throw new RuntimeException('PSR response stream returned no data before EOF.');
                }
                echo $chunk;
            }
        }
    }
}
