<?php

declare(strict_types=1);

namespace MonkeysLegion\Runtime\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SapiResponseEmitterTest extends TestCase
{
    public static function responses(): iterable
    {
        yield 'large GET' => ['GET', 200, true];
        yield 'HEAD' => ['HEAD', 200, false];
        yield 'no content' => ['GET', 204, false];
        yield 'reset content' => ['GET', 205, false];
        yield 'not modified' => ['GET', 304, false];
        yield 'informational' => ['GET', 103, false];
    }

    #[DataProvider('responses')]
    public function testEmitUnderMemoryLimit(string $method, int $status, bool $withBody): void
    {
        $stdout = tmpfile();
        $stderr = tmpfile();
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        try {
            $process = proc_open([
                PHP_BINARY, '-d', 'memory_limit=16M', '-d', 'output_buffering=0',
                dirname(__DIR__) . '/fixtures/emit-large-response.php', $method, (string) $status,
            ], [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr], $pipes);
            self::assertIsResource($process);
            fclose($pipes[0]);
            $exit = proc_close($process);
            rewind($stderr);
            self::assertSame(0, $exit, stream_get_contents($stderr) ?: 'Emitter subprocess failed.');
            self::assertSame($withBody ? 32 * 1024 * 1024 : 0, fstat($stdout)['size']);
            if ($withBody) {
                $expected = hash_init('sha256');
                $block = str_repeat('0123456789abcdef', 4096);
                for ($i = 0; $i < 512; ++$i) {
                    hash_update($expected, $block);
                }
                rewind($stdout);
                $actual = hash_init('sha256');
                hash_update_stream($actual, $stdout);
                self::assertSame(hash_final($expected), hash_final($actual));
            }
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }
}
