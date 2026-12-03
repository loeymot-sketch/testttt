<?php

namespace Tests\Feature\Order;

use App\Models\Branch;
use App\Models\Order;
use App\Models\User;
use App\Services\Delivery\DeliveryDrinks;
use App\Services\Hardware\KitchenTicketSymbolicFormatter;
use App\Services\Orders\CustomerTicketCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * [NUMÉRO CLIENT 2026-12-02] Le client annonce « T-48213 » (téléphone, relevé bancaire, reçu) : la caisse doit retrouver la
 * commande dans l'historique. Et les consignes de santé (intolérance, cœliaque, gluten) ne sont jamais prises pour des canettes.
 */
class RechercheParTicketClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_ticket_se_relit_en_identifiant(): void
    {
        foreach ([1, 299, 300, 4242, 89999, 90001, 123456] as $id) {
            $this->assertContains($id, CustomerTicketCode::idsPourSaisie(CustomerTicketCode::forId($id), 200000), "id $id");
        }
        $this->assertContains(4242, CustomerTicketCode::idsPourSaisie(' t '.substr(CustomerTicketCode::forId(4242), 2), 5000));
        $this->assertNull(CustomerTicketCode::idsPourSaisie('0212262999', 5000), 'une série reste une recherche ordinaire');
        $this->assertNull(CustomerTicketCode::idsPourSaisie('A0063', 5000));
        $this->assertSame([], CustomerTicketCode::idsPourSaisie('T-00001', 5000));
    }

    public function test_l_historique_retrouve_la_commande_par_son_ticket(): void
    {
        $this->seedSpatieRoles();
        $this->seedMinimalSettings();
        $branche = Branch::factory()->create();
        $admin = User::factory()->create(['branch_id' => 0]);
        $admin->assignRole('Admin');
        $web = Order::factory()->create(['branch_id' => $branche->id, 'source_surface' => 'web']);
        $autre = Order::factory()->create(['branch_id' => $branche->id, 'source_surface' => 'web']);

        $r = $this->actingAs($admin, 'sanctum')->withHeader('x-api-key', config('app.api_key', env('MIX_API_KEY', 'test-api-key')))
            ->getJson('/api/admin/order-history?paginate=1&order_serial_no='.urlencode(CustomerTicketCode::forOrder($web)));

        $r->assertOk();
        $ids = array_column($r->json('data'), 'id');
        $this->assertSame([$web->id], $ids, 'seule la commande annoncée ; pas '.$autre->id);
    }

    public function test_intolerance_et_coeliaque_ne_sont_pas_des_canettes(): void
    {
        $f = new KitchenTicketSymbolicFormatter();
        foreach (['Boisson: Eau - intolérance gluten', 'Boisson: café, céliaque', 'Dessert: intolérant lactose, glace vanille', 'Boisson : maladie cœliaque, eau'] as $ligne) {
            $this->assertNull($f->boissonEcriteSeule($ligne), $ligne);
        }
        $this->assertSame('Coca-Cola 33cl', $f->boissonEcriteSeule('Boisson menu: Coca-Cola 33cl'));
    }

    public function test_la_liste_du_livreur_ignore_une_consigne_mais_garde_un_coca_sans_sucre(): void
    {
        $o = new Order();
        $a = (new \App\Models\OrderItem)->forceFill(['quantity' => 1, 'instruction' => "Boisson : pas de glaçons, allergie arachide\nBOISSON: Coca sans sucre 33cl", 'composition_snapshot' => ['addons' => []]]);
        $a->name = 'Cayenne';
        $o->setRelation('orderItems', collect([$a]));

        $this->assertSame([['qty' => 1, 'name' => 'Coca sans sucre 33cl']], array_values((new DeliveryDrinks())->forOrder($o)));
    }
}
