<?php

use App\Support\Http\WebhookBodyLimit;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Avisos entrantes (webhooks) con un cuerpo más grande que el de cualquier proveedor: 413 sin leerlo ni decodificarlo
// (0.67.0, auditoría C3; App\Support\Http\WebhookBodyLimit).
if (WebhookBodyLimit::tooLarge($_SERVER)) {
    http_response_code(413);
    exit;
}

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
