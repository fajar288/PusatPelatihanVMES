<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Standar: public/ berada di dalam root Laravel. Split cPanel (document root dikunci di /public_html/api):
// inti Laravel ditaruh di luar public_html (~/ppti/backend/current, ~/ppti/backend, atau env PPTI_BACKEND_PATH).
$backendRoot = file_exists(__DIR__.'/../vendor/autoload.php')
    ? dirname(__DIR__)
    : (($_SERVER['PPTI_BACKEND_PATH'] ?? getenv('PPTI_BACKEND_PATH')) ?: (
        file_exists(dirname(__DIR__, 2).'/ppti/backend/current/vendor/autoload.php')
            ? dirname(__DIR__, 2).'/ppti/backend/current'
            : dirname(__DIR__, 2).'/ppti/backend'
    ));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = $backendRoot.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require $backendRoot.'/vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once $backendRoot.'/bootstrap/app.php';

$app->handleRequest(Request::capture());
