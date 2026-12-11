<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyIotDeviceKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = (string) config('triproof.iot.device_key');

        if (strlen($configured) < 16) {
            return response()->json([
                'ok' => false,
                'status' => 'iot_not_configured',
                'led' => 'red',
                'beeps' => 3,
            ], 503);
        }

        $provided = (string) ($request->header('X-TriProof-Device-Key')
            ?: $request->header('X-TriProof-Api-Key'));

        if ($provided === '' || ! hash_equals($configured, $provided)) {
            return response()->json([
                'ok' => false,
                'status' => 'unauthorized',
                'led' => 'red',
                'beeps' => 3,
            ], 401);
        }

        return $next($request);
    }
}
