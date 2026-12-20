<?php

declare(strict_types=1);

use MonkeysLegion\Runtime\RoadRunnerWorker;
use MonkeysLegion\Runtime\WorkerLimits;
use Nyholm\Psr7\Factory\Psr17Factory;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;

require dirname(__DIR__) . '/vendor/autoload.php';

$factory = new Psr17Factory();
$handler = require __DIR__ . '/handler.php';
$worker = new PSR7Worker(Worker::create(), $factory, $factory, $factory);
(new RoadRunnerWorker($handler, $worker, $factory, new WorkerLimits(maxRequests: 2)))->run();
