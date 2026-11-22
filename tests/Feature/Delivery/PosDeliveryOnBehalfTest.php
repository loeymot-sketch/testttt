<?php

namespace Tests\Feature\Delivery;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\Status;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DeliveryStop;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\User;
use App\Services\Delivery\DeliveryWaveService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] « Le livreur ne se connecte pas sur son interface » : une livraison à encaisser à la
 * porte est restée environ dix heures « en cours », la caisse refusant de la remettre. La caisse confirme désormais le départ et la
 * remise POUR le livreur, par la voie officielle du livreur (NF525, escrow à son nom), avec une trace de qui l'a fait.
 *
 * @group delivery
 */
class PosDeliveryOnBehalfTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;
    private User $courier;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seedSpatieRoles();
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Delivery Boy', 'guard_name' => 'sanctum']);
        $this->seedMinimalSettings();
        config(['app.api_key' => 'test-api-key']);
        Carbon::setTestNow(Carbon::parse('2026-10-20 19:02:00'));
        $this->branch = Branch::factory()->create(['latitude' => '50.4215667', 'longitude' => '2.9549060']);
        $this->courier = User::factory()->create(['branch_id' => $this->branch->id, 'status' => Status::ACTIVE, 'name' => 'Yanis Livreur']);
        $this->courier->assignRole('Delivery Boy');
        $this->cashier = User::factory()->create(['branch_id' => $this->branch->id, 'status' => Status::ACTIVE]);
        $this->cashier->assignRole('POS Operator');
        $this->cashier->givePermissionTo('pos');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pos(string $uri, array $data, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->cashier, 'sanctum')->withHeader('x-api-key', 'test-api-key')
            ->withHeader('X-Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/admin/pos-delivery/{$uri}", $data);
    }

    /** Livraison à payer à la porte en espèces, prête en cuisine. */
    private function delivery(array $over = []): DeliveryStop
    {
        $customer = User::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Karim Test', 'phone' => '0612345678']);
        $order = Order::factory()->create($over + [
            'branch_id' => $this->branch->id, 'user_id' => $customer->id,
            'order_type' => OrderType::DELIVERY, 'status' => OrderStatus::PREPARED,
            'payment_status' => PaymentStatus::UNPAID, 'payment_method' => PaymentGateway::CASH_ON_DELIVERY,
            'total' => 27.50, 'delivery_charge' => 3.90,
        ]);
        OrderAddress::query()->create([
            'order_id' => $order->id, 'user_id' => $customer->id, 'label' => 'x', 'address' => '10 Rue Test, Hénin-Beaumont',
            'latitude' => '50.43', 'longitude' => '2.96', 'city' => 'Hénin-Beaumont', 'postal_code' => '62110',
        ]);

        return app(DeliveryWaveService::class)->assign($order->fresh());
    }

    private function audits(): \Illuminate\Support\Collection
    {
        return AuditLog::query()->withoutGlobalScopes()->where('action', 'delivery.pos_on_behalf')->orderBy('id')->get();
    }

    public function test_la_caisse_confirme_le_depart_avec_le_livreur(): void
    {
        $stop = $this->delivery();
        $this->assertSame((int) $this->courier->id, (int) $stop->delivery_boy_id, 'prémisse : livreur unique désigné d\'office');

        $this->pos('stops/depart', ['stop_id' => $stop->id])->assertOk()->assertJsonPath('driver', 'Yanis Livreur');

        $order = Order::query()->withoutGlobalScopes()->find($stop->order_id);
        $this->assertSame(OrderStatus::OUT_FOR_DELIVERY, (int) $order->status);
        $this->assertNotNull($stop->fresh()->left_at);
        $this->assertSame(PaymentStatus::UNPAID, (int) $order->payment_status, 'rien n\'est encaissé au départ');

        $a = $this->audits();
        $this->assertCount(1, $a);
        $this->assertSame((int) $this->cashier->id, (int) $a[0]->user_id, 'la trace nomme le CAISSIER qui a confirmé');
        $payload = is_array($a[0]->payload) ? $a[0]->payload : json_decode((string) $a[0]->payload, true);
        $this->assertSame('depart', $payload['step']);
        $this->assertSame((int) $this->courier->id, $payload['driver_id']);
    }

    public function test_sans_livreur_designe_la_caisse_doit_le_choisir(): void
    {
        $stop = $this->delivery();
        $stop->forceFill(['delivery_boy_id' => null])->save();
        Order::query()->withoutGlobalScopes()->whereKey($stop->order_id)->update(['delivery_boy_id' => null]);

        $this->pos('stops/depart', ['stop_id' => $stop->id])->assertStatus(422)
            ->assertJsonPath('message', 'Choisissez le livreur qui part avec la commande.');
        $this->assertSame(OrderStatus::PREPARED, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->status);

        $this->pos('stops/depart', ['stop_id' => $stop->id, 'delivery_boy_id' => $this->courier->id])->assertOk();
        $this->assertSame((int) $this->courier->id, (int) $stop->fresh()->delivery_boy_id);
        $this->assertSame((int) $this->courier->id, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->delivery_boy_id);
    }

    public function test_un_compte_qui_n_est_pas_livreur_est_refuse(): void
    {
        $stop = $this->delivery();
        $this->pos('stops/depart', ['stop_id' => $stop->id, 'delivery_boy_id' => $this->cashier->id])->assertStatus(422)
            ->assertJsonPath('message', 'Ce compte n\'est pas un livreur actif.');
        $this->assertNull($stop->fresh()->left_at);
    }

    public function test_une_commande_encore_en_cuisine_ne_part_pas(): void
    {
        $stop = $this->delivery(['status' => OrderStatus::PREPARING]);

        $this->pos('stops/depart', ['stop_id' => $stop->id])->assertStatus(409);
        $this->pos('stops/deliver', ['stop_id' => $stop->id])->assertStatus(409);

        $this->assertSame(OrderStatus::PREPARING, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->status);
        $this->assertNull($stop->fresh()->left_at);
        $this->assertCount(0, $this->audits());
    }

    public function test_livree_depuis_la_caisse_encaisse_et_range_l_argent_au_nom_du_livreur(): void
    {
        $stop = $this->delivery();

        // Jamais partie à l'écran : la caisse fait partir PUIS remet, en un appui.
        $this->pos('stops/deliver', ['stop_id' => $stop->id])->assertOk()
            ->assertJsonPath('collect_method', 'cash')->assertJsonPath('collected', 27.5);

        $order = Order::query()->withoutGlobalScopes()->find($stop->order_id);
        $this->assertSame(OrderStatus::DELIVERED, (int) $order->status);
        $this->assertSame(PaymentStatus::PAID, (int) $order->payment_status);
        $this->assertNotNull($order->fiscal_sequence_no, 'vente scellée NF525 à la remise');
        $stop->refresh();
        $this->assertNotNull($stop->left_at);
        $this->assertNotNull($stop->delivered_at);
        $this->assertSame(2750, (int) $stop->amount_collected_cents);

        // L'argent est dans la poche du livreur : son service s'ouvre et porte le mouvement.
        $session = \App\Models\DeliveryBoyCashSession::query()->withoutGlobalScopes()->where('delivery_boy_id', $this->courier->id)->first();
        $this->assertNotNull($session, 'escrow attribué au livreur, pas au caissier');
        $this->assertSame(0, \App\Models\DeliveryBoyCashSession::query()->withoutGlobalScopes()->where('delivery_boy_id', $this->cashier->id)->count());

        $steps = $this->audits()->map(fn ($a) => (is_array($a->payload) ? $a->payload : json_decode((string) $a->payload, true))['step'])->all();
        $this->assertSame(['deliver'], $steps);
        $this->assertSame((int) $this->cashier->id, (int) $this->audits()[0]->user_id);
    }

    public function test_livree_en_plusieurs_moyens(): void
    {
        $stop = $this->delivery();
        $this->pos('stops/depart', ['stop_id' => $stop->id])->assertOk();

        $this->pos('stops/deliver', ['stop_id' => $stop->id, 'payments' => [
            ['mode' => 'card', 'amount' => 20.00], ['mode' => 'cash', 'amount' => 7.50],
        ]])->assertOk()->assertJsonPath('collect_method', 'split')->assertJsonPath('collected', 27.5);

        $this->assertSame(OrderStatus::DELIVERED, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->status);
    }

    public function test_des_moyens_faux_ne_font_rien_partir(): void
    {
        $stop = $this->delivery();

        $this->pos('stops/deliver', ['stop_id' => $stop->id, 'payments' => [['mode' => 'cash', 'amount' => 5.00]]])->assertStatus(422);

        $this->assertSame(OrderStatus::PREPARED, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->status);
        $this->assertNull($stop->fresh()->left_at, 'une saisie fausse ne fait pas partir la commande à moitié');
    }

    public function test_deja_payee_en_ligne_se_remet_sans_rien_encaisser(): void
    {
        $stop = $this->delivery(['payment_status' => PaymentStatus::PAID, 'payment_method' => PaymentGateway::CARD]);

        $this->pos('stops/deliver', ['stop_id' => $stop->id])->assertOk()->assertJsonPath('collected', 0);
        $this->assertSame(OrderStatus::DELIVERED, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->status);
    }

    public function test_une_commande_annulee_ni_ne_part_ni_ne_s_encaisse(): void
    {
        $stop = $this->delivery();
        Order::query()->withoutGlobalScopes()->whereKey($stop->order_id)->update(['status' => OrderStatus::CANCELED]);

        $this->pos('stops/deliver', ['stop_id' => $stop->id])->assertStatus(422);
        $this->assertNull($stop->fresh()->delivered_at);
    }

    public function test_deja_remise_est_refusee(): void
    {
        $stop = $this->delivery();
        $this->pos('stops/deliver', ['stop_id' => $stop->id])->assertOk();

        $this->pos('stops/deliver', ['stop_id' => $stop->id])->assertStatus(409);
        $this->assertCount(1, $this->audits());
    }

    public function test_sans_le_droit_caisse_ni_un_livreur_ne_peuvent_appeler(): void
    {
        $stop = $this->delivery();
        $nobody = User::factory()->create(['branch_id' => $this->branch->id]);

        $this->pos('stops/deliver', ['stop_id' => $stop->id], $nobody)->assertStatus(403);
        $this->pos('stops/depart', ['stop_id' => $stop->id], $this->courier)->assertStatus(403);
        $this->assertSame(OrderStatus::PREPARED, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->status);
    }

    /** [revue adverse P1] Partie par une autre voie (ancienne app livreur, statut admin) sans heure de départ sur l'arrêt. */
    public function test_deja_en_route_sans_depart_note_se_remet_quand_meme(): void
    {
        $stop = $this->delivery(['status' => OrderStatus::OUT_FOR_DELIVERY]);
        $this->assertNull($stop->left_at);

        $this->pos('stops/deliver', ['stop_id' => $stop->id])->assertOk();

        $this->assertSame(OrderStatus::DELIVERED, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->status);
        $this->assertNotNull($stop->fresh()->left_at);
        $this->pos('stops/depart', ['stop_id' => $this->delivery(['status' => OrderStatus::OUT_FOR_DELIVERY])->id])->assertStatus(409);
    }

    /** [revue adverse P2-1] Même fenêtre que l'écran du livreur : la tournée de demain ne part pas ce soir. */
    public function test_la_tournee_de_demain_ne_part_pas_ce_soir(): void
    {
        $stop = $this->delivery();
        $stop->forceFill(['wave_at' => Carbon::now()->addDay()->setTime(19, 30)])->save();

        $this->pos('stops/depart', ['stop_id' => $stop->id])->assertStatus(422);
        $this->pos('stops/deliver', ['stop_id' => $stop->id])->assertStatus(422);
        $this->assertNull($stop->fresh()->left_at);
        $this->assertSame(OrderStatus::PREPARED, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->status);
    }

    /** [revue adverse P2-2] Le journal fiscal (ajout seul, chaîné) reçoit les moyens VÉRIFIÉS, jamais la saisie brute. */
    public function test_le_journal_ne_recoit_que_les_moyens_verifies(): void
    {
        $stop = $this->delivery();
        $this->pos('stops/deliver', ['stop_id' => $stop->id, 'payments' => [['mode' => 'cash', 'amount' => 27.5, 'x' => 'texte libre injecté']]])->assertOk();

        $brut = (string) json_encode($this->audits()->last()->payload);
        $this->assertStringNotContainsString('texte libre', $brut);
        $payload = is_array($this->audits()->last()->payload) ? $this->audits()->last()->payload : json_decode((string) $this->audits()->last()->payload, true);
        $this->assertSame([['mode' => 'cash', 'cents' => 2750]], $payload['tranches']);
    }

    /** [revue adverse P2-3] Une requête refusée ne réattribue pas la livraison. */
    public function test_une_requete_refusee_ne_change_pas_le_livreur(): void
    {
        $autre = User::factory()->create(['branch_id' => $this->branch->id, 'status' => Status::ACTIVE]);
        $autre->assignRole('Delivery Boy');
        $stop = $this->delivery();
        // Deux livreurs actifs : personne n'est désigné d'office (règle du 2026-10-20). Prémisse : le premier est désigné.
        $stop->forceFill(['delivery_boy_id' => $this->courier->id])->save();
        Order::query()->withoutGlobalScopes()->whereKey($stop->order_id)->update(['delivery_boy_id' => $this->courier->id]);

        $this->pos('stops/deliver', ['stop_id' => $stop->id, 'delivery_boy_id' => $autre->id,
            'payments' => [['mode' => 'cash', 'amount' => 1.00]]])->assertStatus(422);

        $this->assertSame((int) $this->courier->id, (int) $stop->fresh()->delivery_boy_id);
        $this->assertSame((int) $this->courier->id, (int) Order::query()->withoutGlobalScopes()->find($stop->order_id)->delivery_boy_id);
    }

    public function test_la_planche_donne_l_etat_et_le_livreur_de_chaque_arret(): void
    {
        $stop = $this->delivery(['status' => OrderStatus::PREPARING, 'queue_number' => 'L012']);

        $s = $this->actingAs($this->cashier, 'sanctum')->withHeader('x-api-key', 'test-api-key')
            ->getJson('/api/admin/pos-delivery/board')->assertOk()->json('data.0.stops.0');

        $this->assertSame($stop->id, $s['id']);
        $this->assertSame(OrderStatus::PREPARING, $s['order_status']);
        $this->assertSame((int) $this->courier->id, $s['delivery_boy_id']);
        $this->assertSame('Yanis Livreur', $s['courier']);
        $this->assertEquals(27.5, $s['total']);
        $this->assertSame('L012', $s['queue_number']);
    }
}
