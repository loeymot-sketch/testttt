<?php

namespace Tests\Feature\Hardware;

use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Hardware\OrderReceiptEscPosRenderer;
use App\Services\Orders\CustomerTicketCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * [2026-12-02 · propriétaire] Ticket cuisine des commandes site / téléphone / caisse / borne :
 *   · boissons et desserts TOUT EN BAS, cumulés (comme sur les tickets Uber) ;
 *   · un trait entre deux produits (« pas comme un paragraphe ») ;
 *   · produit écrit plus grand (hauteur ×3) ;
 *   · « PAYÉ » ou « NON PAYÉ » dit en tête ;
 *   · numéros de file à partir de 63 ; le client en ligne a un numéro de TICKET qui ne se suit pas.
 */
class KitchenTicketLisibilite20261202Test extends TestCase
{
    use RefreshDatabase;

    private function commande(array $lignes, array $extra = []): Order
    {
        $branch = (new Branch)->forceFill(['name' => 'Le Cayenne', 'address' => '437 Rue Élie Gruyelle', 'phone' => '+33365678291']);
        $items = collect();
        foreach ($lignes as $l) {
            $oi = (new OrderItem)->forceFill([
                'quantity' => $l['quantity'] ?? 1, 'total_price' => 8.9,
                'composition_snapshot' => $l['snapshot'] ?? ['lines' => [], 'extras' => [], 'addons' => []],
                'instruction' => $l['instruction'] ?? '',
            ]);
            $oi->name = $l['name'];
            $items->push($oi);
        }
        $order = (new Order)->forceFill(array_merge([
            'order_serial_no' => '0212262999', 'queue_number' => 'A0063', 'order_type' => OrderType::TAKEAWAY,
            'subtotal' => 20, 'total' => 20, 'order_datetime' => '2026-12-02 19:30:00',
            'source_surface' => 'phone', 'payment_status' => PaymentStatus::PENDING_COUNTER,
        ], $extra));
        $order->setRelation('orderItems', $items);
        $order->setRelation('branch', $branch);

        return $order;
    }

    private function octets(Order $o): string
    {
        return app(OrderReceiptEscPosRenderer::class)->renderKitchenTicket($o);
    }

    private function texte(Order $o): string
    {
        $t = preg_replace('/\x1D!.|\x1DB.|\x1B[aEtd!].|\x1B@|\x1DV../s', '', $this->octets($o));

        return (string) iconv('CP858', 'UTF-8//IGNORE', (string) $t);
    }

    private function menuAvecBoisson(string $boisson): array
    {
        return ['lines' => [], 'extras' => [], 'addons' => [
            ['role' => 'menu_boisson', 'addon_id' => 1, 'quantity' => 1, 'addon_name' => $boisson],
        ]];
    }

    public function test_boissons_et_desserts_tout_en_bas_et_cumules_pour_une_commande_par_telephone(): void
    {
        $t = $this->texte($this->commande([
            ['name' => 'Cayenne', 'quantity' => 2, 'snapshot' => $this->menuAvecBoisson('Coca-Cola 33cl')],
            ['name' => 'Tacos L', 'snapshot' => $this->menuAvecBoisson('Coca-Cola 33cl'), 'instruction' => "BOISSON: Fanta 33cl\nSans oignon"],
            ['name' => 'Tiramisu'],
        ]));

        $bas = strpos($t, 'BOISSONS / DESSERTS');
        $this->assertNotFalse($bas);
        $haut = substr($t, 0, $bas);
        $enBas = substr($t, $bas);
        $this->assertStringNotContainsString('Coca-Cola', $haut, 'aucune boisson sous les produits');
        $this->assertStringNotContainsString('Fanta', $haut, 'la ligne « BOISSON: » de la caisse descend aussi');
        $this->assertStringContainsString('3 Coca-Cola 33cl', $enBas, '2 Cayenne + 1 Tacos = 3 Coca');
        $this->assertStringContainsString('1 Fanta 33cl', $enBas);
        $this->assertStringContainsString('Tiramisu', $enBas, 'un dessert commandé seul descend, écrit en entier');
        $this->assertStringContainsString('Sans oignon', $haut, 'la vraie note du client reste sous son produit');
    }

