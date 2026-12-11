<?php

namespace Tests\Feature;

use App\Enums\SerialStatus;
use App\Enums\UserRole;
use App\Models\PurchaseOrder;
use App\Models\ScanLog;
use App\Models\SerialRegistry;
use App\Models\User;
use App\Support\NfcPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\Concerns\TriProofFixtures;
use Tests\TestCase;

class OwnershipIsolationTest extends TestCase
{
    use RefreshDatabase;
    use TriProofFixtures;

    private PurchaseOrder $order;

    private User $buyer;

    /** @var Collection<int, SerialRegistry> */
    private $serials;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-11 10:00:00');

        [$this->order, $this->buyer] = $this->makeOrder(20);
        $this->generateSerials($this->order, $this->buyer, 8);
        $this->serials = $this->order->serials()->orderBy('unit_number')->get()->values();
    }

    public function test_factory_scans_verify_without_claiming_and_customer_claims_later(): void
    {
        $factory = User::factory()->create([
            'role' => UserRole::FactoryWorker,
            'factory_id' => 'DHK04',
        ]);
        $token = $this->token($factory);
        $serial = $this->serials[0];

        $logs = [];
        for ($i = 1; $i <= 5; $i++) {
            $logs[] = $this->log($serial, 'factory-line-01', [
                'sync_uuid' => (string) Str::uuid(),
                'scan_actor_type' => 'factory_worker',
                'station_context' => $i === 1 ? 'qc_check' : 'carton_packing',
                'scanned_at' => now()->addMinutes($i)->toIso8601String(),
            ]);
        }

        $response = $this->withToken($token)->postJson('/api/v1/verify/online-crosscheck', ['logs' => $logs]);
        $response->assertOk();

        foreach ($response->json('data.results') as $result) {
            $this->assertSame('verified_clean', $result['verdict']);
            $this->assertFalse($result['claimed_now']);
            $this->assertFalse($result['affects_ownership']);
            $this->assertSame('factory_worker', $result['scan_actor_type']);
        }

        $serial->refresh();
        $this->assertSame(SerialStatus::Generated, $serial->status);
        $this->assertNull($serial->claimed_device_token);
        $this->assertNull($serial->claimed_at);
        $this->assertNull($serial->owner_user_id);

        $this->assertSame(5, ScanLog::query()
            ->where('outer_serial', $serial->outer_serial)
            ->where('scan_actor_type', 'factory_worker')
            ->where('affects_ownership', false)
            ->where('scanner_user_id', $factory->id)
            ->whereNotNull('station_context')
            ->count());

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $guest = $this->postJson('/api/v1/verify/online-crosscheck', [
            'logs' => [$this->log($serial, 'customer-phone-01', [
                'sync_uuid' => (string) Str::uuid(),
                'scan_actor_type' => 'customer_guest',
                'gps_lat' => 23.8103,
                'gps_lng' => 90.4125,
                'scanned_at' => now()->toIso8601String(),
            ])],
        ]);

        $guest->assertOk();
        $this->assertSame('verified_clean', $guest->json('data.results.0.verdict'));
        $this->assertTrue($guest->json('data.results.0.claimed_now'));
        $this->assertTrue($guest->json('data.results.0.affects_ownership'));

        $serial->refresh();
        $this->assertSame(SerialStatus::ClaimedGenuine, $serial->status);
        $this->assertSame('customer-phone-01', $serial->claimed_device_token);
    }

    public function test_second_customer_outside_grace_triggers_clone_detection(): void
    {
        $serial = $this->serials[1];

        $this->postJson('/api/v1/verify/online-crosscheck', [
            'logs' => [$this->log($serial, 'customer-a', [
                'sync_uuid' => (string) Str::uuid(),
                'scan_actor_type' => 'customer_guest',
                'gps_lat' => 23.8103,
                'gps_lng' => 90.4125,
                'scanned_at' => now()->toIso8601String(),
            ])],
        ])->assertOk()->assertJsonPath('data.results.0.verdict', 'verified_clean');

        $clone = $this->postJson('/api/v1/verify/online-crosscheck', [
            'logs' => [$this->log($serial, 'customer-b', [
                'sync_uuid' => (string) Str::uuid(),
                'scan_actor_type' => 'customer_guest',
                'gps_lat' => 23.9000,
                'gps_lng' => 90.5000,
                'scanned_at' => now()->addMinutes(10)->toIso8601String(),
            ])],
        ]);

        $clone->assertOk();
        $this->assertSame('clone_detected', $clone->json('data.results.0.verdict'));
        $this->assertSame(SerialStatus::ClonedFlagged, $serial->fresh()->status);
        $this->assertCount(1, $clone->json('feedback_notifications'));
    }

    public function test_customer_registration_login_and_ownership_history(): void
    {
        $serial = $this->serials[2];

        $register = $this->postJson('/api/v1/auth/customer/register', [
            'name' => 'Rima Customer',
            'email' => 'rima@example.com',
            'password' => 'customer-pass-123',
            'password_confirmation' => 'customer-pass-123',
            'language_pref' => 'bn',
        ]);

        $register->assertCreated();
        $this->assertSame('customer', $register->json('data.user.role'));
        $token = $register->json('data.token');
        $this->assertNotEmpty($token);

        $login = $this->postJson('/api/v1/auth/customer/login', [
            'email' => 'rima@example.com',
            'password' => 'customer-pass-123',
        ]);
        $login->assertOk();
        $this->assertSame('customer', $login->json('data.user.role'));

        $scan = $this->withToken($token)->postJson('/api/v1/verify/online-crosscheck', [
            'logs' => [$this->log($serial, 'customer-app-rima', [
                'sync_uuid' => (string) Str::uuid(),
                'scan_actor_type' => 'customer_registered',
                'scanned_at' => now()->toIso8601String(),
            ])],
        ]);

        $scan->assertOk();
        $this->assertSame('verified_clean', $scan->json('data.results.0.verdict'));
        $this->assertTrue($scan->json('data.results.0.claimed_now'));

        $serial->refresh();
        $this->assertNotNull($serial->owner_user_id);
        $this->assertSame($register->json('data.user.id'), $serial->owner_user_id);

        $history = $this->withToken($token)->getJson('/api/v1/auth/customer/scans');
        $history->assertOk();
        $history->assertJsonPath('data.owned_products.0.outer_serial', $serial->outer_serial);
        $history->assertJsonPath('data.scans.0.outer_serial', $serial->outer_serial);
        $history->assertJsonPath('data.scans.0.scan_actor_type', 'customer_registered');
    }

    public function test_iot_factory_station_verifies_without_ownership_and_rejects_forgery(): void
    {
        config(['triproof.iot.device_key' => str_repeat('iot-test-key-', 4)]);
        $serial = $this->serials[3];
        $payload = NfcPayload::encode($serial->outer_serial, $serial->inner_serial);
        $headers = ['X-TriProof-Device-Key' => (string) config('triproof.iot.device_key')];

        $verified = $this->withHeaders($headers)->postJson('/api/v1/iot/nfc-verify', [
            'payload' => $payload,
            'device_id' => 'nodemcu-line-01',
            'mode' => 'factory_station',
            'station_context' => 'packing',
        ]);

        $verified->assertOk();
        $this->assertTrue($verified->json('ok'));
        $this->assertSame('verified_clean', $verified->json('status'));
        $this->assertSame('green', $verified->json('led'));
        $this->assertSame(1, $verified->json('beeps'));
        $this->assertFalse($verified->json('affects_ownership'));
        $this->assertNull($serial->fresh()->claimed_device_token);

        $forgedPayload = NfcPayload::encode($serial->outer_serial, substr($serial->inner_serial, 0, -4).'AAAA');
        $forged = $this->withHeaders($headers)->postJson('/api/v1/iot/nfc-verify', [
            'payload' => $forgedPayload,
            'device_id' => 'nodemcu-line-01',
            'mode' => 'factory_station',
        ]);

        $forged->assertOk();
        $this->assertFalse($forged->json('ok'));
        $this->assertSame('forged_signature', $forged->json('status'));
        $this->assertSame('red', $forged->json('led'));
        $this->assertSame(3, $forged->json('beeps'));
        $this->assertNull($serial->fresh()->claimed_device_token);
    }

    public function test_guest_cannot_run_a_factory_scan(): void
    {
        $serial = $this->serials[4];

        $this->postJson('/api/v1/verify/online-crosscheck', [
            'logs' => [$this->log($serial, 'anonymous-phone', [
                'sync_uuid' => (string) Str::uuid(),
                'scan_actor_type' => 'factory_worker',
            ])],
        ])->assertStatus(403)->assertJsonPath('error.code', 'factory_auth_required');

        $this->assertSame(0, ScanLog::query()->count());
    }

    public function test_factory_tokens_cannot_submit_customer_scans_to_claim_ownership(): void
    {
        $serial = $this->serials[6];
        $factory = User::factory()->create([
            'role' => UserRole::FactoryAdmin,
            'factory_id' => 'DHK04',
        ]);

        $this->withToken($this->token($factory))->postJson('/api/v1/verify/online-crosscheck', [
            'logs' => [$this->log($serial, 'factory-admin-phone', [
                'sync_uuid' => (string) Str::uuid(),
                'scan_actor_type' => 'customer_guest',
                'gps_lat' => 23.8103,
                'gps_lng' => 90.4125,
            ])],
        ])->assertStatus(403)->assertJsonPath('error.code', 'actor_role_mismatch');

        $serial->refresh();
        $this->assertNull($serial->claimed_device_token);
        $this->assertNull($serial->owner_user_id);
        $this->assertSame(0, ScanLog::query()->count());
    }

    public function test_registered_customer_actor_requires_an_authenticated_customer(): void
    {
        $serial = $this->serials[7];

        $this->postJson('/api/v1/verify/online-crosscheck', [
            'logs' => [$this->log($serial, 'anonymous-phone', [
                'sync_uuid' => (string) Str::uuid(),
                'scan_actor_type' => 'customer_registered',
            ])],
        ])->assertStatus(403)->assertJsonPath('error.code', 'customer_auth_required');

        $this->assertNull($serial->fresh()->claimed_device_token);
        $this->assertSame(0, ScanLog::query()->count());
    }

    public function test_nfc_payload_endpoint_returns_exact_tp1_payload(): void
    {
        $serial = $this->serials[5];
        $token = $this->token($this->buyer);

        $response = $this->withToken($token)->getJson(
            '/api/v1/serials/'.rawurlencode($serial->outer_serial).'/nfc-payload'
        );

        $response->assertOk();
        $expected = 'TP1:'.$serial->outer_serial.'|'.$serial->inner_serial;
        $this->assertSame($expected, $response->json('data.nfc.payload'));
        $this->assertSame(strlen($expected), $response->json('data.nfc.byte_length'));
        $this->assertTrue($response->json('data.nfc.tag_compatibility.ntag215'));
        $this->assertSame(strtoupper(bin2hex($expected)), $response->json('data.nfc.payload_hex'));
    }

    private function token(User $user): string
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);
        $response->assertOk();

        return (string) $response->json('data.token');
    }

    private function log(SerialRegistry $serial, string $device, array $overrides = []): array
    {
        return array_merge([
            'sync_uuid' => (string) Str::uuid(),
            'outer_serial' => $serial->outer_serial,
            'inner_serial' => $serial->inner_serial,
            'device_token' => $device,
            'scan_mode' => 'online_live',
            'scanned_at' => now()->toIso8601String(),
        ], $overrides);
    }
}
