<?php

declare(strict_types=1);

use MonkeysLegion\Runtime\SapiResponseEmitter;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;

require dirname(__DIR__) . '/vendor/autoload.php';

$file = tmpfile();
if ($file === false) {
    throw new RuntimeException('Could not open temporary file.');
}
$block = str_repeat('0123456789abcdef', 4096);
for ($i = 0; $i < 512; ++$i) {
    if (fwrite($file, $block) !== strlen($block)) {
        throw new RuntimeException('Could not write fixture stream.');
    }
}
// The cursor is at EOF; a seekable response must still emit the complete body.
$response = new Response((int) $argv[2], [], Stream::create($file));
(new SapiResponseEmitter())($response, new ServerRequest($argv[1], 'http://localhost/'));
