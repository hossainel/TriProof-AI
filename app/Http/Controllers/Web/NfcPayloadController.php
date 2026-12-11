<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\NfcPayloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NfcPayloadController extends Controller
{
    public function show(Request $request, NfcPayloadService $service): JsonResponse
    {
        $serial = trim((string) $request->query('outer_serial', ''));

        if ($serial === '') {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'serial_required', 'message' => 'Enter an outer serial first.'],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $service->forSerial($request->user(), $serial),
        ]);
    }
}
