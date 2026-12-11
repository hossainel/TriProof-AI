<?php

namespace Tests\Feature;

use App\Models\ScanLog;
use App\Models\SerialRegistry;
use App\Models\User;
use App\Services\Auth\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TriProofFixtures;
use Tests\TestCase;

class FactoryPairingTest extends TestCase
{
    use RefreshDatabase;
    use TriProofFixtures;

    public function test_factory_worker_can_pair_outer_and_inner_without_touching_ownership(): void
    {
        [$order, $buyer, $factory] = $this->makeOrder(5);
        $this->generateSerials($order, $buyer, 1, 'M01', 'B01');
        /** @var SerialRegistry $serial */
        $serial = $order->serials()->firstOrFail();

        $response = $this->withToken($this->token($factory))->postJson('/api/v1/factory/pair-labels', [
            'outer_serial' => $serial->outer_serial,
            'inner_serial' => $serial->inner_serial,
            'station_id' => 'labeling',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.matched', true)
            ->assertJsonPath('data.message', 'PAIRING VERIFIED — MATCHED')
            ->assertJsonPath('data.affects_ownership', false)
            ->assertJsonPath('data.station_id', 'labeling')
            ->assertJsonPath('data.factory_id', 'DHK04')
            ->assertJsonPath('data.batch_id', 'B01');

        $fresh = $serial->fresh();
        $this->assertNotNull($fresh->paired_at);
        $this->assertSame($factory->id, $fresh->paired_by);
        $this->assertSame('labeling', $fresh->station_id);
        $this->assertNull($fresh->owner_user_id);
        $this->assertNull($fresh->claimed_device_token);

        $log = ScanLog::query()->where('outer_serial', $serial->outer_serial)->latest('id')->firstOrFail();
        $this->assertSame('factory_worker', $log->scan_actor_type->value);
        $this->assertSame($factory->id, $log->scanner_user_id);
        $this->assertFalse($log->affects_ownership);
        $this->assertSame('labeling', $log->station_context);
    }

    public function test_pairing_accepts_combined_tp1_payloads(): void
    {
        [$order, $buyer, $factory] = $this->makeOrder(5);
        $this->generateSerials($order, $buyer, 1, 'M01', 'B01');
        $serial = $order->serials()->firstOrFail();

        $this->withToken($this->token($factory))->postJson('/api/v1/factory/pair-labels', [
            'outer_serial' => 'TP1:'.$serial->outer_serial.'|'.$serial->inner_serial,
            'inner_serial' => 'TP1:'.$serial->inner_serial,
        ])->assertOk()->assertJsonPath('data.matched', true);

        $this->assertNotNull($serial->fresh()->paired_at);
    }

    public function test_wrong_inner_or_outer_label_pair_is_rejected(): void
    {
        [$order, $buyer, $factory] = $this->makeOrder(5);
        $this->generateSerials($order, $buyer, 2, 'M01', 'B01');
        [$first, $second] = $order->serials()->orderBy('unit_number')->get()->all();

        $this->withToken($this->token($factory))->postJson('/api/v1/factory/pair-labels', [
            'outer_serial' => $first->outer_serial,
            'inner_serial' => $second->inner_serial,
            'station_id' => 'qc_check',
        ])->assertStatus(422)
            ->assertJsonPath('error.message', 'PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR');

        $this->assertNull($first->fresh()->paired_at);
        $this->assertSame(0, ScanLog::query()->count());

        $this->withToken($this->token($factory))->postJson('/api/v1/factory/pair-labels', [
            'outer_serial' => $first->outer_serial,
            'inner_serial' => 'not-a-valid-signature',
        ])->assertStatus(422)
            ->assertJsonPath('error.message', 'PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR');
    }

    public function test_pairing_requires_factory_authentication_and_matching_factory(): void
    {
        [$order, $buyer] = $this->makeOrder(5);
        $this->generateSerials($order, $buyer, 1, 'M01', 'B01');
        $serial = $order->serials()->firstOrFail();

        $payload = [
            'outer_serial' => $serial->outer_serial,
            'inner_serial' => $serial->inner_serial,
        ];

        $this->postJson('/api/v1/factory/pair-labels', $payload)->assertUnauthorized();

        $this->withToken($this->token($buyer))->postJson('/api/v1/factory/pair-labels', $payload)->assertForbidden();

        $this->withToken($this->token(User::factory()->customer()->create()))
            ->postJson('/api/v1/factory/pair-labels', $payload)
            ->assertForbidden();

        $this->withToken($this->token(User::factory()->factory('DHK05')->create()))
            ->postJson('/api/v1/factory/pair-labels', $payload)
            ->assertForbidden();

        $this->assertNull($serial->fresh()->paired_at);
    }

    private function token(User $user): string
    {
        return (string) app(JwtService::class)->issue($user)['token'];
    }

    public function test_web_factory_console_pairs_and_reports_mismatch(): void
    {
        [$order, $buyer, $factory] = $this->makeOrder(5);
        $this->generateSerials($order, $buyer, 2, 'M01', 'B01');
        [$first, $second] = $order->serials()->orderBy('unit_number')->get()->all();

        $this->actingAs($factory)
            ->post(route('factory.pair-labels'), [
                'outer_serial' => $first->outer_serial,
                'inner_serial' => $first->inner_serial,
                'station_id' => 'dispatch',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNotNull($first->fresh()->paired_at);
        $this->assertSame('dispatch', $first->fresh()->station_id);

        $this->actingAs($factory)
            ->from(route('dashboard'))
            ->post(route('factory.pair-labels'), [
                'outer_serial' => $first->outer_serial,
                'inner_serial' => $second->inner_serial,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error', 'PAIRING MISMATCH — WRONG INNER/OUTER LABEL PAIR');
    }
}
