<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FactoryPairingService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FactoryPairingController extends Controller
{
    public function store(Request $request, FactoryPairingService $service): JsonResponse
    {
        $data = $request->validate([
            'outer_serial' => ['required', 'string', 'max:512'],
            'inner_serial' => ['required', 'string', 'max:1024'],
            'station_id' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9._:-]*$/'],
        ]);

        $result = $service->pair(
            $request->user(),
            (string) $data['outer_serial'],
            (string) $data['inner_serial'],
            isset($data['station_id']) ? (string) $data['station_id'] : null,
        );

        return ApiResponse::success($result, 'Pairing event recorded.');
    }
}
