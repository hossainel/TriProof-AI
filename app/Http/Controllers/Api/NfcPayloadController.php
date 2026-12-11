<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NfcPayloadService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NfcPayloadController extends Controller
{
    public function show(Request $request, string $serial, NfcPayloadService $service): JsonResponse
    {
        return ApiResponse::success(
            $service->forSerial($request->user(), $serial),
            'NFC payload generated.'
        );
    }
}
