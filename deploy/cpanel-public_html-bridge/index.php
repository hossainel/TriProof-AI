<?php

/**
 * cPanel `public_html/` bridge for hosts that cannot point the domain document
 * root at `public/`. Place this file + `.htaccess` in `public_html/`, and place
 * the Laravel application in `/home/YOUR_USER/triproof-app/`.
 *
 * If your app folder has another name, change `triproof-app` in this file and
 * in `.htaccess`. APP_URL should remain https://triproofai.xyz.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

$app = require __DIR__.'/../triproof-app/bootstrap/app.php';

// Serve static public assets + uploads from public_html/ instead of app/public.
$app->usePublicPath(__DIR__);

$kernel = $app->make(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