    /** [test-e2e] Forme exacte envoyée par le SITE et l'application : « Boisson menu: X » + note entre crochets. */
    public function test_la_boisson_d_un_menu_commande_sur_le_site_descend_aussi(): void
    {
        $o = $this->commande([[
            'name' => 'Cayenne', 'quantity' => 2, 'instruction' => "Boisson menu: Fanta Orange 33cl\n[Note : Sans oignon]",
            'snapshot' => ['lines' => [], 'extras' => [], 'addons' => [['role' => 'menu_full', 'addon_id' => 25, 'quantity' => 1, 'addon_name' => 'Menu (Frites + Boisson)']]],
        ]], ['source_surface' => 'web']);
        $t = $this->texte($o);
        $bas = strpos($t, 'BOISSONS / DESSERTS');
        $this->assertNotFalse($bas, $t);
        $this->assertStringNotContainsString('Fanta', substr($t, 0, $bas));
        $this->assertStringContainsString('2 Fanta Orange 33cl', substr($t, $bas));
        $this->assertStringContainsString('Sans oignon', substr($t, 0, $bas), 'la note du client reste sous son produit');

        $livreur = (new \App\Services\Delivery\DeliveryDrinks())->forOrder($o);
        $this->assertSame([['qty' => 2, 'name' => 'Fanta Orange 33cl']], array_values($livreur), 'le livreur voit aussi la boisson');
    }

    /** [relecture adverse] Sécurité alimentaire et comptes : une consigne ne descend pas, deux canettes identiques = 2. */
    public function test_une_consigne_allergie_reste_sous_le_produit_et_deux_canettes_identiques_font_deux(): void
    {
        $t = $this->texte($this->commande([[
            'name' => 'Cayenne', 'instruction' => 'Boisson : pas de glaçons, allergie arachide',
            'snapshot' => ['lines' => [], 'extras' => [], 'addons' => [
                ['role' => 'drink', 'quantity' => 1, 'addon_name' => 'Coca-Cola 33cl'],
                ['role' => 'drink', 'quantity' => 1, 'addon_name' => 'Coca-Cola 33cl'],
            ]],
        ]]));
        $bas = (int) strpos($t, 'BOISSONS / DESSERTS');
        $this->assertStringContainsString('allergie arachide', preg_replace('/\s+/u', ' ', substr($t, 0, $bas)), 'la consigne reste sous son produit');
        $this->assertStringContainsString('2 Coca-Cola 33cl', substr($t, $bas));
    }

    public function test_un_dessert_a_choix_garde_son_parfum(): void
    {
        $t = $this->texte($this->commande([['name' => 'Glace', 'snapshot' => ['lines' => [['attribute_name' => 'Parfum', 'variation_name' => 'Vanille']], 'extras' => [], 'addons' => []]]]));
        $this->assertStringContainsString('Glace (Vanille)', $t);
    }

    public function test_une_commande_remboursee_n_est_jamais_annoncee_non_payee(): void
    {
        $t = $this->texte($this->commande([['name' => 'Cayenne']], ['payment_status' => PaymentStatus::REFUNDED]));
        $this->assertStringNotContainsString('PAYÉ', $t);
    }

    public function test_le_recu_du_client_en_ligne_porte_son_ticket(): void
    {
        $o = $this->commande([['name' => 'Cayenne']], ['source_surface' => 'web']);
        $o->id = 777;
        $recu = app(OrderReceiptEscPosRenderer::class)->renderClientTicket($o);
        $this->assertStringContainsString('Votre ticket', $recu);
        $this->assertStringContainsString(CustomerTicketCode::forId(777), $recu);
        $this->assertStringNotContainsString('A0063', $recu, 'le client en ligne ne voit pas notre numéro de file');
        $this->assertStringContainsString('0212262999', $recu, 'la série du document reste imprimée');

        $borne = app(OrderReceiptEscPosRenderer::class)->renderClientTicket($this->commande([['name' => 'Cayenne']], ['source_surface' => 'kiosk']));
        $this->assertStringContainsString('A0063', $borne, 'à la borne, le client est appelé par son numéro');
        $this->assertStringNotContainsString('Votre ticket', $borne);
    }

