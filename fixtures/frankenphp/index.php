<?php

declare(strict_types=1);

use MonkeysLegion\Runtime\FrankenPhpWorker;
use MonkeysLegion\Runtime\WorkerLimits;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$factory = new Psr17Factory();
$creator = new ServerRequestCreator($factory, $factory, $factory, $factory);
$handler = require dirname(__DIR__) . '/handler.php';
(new FrankenPhpWorker($handler, $creator->fromGlobals(...), $factory, new WorkerLimits(maxRequests: 2)))->run();
