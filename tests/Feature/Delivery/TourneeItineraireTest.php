<?php

namespace Tests\Feature\Delivery;

use App\Enums\OrderStatus;
use App\Models\DeliveryStop;
use App\Services\Delivery\DeliveryWaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Delivery\Concerns\HandoverFixtures;
use Tests\TestCase;

/**
 * [ITINÉRAIRE TOURNÉE 2026-12-01 · propriétaire] « S'il y a une seule livraison, juste la livraison à faire ; s'il y en a
 * plusieurs, un itinéraire qui choisit le meilleur ordre, sans allers-retours entre les clients. »
 *
 * @group delivery
 */
class TourneeItineraireTest extends TestCase
{
    use RefreshDatabase;
    use HandoverFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHandover();
        config(['delivery.routing.enabled' => false]);
    }

    protected function tearDown(): void
    {
        $this->tearDownHandover();
        parent::tearDown();
    }

    private function deliveryAt(float $lat, float $lng): DeliveryStop
    {
        $stop = $this->delivery();
        $stop->order->address->forceFill(['latitude' => (string) $lat, 'longitude' => (string) $lng])->save();

        return $stop->fresh();
    }

    private function runPayload(): array
    {
        return $this->actingAs($this->courier, 'sanctum')->withHeader('x-api-key', 'test-api-key')
            ->getJson('/api/frontend/delivery-run')->assertOk()->json('data');
    }

    public function test_a_single_delivery_opens_a_route_straight_to_that_customer(): void
    {
        $this->deliveryAt(50.43, 2.96);

        $url = $this->runPayload()[0]['itinerary_url'];

        $this->assertStringContainsString('destination=50.43,2.96', urldecode($url));
        $this->assertStringNotContainsString('waypoints', $url, 'Une seule livraison : aller direct, aucune étape.');
    }

    public function test_several_deliveries_open_one_route_with_the_stops_in_passing_order(): void
    {
        // Trois adresses alignées au nord du restaurant (50.4215667), créées dans le désordre.
        $far = $this->deliveryAt(50.46, 2.955);
        $near = $this->deliveryAt(50.43, 2.955);
        $middle = $this->deliveryAt(50.445, 2.955);
        app(DeliveryWaveService::class)->resequence($this->branch->id, $far->wave_at);

        $url = urldecode($this->runPayload()[0]['itinerary_url']);

        $this->assertStringContainsString('waypoints=50.43,2.955|50.445,2.955', $url);
        $this->assertStringContainsString('destination=50.46,2.955', $url);
        $this->assertSame([1, 2, 3], [
            (int) $near->fresh()->sequence, (int) $middle->fresh()->sequence, (int) $far->fresh()->sequence,
        ]);
    }

    /** Le « plus proche voisin » partait d'abord à l'ouest puis retraversait : l'ordre doit minimiser la tournée entière. */
    public function test_the_passing_order_minimises_the_whole_round_trip_not_the_next_hop(): void
    {
        // Géométrie calculée à part : le plus proche voisin donnait A, C, B (16,3 km) ; le meilleur ordre est C, A, B (14,1 km).
        $a = $this->deliveryAt(50.4376, 2.9799);
        $b = $this->deliveryAt(50.4516, 2.9269);
        $c = $this->deliveryAt(50.4066, 2.9849);
        app(DeliveryWaveService::class)->resequence($this->branch->id, $a->wave_at);

        $order = collect([$a, $b, $c])->map->fresh()->sortBy('sequence')->pluck('id')->values()->all();

        $this->assertSame([$c->id, $a->id, $b->id], $order);
    }

    public function test_delivered_and_cancelled_stops_leave_the_route(): void
    {
        $done = $this->deliveryAt(50.43, 2.955);
        $cancelled = $this->deliveryAt(50.445, 2.955);
        $this->deliveryAt(50.46, 2.955);
        $done->forceFill(['left_at' => now(), 'delivered_at' => now()])->save();
        $cancelled->order->forceFill(['status' => OrderStatus::CANCELED])->saveQuietly();

        $url = urldecode($this->runPayload()[0]['itinerary_url']);

        $this->assertStringContainsString('destination=50.46,2.955', $url);
        $this->assertStringNotContainsString('waypoints', $url);
    }

    public function test_the_qr_page_offers_the_whole_round_when_the_courier_carries_several(): void
    {
        $a = $this->deliveryAt(50.43, 2.955);
        $b = $this->deliveryAt(50.46, 2.955);
        // Les deux sont prises AVANT le départ : une tournée partie n'accepte plus de commande.
        $a = $this->departed($a);
        $this->departed($b);
        $token = $this->qrToken($a);
        $login = $this->handoverLogin('livreur.a@test.fr');

        $r = $this->withHeaders(['x-api-key' => 'test-api-key', 'Authorization' => 'Bearer ' . $login])
            ->postJson('/api/frontend/delivery-handover/resolve', ['token' => $token])->assertOk();

        $this->assertSame(2, $r->json('data.itinerary_stops') ?? $r->json('itinerary_stops'));
        $this->assertStringContainsString('waypoints', (string) ($r->json('data.itinerary_url') ?? $r->json('itinerary_url')));
    }

    /** [BOISSONS LIVREUR 2026-12-01] Les trois écrans portent les boissons de la commande, lues comme la cuisine les lit. */
    public function test_the_drinks_of_the_order_reach_the_courier_the_cash_desk_and_the_qr_page(): void
    {
        $stop = $this->deliveryAt(50.43, 2.955);
        $item = \App\Models\OrderItem::query()->forceCreate([
            'order_id' => $stop->order_id, 'branch_id' => $this->branch->id, 'quantity' => 2, 'price' => 3, 'total_price' => 6,
            'discount' => 0, 'tax_name' => 'TVA', 'tax_rate' => 10, 'tax_type' => 1, 'tax_amount' => 0.5,
            'item_variation_total' => 0, 'item_extra_total' => 0, 'item_variations' => '[]', 'item_extras' => '[]',
            'instruction' => "Sauce frites: Mayonnaise\nBOISSON: Hawaï 33cl", 'composition_snapshot' => ['addons' => []],
            'item_id' => \App\Models\Item::factory()->create(['name' => 'Menu (Frites + Boisson)'])->id,
        ]);

        $run = $this->runPayload()[0]['stops'][0]['drinks'];
        $this->assertSame([['qty' => 2, 'name' => 'Hawaï 33cl']], $run, 'écran du livreur');

        $this->staffAccount->givePermissionTo('pos');
        $board = $this->actingAs($this->staffAccount, 'sanctum')->withHeader('x-api-key', 'test-api-key')
            ->getJson('/api/admin/pos-delivery/board')->assertOk()->json('data.0.stops.0.drinks');
        $this->assertSame([['qty' => 2, 'name' => 'Hawaï 33cl']], $board, 'caisse');

        $this->departed($stop);
        $token = $this->qrToken($stop->fresh());
        $this->app['auth']->forgetGuards(); // les appels d'avant étaient faits « en tant que » la caisse : la page QR se lit avec le jeton du livreur
        $login = $this->handoverLogin('livreur.a@test.fr');
        $page = $this->withHeaders(['x-api-key' => 'test-api-key', 'Authorization' => 'Bearer ' . $login])
            ->postJson('/api/frontend/delivery-handover/resolve', ['token' => $token])->assertOk();
        $this->assertSame([['qty' => 2, 'name' => 'Hawaï 33cl']], $page->json('data.drinks'), 'page du QR');
    }
}
