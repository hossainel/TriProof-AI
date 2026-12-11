<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\ScanLog;
use App\Models\SerialRegistry;
use App\Models\User;
use App\Services\Auth\JwtService;
use App\Services\Crypto\MasterKeyService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class CustomerAuthController extends Controller
{
    private const DUMMY_HASH = '$2y$12$vmuZPj/Tl0rE9VbVd2NtyevI1Tx05EzDiaGtfzPVY/wZtXUFYGOke';

    public function register(Request $request, JwtService $jwt, MasterKeyService $keys): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9][0-9\s-]{6,30}$/', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
            'language_pref' => ['nullable', 'string', 'in:en,bn'],
        ]);

        $email = isset($data['email']) ? strtolower(trim((string) $data['email'])) : null;
        $phone = isset($data['phone']) ? preg_replace('/[\s-]+/', '', (string) $data['phone']) : null;

        if ($email === null && $phone === null) {
            throw ValidationException::withMessages([
                'email' => ['Provide an email address or a phone number.'],
            ]);
        }

        $user = User::query()->create([
            'name' => trim((string) $data['name']),
            'email' => $email ?? 'phone.'.substr(hash('sha256', (string) $phone), 0, 24).'@customers.triproof.local',
            'phone' => $phone,
            'password_hash' => Hash::make((string) $data['password']),
            'role' => UserRole::Customer,
            'language_pref' => $data['language_pref'] ?? 'en',
            'factory_id' => null,
        ]);

        return ApiResponse::success(
            $this->sessionPayload($jwt->issue($user), $user, $keys),
            'Customer account created.',
            201
        );
    }

    public function login(Request $request, JwtService $jwt, MasterKeyService $keys): JsonResponse
    {
        $data = $request->validate([
            'email' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'login' => ['nullable', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $identifier = trim((string) ($data['email'] ?? $data['login'] ?? $data['phone'] ?? ''));
        if ($identifier === '') {
            throw ValidationException::withMessages([
                'email' => ['An email address or phone number is required.'],
            ]);
        }

        $query = User::query()->where('role', UserRole::Customer);
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $query->whereRaw('LOWER(email) = ?', [strtolower($identifier)]);
        } else {
            $normalizedPhone = preg_replace('/[\s-]+/', '', $identifier);
            $query->where(function ($builder) use ($identifier, $normalizedPhone) {
                $builder->where('phone', $normalizedPhone)
                    ->orWhere('phone', $identifier);
            });
        }

        $user = $query->first();
        $valid = Hash::check((string) $data['password'], $user?->getAuthPassword() ?? self::DUMMY_HASH)
            && $user !== null;

        if (! $valid) {
            throw ValidationException::withMessages([
                'email' => ['The provided customer email/phone or password is incorrect.'],
            ]);
        }

        return ApiResponse::success(
            $this->sessionPayload($jwt->issue($user), $user, $keys),
            'Customer authenticated.'
        );
    }

    public function me(Request $request, MasterKeyService $keys): JsonResponse
    {
        return ApiResponse::success([
            'user' => $this->userPayload($request->user()),
            'verification' => [
                'algorithm' => 'Ed25519',
                'key_ring' => $keys->keyRing(),
            ],
        ]);
    }

    public function scans(Request $request): JsonResponse
    {
        $user = $request->user();
        $perPage = min(50, max(1, (int) $request->query('per_page', 25)));

        $scans = ScanLog::query()
            ->where('scanner_user_id', $user->id)
            ->where('affects_ownership', true)
            ->latest('scanned_at')
            ->paginate($perPage);

        $owned = SerialRegistry::query()
            ->with('po:id,po_number')
            ->where('owner_user_id', $user->id)
            ->orderByDesc('claimed_at')
            ->limit(100)
            ->get();

        return ApiResponse::success([
            'user' => $this->userPayload($user),
            'owned_products' => $owned->map(fn (SerialRegistry $unit) => [
                'outer_serial' => $unit->outer_serial,
                'po_number' => $unit->po?->po_number,
                'factory_id' => $unit->factory_id,
                'machine_id' => $unit->machine_id,
                'batch_id' => $unit->batch_id,
                'unit_number' => $unit->unit_number,
                'prod_date' => $unit->prod_date?->toDateString(),
                'exp_date' => $unit->exp_date?->toDateString(),
                'status' => $unit->status->value,
                'claimed_at' => $unit->claimed_at?->toIso8601String(),
            ])->values(),
            'scans' => $scans->getCollection()->map(fn (ScanLog $scan) => [
                'sync_uuid' => $scan->sync_uuid,
                'outer_serial' => $scan->outer_serial,
                'verdict' => $scan->cloud_cross_check_verdict->value,
                'scan_actor_type' => $scan->scan_actor_type?->value,
                'affects_ownership' => (bool) $scan->affects_ownership,
                'device_token' => $scan->device_token,
                'scanned_at' => $scan->scanned_at?->toIso8601String(),
            ])->values(),
            'pagination' => [
                'current_page' => $scans->currentPage(),
                'per_page' => $scans->perPage(),
                'total' => $scans->total(),
                'last_page' => $scans->lastPage(),
            ],
        ]);
    }

    private function sessionPayload(array $token, User $user, MasterKeyService $keys): array
    {
        unset($token['claims']);

        return [
            'token' => $token['token'],
            'token_type' => $token['token_type'],
            'expires_in' => $token['expires_in'],
            'expires_at' => $token['expires_at'],
            'user' => $this->userPayload($user),
            'verification' => [
                'algorithm' => 'Ed25519',
                'key_ring' => $keys->keyRing(),
            ],
            'api_version' => 'v1',
        ];
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'language_pref' => $user->language_pref,
            'factory_id' => $user->factory_id,
        ];
    }
}
