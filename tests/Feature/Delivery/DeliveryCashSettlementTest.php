<?php

namespace Tests\Feature\Delivery;

use App\Models\AuditLog;
use App\Models\DeliveryBoyCashMovement;
use App\Models\DeliveryBoyCashSession;
use App\Models\DeliveryStop;
use App\Models\User;
use App\Services\Delivery\DeliveryBoyCashSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Feature\Delivery\Concerns\HandoverFixtures;
use Tests\TestCase;

/**
 * [CAISSE LIVREUR 2026-12-01 · propriétaire] « Le livreur a pris 40 € pour la livraison, la paie est déduite, il rend les billets et
 * garde la monnaie : il faut garder ça en compte pour que ce soit gérable. »
 *
 * Scénario de référence : le livreur encaisse 40 €, la caisse lui verse 15 € de paie (prélevés sur ses espèces), il déclare avoir
 * rendu 20 € de billets (la caisse confirme), il lui reste 5 € de monnaie : écart 0, et ces 5 € sont son fond du service suivant.
 *
 * @group delivery
 */
class DeliveryCashSettlementTest extends TestCase
{
    use RefreshDatabase;
    use HandoverFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHandover();
        Cache::flush();
        $this->staffAccount->givePermissionTo('pos');
    }

    protected function tearDown(): void
    {
        DeliveryStop::flushEventListeners();
        AuditLog::flushEventListeners();
        $this->tearDownHandover();
        parent::tearDown();
    }

    private function as(User $u, string $method, string $url, array $body = [], ?string $idem = null)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum')
            ->withHeaders(['x-api-key' => 'test-api-key', 'X-Idempotency-Key' => $idem ?? (string) Str::uuid(), 'Accept' => 'application/json'])
            ->json($method, $url, $body);
    }

    /** Le livreur a encaissé $euros en espèces : service ouvert, argent dans la sacoche. */
    private function shiftWithCash(float $euros, float $opening = 0): DeliveryBoyCashSession
    {
        $session = app(DeliveryBoyCashSessionService::class)->openSession((int) $this->courier->branch_id, (int) $this->courier->id, $opening, (int) $this->adminAccount->id);
        app(DeliveryBoyCashSessionService::class)->recordMovement(
            (int) $session->id, DeliveryBoyCashMovement::TYPE_ORDER_COLLECT, $euros, DeliveryBoyCashMovement::DIRECTION_IN, null, 'test'
        );

        return $session->fresh();
    }

    private function pos(string $method, string $url, array $body = [])
    {
        return $this->as($this->staffAccount, $method, $url, $body);
    }

    private function mine(string $method, string $url, array $body = [])
    {
        return $this->as($this->courier, $method, $url, $body);
    }

    public function test_the_reference_scenario_pay_handover_change_kept_and_carried_over(): void
    {
        $s = $this->shiftWithCash(40);

        // La caisse verse 15 € de paie, prélevés sur ses espèces.
        $r = $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/pay", ['amount' => 15, 'note' => 'Soirée du 1er'])->assertOk();
        $this->assertEquals(15.0, $r->json('data.pay_total'));
        $this->assertEquals(25.0, $r->json('data.expected_cash'));

        // Le livreur déclare avoir rendu 20 € de billets : ça sort de « attendu » et reste à confirmer.
        $r = $this->mine('POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 20])->assertOk();
        $this->assertEquals(5.0, $r->json('data.expected_cash'));
        $this->assertSame(1, $r->json('data.handover_pending.count'));
        $this->assertEquals(20.0, $r->json('data.handover_pending.amount'));

        // La caisse confirme.
        $movement = DeliveryBoyCashMovement::query()->withoutGlobalScopes()->where('type', 'handover')->firstOrFail();
        $this->pos('POST', "/api/admin/pos-delivery/cash/movements/{$movement->id}/confirm")->assertOk()
            ->assertJsonPath('data.handover_pending.count', 0);

        // Il clôture : 5 € comptés, 5 € gardés.
        $close = $this->mine('POST', '/api/frontend/delivery-run/cash/close', ['counted_cash' => 5, 'kept_cash' => 5, 'session_id' => $s->id])->assertOk();
        $this->assertEquals(0.0, $close->json('data.variance'), 'le compte est bon');
        $this->assertEquals(5.0, $close->json('data.kept_amount'));

        // La caisse valide.
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/validate")->assertOk()->assertJsonPath('data.status', 'reconciled');

        // Service suivant (ouvert tout seul à la première remise encaissée) : fond = la monnaie gardée.
        $stop = $this->departed($this->delivery());
        $this->mine('POST', "/api/frontend/delivery-run/stops/{$stop->id}/deliver", ['collected_cents' => 2750])->assertOk();
        $next = $this->mine('GET', '/api/frontend/delivery-run/cash')->assertOk();
        $this->assertTrue($next->json('data.open'));
        $this->assertEquals(5.0, $next->json('data.opening_amount'), 'les 5 € gardés sont reportés, jamais perdus');
        $this->assertEquals(32.5, $next->json('data.expected_cash'), '5 de monnaie + 27,50 encaissés');
    }

    public function test_without_kept_change_the_next_shift_starts_at_zero_as_before(): void
    {
        $s = $this->shiftWithCash(40);
        $this->mine('POST', '/api/frontend/delivery-run/cash/close', ['counted_cash' => 40, 'session_id' => $s->id])->assertOk();

        $stop = $this->departed($this->delivery());
        $this->mine('POST', "/api/frontend/delivery-run/stops/{$stop->id}/deliver", ['collected_cents' => 2750])->assertOk();

        $this->assertEquals(0.0, $this->mine('GET', '/api/frontend/delivery-run/cash')->json('data.opening_amount'));
    }

    public function test_the_courier_cannot_hand_over_more_than_he_holds(): void
    {
        $this->shiftWithCash(10);

        $this->mine('POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 10.01])->assertStatus(422);
        $this->mine('POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 0])->assertStatus(422);
        $this->mine('POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 'abc'])->assertStatus(422);
        $this->mine('POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 10])->assertOk();
        $this->assertSame(1, DeliveryBoyCashMovement::query()->withoutGlobalScopes()->where('type', 'handover')->count());
    }

    public function test_the_courier_cannot_hand_over_without_an_open_shift_and_only_a_courier_can(): void
    {
        $this->mine('POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 5])->assertStatus(422);
        $this->shiftWithCash(10);
        $this->as($this->customerAccount, 'POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 5])->assertStatus(403);
        $this->as($this->staffAccount, 'POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 5])->assertStatus(403);
    }

    public function test_kept_change_can_never_exceed_what_was_counted(): void
    {
        $s = $this->shiftWithCash(40);

        $this->mine('POST', '/api/frontend/delivery-run/cash/close', ['counted_cash' => 40, 'kept_cash' => 40.01, 'session_id' => $s->id])->assertStatus(422);
        $this->mine('POST', '/api/frontend/delivery-run/cash/close', ['counted_cash' => 40, 'kept_cash' => -1, 'session_id' => $s->id])->assertStatus(422);
        $this->assertSame(DeliveryBoyCashSession::STATUS_OPEN, $s->fresh()->status, 'une saisie fausse ne clôture rien');
    }

    public function test_the_cash_desk_cannot_pay_more_than_the_courier_holds_nor_on_a_closed_shift(): void
    {
        $s = $this->shiftWithCash(20);

        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/pay", ['amount' => 20.01])->assertStatus(422);
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/pay", ['amount' => 20])->assertOk();
        $this->mine('POST', '/api/frontend/delivery-run/cash/close', ['counted_cash' => 0, 'session_id' => $s->id])->assertOk();
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/pay", ['amount' => 1])->assertStatus(422);
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/receive", ['amount' => 1])->assertStatus(422);
    }

    public function test_a_shift_cannot_be_validated_while_a_handover_is_unconfirmed(): void
    {
        $s = $this->shiftWithCash(30);
        $this->mine('POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 30])->assertOk();
        $this->mine('POST', '/api/frontend/delivery-run/cash/close', ['counted_cash' => 0, 'session_id' => $s->id])->assertOk();

        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/validate")->assertStatus(422);

        $m = DeliveryBoyCashMovement::query()->withoutGlobalScopes()->where('type', 'handover')->firstOrFail();
        $this->pos('POST', "/api/admin/pos-delivery/cash/movements/{$m->id}/confirm")->assertOk();
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/validate")->assertOk()->assertJsonPath('data.status', 'reconciled');
    }

    public function test_a_validated_shift_is_frozen_and_confirming_twice_changes_nothing(): void
    {
        $s = $this->shiftWithCash(30);
        $this->mine('POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 30])->assertOk();
        $m = DeliveryBoyCashMovement::query()->withoutGlobalScopes()->where('type', 'handover')->firstOrFail();
        $this->pos('POST', "/api/admin/pos-delivery/cash/movements/{$m->id}/confirm")->assertOk();
        $first = $m->fresh()->confirmed_at;
        $this->pos('POST', "/api/admin/pos-delivery/cash/movements/{$m->id}/confirm")->assertOk();
        $this->assertEquals($first, $m->fresh()->confirmed_at, 'la seconde confirmation ne réécrit rien');
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/close", ['counted_cash' => 0])->assertOk();
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/validate")->assertOk();

        $this->pos('POST', "/api/admin/pos-delivery/cash/movements/{$m->id}/confirm")->assertStatus(422);
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/pay", ['amount' => 1])->assertStatus(422);
    }

    public function test_only_the_cash_desk_can_touch_the_couriers_money(): void
    {
        $s = $this->shiftWithCash(20);

        foreach ([$this->customerAccount, $this->courier] as $intruder) {
            $this->as($intruder, 'GET', '/api/admin/pos-delivery/cash')->assertStatus(403);
            $this->as($intruder, 'POST', "/api/admin/pos-delivery/cash/{$s->id}/pay", ['amount' => 1])->assertStatus(403);
        }
        $this->assertSame(0, DeliveryBoyCashMovement::query()->withoutGlobalScopes()->where('type', 'driver_pay')->count());
    }

    public function test_the_cash_desk_lists_open_and_unvalidated_shifts_with_their_totals(): void
    {
        $s = $this->shiftWithCash(40);
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/pay", ['amount' => 15])->assertOk();

        $r = $this->pos('GET', '/api/admin/pos-delivery/cash')->assertOk();

        $row = collect($r->json('data'))->firstWhere('session_id', $s->id);
        $this->assertSame($this->courier->name, $row['name']);
        $this->assertEquals(25.0, $row['expected_cash']);
        $this->assertEquals(15.0, $row['pay_total']);
        $this->assertSame('Paie du livreur', $row['settlement'][0]['label']);
    }

    public function test_every_money_gesture_leaves_an_audit_trace_and_nothing_is_ever_deleted(): void
    {
        $s = $this->shiftWithCash(40);
        $this->pos('POST', "/api/admin/pos-delivery/cash/{$s->id}/pay", ['amount' => 15])->assertOk();
        $this->mine('POST', '/api/frontend/delivery-run/cash/handover', ['amount' => 20])->assertOk();

        $actions = AuditLog::query()->pluck('action')->all();
        $this->assertGreaterThanOrEqual(3, count(array_filter($actions, fn ($a) => $a === 'cash.delivery.movement.recorded')), 'collecte + paie + rendu');
    }
}
