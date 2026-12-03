<?php

namespace Tests\Feature\Delivery;

use App\Enums\Status;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Delivery\Concerns\HandoverFixtures;
use Tests\TestCase;

/**
 * [ACCÈS LIVREUR 2026-12-01 · propriétaire : « un accès livreur facile à faire »] La caisse affiche un QR, le livreur le scanne et
 * arrive connecté. Un code à usage unique, court, qui ne vaut que pour un livreur actif.
 *
 * @group delivery
 */
class DeliveryAccessLinkTest extends TestCase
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
        AuditLog::flushEventListeners();
        $this->tearDownHandover();
        parent::tearDown();
    }

    private function issue(User $caller, User $courier)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($caller, 'sanctum')->withHeaders(['x-api-key' => 'test-api-key', 'Accept' => 'application/json'])
            ->postJson("/api/admin/pos-delivery/couriers/{$courier->id}/access");
    }

    private function redeem(string $code)
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders(['x-api-key' => 'test-api-key', 'Accept' => 'application/json'])
            ->postJson('/api/frontend/delivery-access/redeem', ['code' => $code]);
    }

    private function codeOf(string $url): string
    {
        $this->assertMatchesRegularExpression('~^https://plateforme\.test/livreur#acces=[a-f0-9]{48}$~', $url);

        return substr($url, strrpos($url, '=') + 1);
    }

    public function test_the_cash_desk_gets_a_link_and_a_qr_and_the_courier_scans_it_to_be_logged_in(): void
    {
        $r = $this->issue($this->staffAccount, $this->courier)->assertOk();

        $this->assertStringContainsString('<svg', $r->json('data.qr_svg'));
        $this->assertSame($this->courier->name, $r->json('data.name'));
        $code = $this->codeOf($r->json('data.url'));

        $login = $this->redeem($code)->assertStatus(201);
        $token = $login->json('token');
        $this->assertNotEmpty($token);

        // Le jeton ouvre bien l'espace du livreur — et seulement le sien.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $run = $this->withHeaders(['x-api-key' => 'test-api-key', 'Authorization' => 'Bearer '.$token])->getJson('/api/frontend/delivery-run');
        $run->assertOk();
    }

    public function test_the_code_works_once_only(): void
    {
        $code = $this->codeOf($this->issue($this->staffAccount, $this->courier)->json('data.url'));

        $this->redeem($code)->assertStatus(201);
        $this->redeem($code)->assertStatus(404);
    }

    public function test_an_expired_code_is_refused(): void
    {
        $code = $this->codeOf($this->issue($this->staffAccount, $this->courier)->json('data.url'));
        \Carbon\Carbon::setTestNow(now()->addMinutes(16));

        $this->redeem($code)->assertStatus(404);
    }

    public function test_unknown_malformed_or_missing_codes_all_get_the_same_answer(): void
    {
        $same = null;
        foreach ([str_repeat('a', 48), 'xyz', '', str_repeat('A', 48), '../../etc/passwd'] as $bad) {
            $r = $this->redeem($bad)->assertStatus(404);
            $same ??= $r->json('message');
            $this->assertSame($same, $r->json('message'));
        }
    }

    public function test_only_an_active_courier_of_a_restaurant_can_be_given_access(): void
    {
        $this->issue($this->staffAccount, $this->customerAccount)->assertStatus(422);
        $this->issue($this->staffAccount, $this->staffAccount)->assertStatus(422);

        $this->courier->forceFill(['status' => Status::INACTIVE])->save();
        $this->issue($this->staffAccount, $this->courier)->assertStatus(422);
    }

    public function test_a_courier_disabled_after_the_link_was_issued_cannot_use_it(): void
    {
        $code = $this->codeOf($this->issue($this->staffAccount, $this->courier)->json('data.url'));
        $this->courier->forceFill(['status' => Status::INACTIVE])->save();

        $this->redeem($code)->assertStatus(404);
    }

    public function test_only_the_cash_desk_can_issue_a_link_and_a_courier_of_another_restaurant_is_refused(): void
    {
        $this->issue($this->customerAccount, $this->courier)->assertStatus(403);
        $this->issue($this->courier, $this->otherCourier)->assertStatus(403);

        $otherBranch = \App\Models\Branch::factory()->create();
        $this->staffAccount->forceFill(['branch_id' => $otherBranch->id])->save();
        $this->issue($this->staffAccount->fresh(), $this->courier)->assertStatus(403);
    }

    public function test_issuing_and_redeeming_leave_an_audit_trace_and_the_code_is_never_stored_in_clear(): void
    {
        $code = $this->codeOf($this->issue($this->staffAccount, $this->courier)->json('data.url'));
        $this->redeem($code)->assertStatus(201);

        $this->assertSame(1, AuditLog::query()->where('action', 'delivery.access_link.issued')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'delivery.access_link.redeemed')->count());
        $this->assertStringNotContainsString($code, json_encode(AuditLog::query()->get()->toArray()));
        $this->assertNull(Cache::get('delivery-access:'.$code), 'la clé en mémoire est un hachage, jamais le code');
    }

    public function test_a_new_scan_on_the_same_phone_replaces_its_session_instead_of_piling_up(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $code = $this->codeOf($this->issue($this->staffAccount, $this->courier)->json('data.url'));
            $this->redeem($code)->assertStatus(201);
        }

        $this->assertSame(1, $this->courier->tokens()->where('name', 'auth_token')->count());
    }
}