    public function test_un_trait_separe_les_produits_et_le_produit_est_ecrit_en_hauteur_triple(): void
    {
        $o = $this->commande([['name' => 'Cayenne'], ['name' => 'Tacos L']]);
        $t = $this->texte($o);
        $apresEnTete = substr($t, (int) strrpos(substr($t, 0, (int) strpos($t, 'CAY')), '='));
        $entreDeux = substr($t, (int) strpos($t, 'CAY'), (int) strpos($t, 'Tacos') - (int) strpos($t, 'CAY'));
        $this->assertNotSame('', $apresEnTete);
        $this->assertStringContainsString('----------', $entreDeux, 'un trait entre deux produits');
        // GS ! 0x12 = largeur ×2, hauteur ×3 (avant : 0x11 = ×2/×2).
        $this->assertStringContainsString("\x1D!\x12", $this->octets($o));
    }

    public function test_paye_ou_non_paye_est_dit_en_tete(): void
    {
        $impaye = $this->texte($this->commande([['name' => 'Cayenne']]));
        $this->assertStringContainsString('** NON PAYÉ **', $impaye);

        $paye = $this->texte($this->commande([['name' => 'Cayenne']], ['payment_status' => PaymentStatus::PAID]));
        $this->assertStringContainsString('PAYÉ', $paye);
        $this->assertStringNotContainsString('NON PAYÉ', $paye);
    }

    public function test_les_numeros_de_file_partent_de_63(): void
    {
        $this->assertSame(63, (int) config('kiosk.queue_start_number'));
        $branch = Branch::factory()->create();
        $this->assertSame('A0063', app(\App\Services\Orders\QueueNumberAllocator::class)->allocate($branch->id, '2026-12-03'));
        $this->assertSame('A0064', app(\App\Services\Orders\QueueNumberAllocator::class)->allocate($branch->id, '2026-12-03'));
    }

    public function test_le_numero_de_ticket_du_client_en_ligne_ne_se_suit_pas_et_ne_se_repete_pas(): void
    {
        $codes = array_map(static fn (int $id) => CustomerTicketCode::forId($id), range(2900, 3900));
        $this->assertCount(1001, array_unique($codes), 'aucun doublon sur 1001 commandes consécutives');
        foreach ($codes as $c) {
            $this->assertMatchesRegularExpression('/^T-\d{5}$/', $c);
        }
        $ecarts = [];
        for ($i = 1; $i < 40; $i++) {
            $ecarts[] = (int) substr($codes[$i], 2) - (int) substr($codes[$i - 1], 2);
        }
        $this->assertGreaterThan(30, count(array_unique($ecarts)), 'deux commandes qui se suivent ne donnent pas un écart régulier');
        $this->assertSame(CustomerTicketCode::forId(2961), CustomerTicketCode::forId(2961), 'stable');

        $this->assertNull(CustomerTicketCode::forOrder((object) ['id' => 5, 'source_surface' => 'kiosk']), 'à la borne, le client est appelé par son numéro');
        $this->assertNull(CustomerTicketCode::forOrder((object) ['id' => 5, 'source_surface' => 'phone']));
        $this->assertSame(CustomerTicketCode::forId(5), CustomerTicketCode::forOrder((object) ['id' => 5, 'source_surface' => 'web']));
    }

    public function test_le_ticket_cuisine_d_une_commande_du_site_porte_le_ticket_client(): void
    {
        $o = $this->commande([['name' => 'Cayenne']], ['source_surface' => 'web']);
        $o->id = 4242;
        $this->assertStringContainsString('Ticket client : '.CustomerTicketCode::forId(4242), $this->texte($o));
    }
}
