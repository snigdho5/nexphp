<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Nex\Foundation\Application;
use Nex\Http\ResponseEmitter;
use Nex\Http\Responses\JsonResponse;
use Nex\Http\ServerRequestFactory;

$app = Application::create(dirname(__DIR__));

$app->get('/', fn () => new JsonResponse([
    'framework' => 'NexPHP',
    'version'   => Application::VERSION,
    'status'    => 'ok',
    'docs'      => 'https://nexphp.com',
]));

$app->get('/health', fn () => new JsonResponse([
    'status' => 'ok',
]));

$request = ServerRequestFactory::fromGlobals();
$response = $app->handle($request);
(new ResponseEmitter())->emit($response);
