# MonkeysLegion Runtime

Run a **PSR-15 request handler** in a long-lived PHP worker with FrankenPHP or RoadRunner. Runtime bridges the native worker loop to PSR-7 requests and responses. It works with any PSR-15 application, not just MonkeysLegion.

## Installation

Requires PHP 8.4 or later. Install Runtime and the PSR-7 implementation used by these examples:

```sh
composer require monkeyscloud/monkeyslegion-runtime:^0.1 nyholm/psr7:^1.8
```

Install only the integration you use: `nyholm/psr7-server` for the FrankenPHP example or `spiral/roadrunner-http` for RoadRunner. Install the corresponding native server binary separately.

Both examples assume `bootstrap/handler.php` returns your application's `Psr\Http\Server\RequestHandlerInterface`. Boot it once, but create and clean up request-specific state on every call.

## FrankenPHP

```sh
composer require nyholm/psr7-server:^1.1
```

Save as `bin/frankenphp-worker.php`:

```php
<?php

declare(strict_types=1);

use MonkeysLegion\Runtime\FrankenPhpWorker;
use MonkeysLegion\Runtime\WorkerLimits;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;

require dirname(__DIR__) . '/vendor/autoload.php';
$handler = require dirname(__DIR__) . '/bootstrap/handler.php';
$factory = new Psr17Factory();
$creator = new ServerRequestCreator($factory, $factory, $factory, $factory);

(new FrankenPhpWorker($handler, $creator->fromGlobals(...), $factory,
    new WorkerLimits(maxRequests: 250)))->run();
```

Set the worker script in your FrankenPHP configuration. For a local smoke run from your application root, with `public/` as the document root:

```sh
frankenphp php-server --listen 127.0.0.1:8081 --root public --worker bin/frankenphp-worker.php,1
```

Runtime creates a new PSR-7 request inside each native callback and emits the response before the callback returns. The default emitter reads the body in bounded chunks; application or server output buffering can still retain data.

## RoadRunner

```sh
composer require spiral/roadrunner-http:^4.2
```

Save as `bin/roadrunner-worker.php`:

```php
<?php

declare(strict_types=1);

use MonkeysLegion\Runtime\RoadRunnerWorker;
use MonkeysLegion\Runtime\WorkerLimits;
use Nyholm\Psr7\Factory\Psr17Factory;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;

require dirname(__DIR__) . '/vendor/autoload.php';
$handler = require dirname(__DIR__) . '/bootstrap/handler.php';
$factory = new Psr17Factory();
$worker = new PSR7Worker(Worker::create(), $factory, $factory, $factory);

(new RoadRunnerWorker($handler, $worker, $factory,
    new WorkerLimits(maxRequests: 250)))->run();
```

Example `.rr.yaml` for a local run (`rr serve -c .rr.yaml`):

```yaml
version: '3'
server:
  command: 'php -d display_errors=0 bin/roadrunner-worker.php'
  relay: pipes
http:
  address: 127.0.0.1:8082
  pool:
    num_workers: 1
    destroy_timeout: 5s
```

Keep application logs on stderr or a separate sink, not the relay's stdout. Read request data from the PSR-7 request, not `$_SERVER`.

## Worker lifecycle and deployment

- `WorkerLimits` accepts `maxRequests` and `maxMemoryBytes`. Zero disables that limit. Thresholds are checked after a response, not during a request. The memory threshold measures PHP allocator usage, not RSS and not a hard process memory cap.
- An unhandled handler error returns an empty 500 response when possible and retires the worker. A response that fails during emission is not retried. Configure restart and graceful shutdown through the native server.
- Runtime does not reset DI services, authentication, session, tenant, or database state for you. Do not capture a request in a long-lived service. Test isolation and responses that need state during emission before accepting production traffic. PHP-FPM remains the default for applications that have not passed those checks.

## Development

```sh
composer install
composer test
composer phpstan
python3 fixtures/smoke.py frankenphp /path/to/frankenphp
python3 fixtures/smoke.py roadrunner /path/to/rr
```

The smoke scripts exercise native request handling, worker recycling, handler failure, and shutdown during an in-flight request on loopback. They do not qualify a production application. See [LICENSE](LICENSE) for the MIT license.
