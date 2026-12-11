<?php

namespace App\Http\Controllers\Api;

use App\Enums\CloudVerdict;
use App\Enums\ScanActorType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Services\VerificationService;
use App\Support\NfcPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class IotController extends Controller
{
    public function nfcVerify(Request $request, VerificationService $service): JsonResponse
    {
        $data = $request->validate([
            'payload' => ['required', 'string', 'max:512'],
            'device_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'mode' => ['required', 'string', 'in:factory_station,retail_kiosk'],
            'station_context' => ['nullable', 'string', 'max:32'],
        ]);

        $decoded = NfcPayload::decode((string) $data['payload']);
        if ($decoded === null) {
            return response()->json([
                'ok' => false,
                'status' => 'invalid_payload',
                'led' => 'red',
                'beeps' => 3,
                'serial' => null,
                'affects_ownership' => false,
            ], 422);
        }

        $factoryMode = $data['mode'] === 'factory_station';
        $actorType = $factoryMode ? ScanActorType::IotStation : ScanActorType::CustomerGuest;
        $actorRole = $factoryMode ? UserRole::FactoryWorker : UserRole::Customer;

        $result = $service->crossCheck([[
            'sync_uuid' => (string) Str::uuid(),
            'outer_serial' => $decoded['outer_serial'],
            'inner_serial' => $decoded['inner_serial'],
            'device_token' => 'iot:'.$data['device_id'],
            'scan_mode' => 'online_live',
            'scan_actor_type' => $actorType->value,
            'station_context' => $data['station_context'] ?? null,
            'scanned_at' => now()->toIso8601String(),
        ]], $actorRole)['results'][0];

        $verdict = CloudVerdict::tryFrom((string) $result['verdict']) ?? CloudVerdict::ForgedSignature;
        $positive = $verdict->isPositive();
        $status = in_array($verdict, [CloudVerdict::OwnerRepeatOk, CloudVerdict::StoreGraceOk], true)
            ? CloudVerdict::VerifiedClean->value
            : $verdict->value;

        $led = $positive ? 'green' : ($verdict === CloudVerdict::Expired ? 'yellow' : 'red');
        $beeps = $positive ? 1 : ($verdict === CloudVerdict::Expired ? 2 : 3);

        return response()->json([
            'ok' => $positive,
            'status' => $status,
            'led' => $led,
            'beeps' => $beeps,
            'serial' => $result['outer_serial'],
            'affects_ownership' => (bool) $result['affects_ownership'],
        ]);
    }
}
