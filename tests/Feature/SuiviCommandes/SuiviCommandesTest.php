<?php

namespace Tests\Feature\SuiviCommandes;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Models\Branch;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusTransition;
use App\Models\User;
use App\Services\Admin\SuiviCommandesCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * [SUIVI COMMANDES 2026-12-18] L'espace du patron : toutes les commandes, même annulées ou supprimées.
 */
class SuiviCommandesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branche;
    private ?string $jeton = null;
    private const CODE_TEST = '7391'; // code d'essai : le vrai code n'apparaît jamais dans le dépôt
    private const JOUR = '2026-12-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSpatieRoles();
        $this->seedMinimalSettings();
        config(['app.api_key' => '123456']);
        $this->branche = Branch::factory()->create();
        app(SuiviCommandesCode::class)->changer(self::CODE_TEST);
    }

    private function patron(): User
    {
        $u = User::factory()->create(['branch_id' => $this->branche->id]);
        $u->givePermissionTo('settings');
        Sanctum::actingAs($u, ['*']);
        $this->jeton = $this->withHeader('x-api-key', '123456')
            ->postJson('/api/admin/suivi-commandes/deverrouiller', ['pin' => self::CODE_TEST])
            ->assertOk()->json('jeton');

        return $u;
    }

    private function lire(string $query = '', ?string $jeton = null)
    {
        $h = $this->withHeader('x-api-key', '123456');
        $jeton ??= $this->jeton;
        if ($jeton !== null) {
            $h = $h->withHeader('X-Suivi-Token', $jeton);
        }

        return $h->getJson('/api/admin/suivi-commandes' . $query);
    }

    private function commande(array $attrs = []): Order
    {
        return Order::factory()->create(array_merge([
            'branch_id'      => $this->branche->id,
            'user_id'        => User::factory()->create(['branch_id' => $this->branche->id])->id,
            'order_type'     => OrderType::POS,
            'payment_status' => PaymentStatus::PAID,
            'status'         => OrderStatus::PENDING,
            'business_date'  => self::JOUR,
            'subtotal'       => 10, 'total' => 10, 'discount' => 0,
        ], $attrs));
    }

    private function ligne(Order $o, string $nom, float $total, array $snapshot = []): OrderItem
    {
        $item = Item::factory()->create(['name' => $nom]);
        $l = new OrderItem();
        $l->forceFill([
            'order_id' => $o->id, 'branch_id' => $o->branch_id, 'item_id' => $item->id,
            'quantity' => 1, 'discount' => 0, 'price' => $total, 'total_price' => $total,
            'composition_snapshot' => $snapshot === [] ? null : json_encode($snapshot),
        ])->save();

        return $l;
    }

    public function test_un_compte_de_caisse_ne_peut_pas_lire_l_espace_du_patron(): void
    {
        $caissier = User::factory()->create(['branch_id' => $this->branche->id]);
        $caissier->assignRole('POS Operator');
        Sanctum::actingAs($caissier, ['*']);

        $this->lire()->assertStatus(403);
    }

    public function test_aucune_route_d_ecriture_n_existe(): void
    {
        $this->patron();
        $o = $this->commande();
        foreach (['post', 'put', 'patch', 'delete'] as $verbe) {
            $this->withHeader('x-api-key', '123456')->json($verbe, '/api/admin/suivi-commandes')->assertStatus(405);
        }
        $this->assertSame(1, Order::count());
        $this->assertSame((int) OrderStatus::PENDING, (int) $o->fresh()->status);
    }

    public function test_le_contenu_des_commandes_taille_et_supplement_compris(): void
    {
        $this->patron();
        $o = $this->commande(['status' => OrderStatus::PREPARING, 'total' => 12.5]);
        $this->ligne($o, 'Tacos XL', 12.5, [
            'lines'  => [['attribute_name' => 'Taille', 'variation_name' => 'Grande']],
            'extras' => [['name' => 'Fromage en plus']],
        ]);

        $r = $this->lire('?date=' . self::JOUR)->assertOk();

        $c = $r->json('commandes.0');
        $this->assertSame('En préparation', $c['statut']);
        $this->assertSame('en_cours', $c['groupe']);
        $this->assertEquals(12.5, $c['total']);
        $this->assertSame('Tacos XL', $c['lignes'][0]['nom']);
        $this->assertSame([['label' => 'Taille', 'value' => 'Grande']], $c['lignes'][0]['options']);
        $this->assertSame([['name' => 'Fromage en plus']], $c['lignes'][0]['supplements']);
    }

    public function test_une_commande_annulee_reste_visible_avec_sa_valeur_sans_entrer_dans_le_chiffre_du_jour(): void
    {
        $patron = $this->patron();
        $ok = $this->commande(['status' => OrderStatus::DELIVERED, 'total' => 20]);
        $this->ligne($ok, 'Burger', 20);
        $ko = $this->commande(['status' => OrderStatus::CANCELED, 'total' => 8]);
        $this->ligne($ko, 'Bol Riz', 8);
        OrderStatusTransition::create([
            'order_id' => $ko->id, 'order_type' => Order::class, 'from_status' => OrderStatus::ACCEPT,
            'to_status' => OrderStatus::CANCELED, 'actor_id' => $patron->id, 'actor_type' => 'user',
            'reason' => 'customer_request', 'occurred_at' => now(),
        ]);

        $r = $this->lire('?date=' . self::JOUR)->assertOk();

        $this->assertEquals(['nombre' => 1, 'total' => 20.0], $r->json('resume.valides'));
        $this->assertEquals(['nombre' => 1, 'total' => 8.0], $r->json('resume.annulees'));

        $annulee = $this->lire('?date=' . self::JOUR . '&vue=annulees')->assertOk();
        $this->assertCount(1, $annulee->json('commandes'));
        $this->assertSame('Annulée', $annulee->json('commandes.0.statut'));
        $this->assertEquals(8.0, $annulee->json('commandes.0.total'));
        $this->assertSame('Bol Riz', $annulee->json('commandes.0.lignes.0.nom'));
        $this->assertSame('Demande du client', $annulee->json('commandes.0.annulation.raison'));
        $this->assertSame($patron->name, $annulee->json('commandes.0.annulation.par'));
    }

    public function test_une_commande_supprimee_reste_visible_avec_ses_lignes(): void
    {
        $this->patron();
        $o = $this->commande(['status' => OrderStatus::ACCEPT, 'total' => 15]);
        $l = $this->ligne($o, 'Sandwich Poulet', 15);
        $l->delete();
        $o->delete(); // ce que fait OrderService::destroy : suppression douce de la commande ET des lignes

        $r = $this->lire('?date=' . self::JOUR . '&vue=annulees')->assertOk();

        $this->assertCount(1, $r->json('commandes'));
        $this->assertSame('Supprimée', $r->json('commandes.0.statut'));
        $this->assertSame('Sandwich Poulet', $r->json('commandes.0.lignes.0.nom'));
        $this->assertTrue($r->json('commandes.0.lignes.0.supprimee'));
        $this->assertEquals(['nombre' => 1, 'total' => 15.0], $r->json('resume.annulees'));
        $this->assertEquals(['nombre' => 0, 'total' => 0.0], $r->json('resume.valides'));
        // et elle ne compte pas parmi les commandes « en cours »
        $this->assertSame(0, $r->json('resume.en_cours.nombre'));
    }

    public function test_en_cours_ignore_la_date_et_montre_une_commande_restee_ouverte_depuis_la_veille(): void
    {
        $this->patron();
        $this->commande(['status' => OrderStatus::PENDING, 'business_date' => '2026-12-01', 'total' => 9]);
        $this->commande(['status' => OrderStatus::DELIVERED, 'business_date' => self::JOUR]);

        $r = $this->lire('?date=' . self::JOUR . '&vue=en_cours')->assertOk();

        $this->assertCount(1, $r->json('commandes'));
        $this->assertSame('2026-12-01', $r->json('commandes.0.jour'));
    }

    public function test_jour_par_jour_et_recherche(): void
    {
        $this->patron();
        $this->commande(['status' => OrderStatus::DELIVERED, 'total' => 30, 'business_date' => self::JOUR, 'order_serial_no' => 'AAA-1']);
        $this->commande(['status' => OrderStatus::DELIVERED, 'total' => 12, 'business_date' => '2026-12-09', 'order_serial_no' => 'BBB-2']);
        $this->commande(['status' => OrderStatus::REJECTED, 'total' => 5, 'business_date' => '2026-12-09']);

        $r = $this->lire('?date=' . self::JOUR)->assertOk();
        $jours = collect($r->json('jours'))->keyBy('date');

        $this->assertCount(14, $r->json('jours'));
        $this->assertEquals(30.0, $jours[self::JOUR]['total_valides']);
        $this->assertEquals(12.0, $jours['2026-12-09']['total_valides']);
        $this->assertEquals(5.0, $jours['2026-12-09']['total_annulees']);

        $q = $this->lire('?date=' . self::JOUR . '&q=AAA')->assertOk();
        $this->assertCount(1, $q->json('commandes'));
    }

    public function test_parametres_invalides_refuses(): void
    {
        $this->patron();
        $this->lire('?date=pas-une-date')->assertStatus(422);
        $this->lire('?vue=nimporte')->assertStatus(422);
    }

    private function pin(string $code)
    {
        return $this->withHeader('x-api-key', '123456')->postJson('/api/admin/suivi-commandes/deverrouiller', ['pin' => $code]);
    }

    private function patronSansCode(): User
    {
        $u = User::factory()->create(['branch_id' => $this->branche->id]);
        $u->givePermissionTo('settings');
        Sanctum::actingAs($u, ['*']);

        return $u;
    }

    public function test_sans_le_code_aucun_chiffre_n_est_rendu(): void
    {
        $this->patronSansCode();
        $o = $this->commande(['status' => OrderStatus::DELIVERED, 'total' => 77]);
        $this->ligne($o, 'Burger', 77);

        $r = $this->lire('?date=' . self::JOUR, 'pas-de-jeton');
        $r->assertStatus(423);
        $this->assertTrue($r->json('verrouille'));
        $this->assertStringNotContainsString('77', $r->getContent());

        $this->lire('?date=' . self::JOUR, null)->assertStatus(423);
        $this->withHeader('x-api-key', '123456')->getJson('/api/admin/suivi-commandes/journal')->assertStatus(423);
    }

    public function test_mauvais_code_refuse_et_compte_les_essais_puis_bloque(): void
    {
        $this->patronSansCode();

        $this->pin('0000')->assertStatus(422)->assertJsonPath('restants', 4);
        $this->pin('1111')->assertStatus(422)->assertJsonPath('restants', 3);
        $this->pin('2222')->assertStatus(422);
        $this->pin('3333')->assertStatus(422);
        $this->pin('4444')->assertStatus(429)->assertJsonPath('bloque', true);

        // bloqué : même le bon code est refusé pendant le blocage
        $this->pin(self::CODE_TEST)->assertStatus(429);
    }

    public function test_le_bon_code_donne_un_jeton_et_le_verrouillage_le_retire(): void
    {
        $this->patronSansCode();
        $jeton = $this->pin(self::CODE_TEST)->assertOk()->json('jeton');
        $this->assertGreaterThanOrEqual(40, strlen($jeton));

        $this->lire('?date=' . self::JOUR, $jeton)->assertOk();

        $this->withHeader('x-api-key', '123456')->withHeader('X-Suivi-Token', $jeton)
            ->postJson('/api/admin/suivi-commandes/verrouiller')->assertOk();
        $this->lire('?date=' . self::JOUR, $jeton)->assertStatus(423);
    }

    public function test_un_jeton_ne_sert_qu_au_compte_qui_a_saisi_le_code(): void
    {
        $this->patronSansCode();
        $jeton = $this->pin(self::CODE_TEST)->assertOk()->json('jeton');

        $autre = User::factory()->create(['branch_id' => $this->branche->id]);
        $autre->givePermissionTo('settings');
        Sanctum::actingAs($autre, ['*']);

        $this->lire('?date=' . self::JOUR, $jeton)->assertStatus(423);
    }

    public function test_un_compte_de_caisse_est_refuse_meme_avec_le_bon_code(): void
    {
        $caissier = User::factory()->create(['branch_id' => $this->branche->id]);
        $caissier->assignRole('POS Operator');
        Sanctum::actingAs($caissier, ['*']);

        $this->pin(self::CODE_TEST)->assertStatus(403);
    }

    public function test_le_code_n_est_pas_stocke_en_clair(): void
    {
        $hash = (string) \Illuminate\Support\Facades\DB::table('suivi_commandes_pin')->value('pin_hash');
        $this->assertStringStartsWith('$2y$', $hash);
        $this->assertStringNotContainsString(self::CODE_TEST, $hash);
    }

    public function test_sans_code_pose_l_espace_reste_ferme_a_tous(): void
    {
        \Illuminate\Support\Facades\DB::table('suivi_commandes_pin')->delete();
        $this->patronSansCode();

        $this->pin('6048')->assertStatus(409)->assertJsonPath('sans_code', true);
        $this->pin(self::CODE_TEST)->assertStatus(409);
        $this->lire('?date=' . self::JOUR, 'x')->assertStatus(423);
    }

    public function test_aucun_code_n_est_ecrit_dans_le_depot(): void
    {
        $mig = (string) file_get_contents(base_path('database/migrations/2026_12_18_100000_create_suivi_commandes_pin_table.php'));
        $this->assertDoesNotMatchRegularExpression('/\$2y\$\d\d\$/', $mig, 'une empreinte de code ne doit pas être dans le dépôt');
        $this->assertStringNotContainsString('insert(', $mig);
    }

    public function test_la_commande_pose_le_code_depuis_l_entree_standard(): void
    {
        \Illuminate\Support\Facades\DB::table('suivi_commandes_pin')->delete();
        $service = app(SuiviCommandesCode::class);
        $this->assertFalse($service->deverrouiller(1, '4826')['ok']);
        $service->changer('4826');
        $this->assertTrue($service->deverrouiller(1, '4826')['ok']);
    }

    public function test_chiffre_d_affaires_jour_semaine_mois(): void
    {
        $this->patron();
        // JOUR = jeudi 2026-12-10 ; lundi de la semaine = 2026-12-07 ; début de mois = 2026-12-01
        $this->commande(['status' => OrderStatus::DELIVERED, 'total' => 30, 'business_date' => '2026-12-10']);
        $this->commande(['status' => OrderStatus::DELIVERED, 'total' => 20, 'business_date' => '2026-12-08']);
        $this->commande(['status' => OrderStatus::DELIVERED, 'total' => 10, 'business_date' => '2026-12-02']);
        $this->commande(['status' => OrderStatus::CANCELED, 'total' => 6, 'business_date' => '2026-12-09']);
        $this->commande(['status' => OrderStatus::DELIVERED, 'total' => 999, 'business_date' => '2026-11-30']); // hors mois

        $p = $this->lire('?date=' . self::JOUR)->assertOk()->json('periodes');

        $this->assertEquals(30, $p['jour']['ca']);
        $this->assertEquals(50, $p['semaine']['ca']);
        $this->assertEquals(60, $p['mois']['ca']);
        $this->assertEquals(6, $p['semaine']['annule']);
        $this->assertEquals(56, $p['semaine']['total']);   // CA + annulé
        $this->assertEquals(66, $p['mois']['total']);
        $this->assertSame(3, $p['mois']['nb_valides']);
    }

    private function journalLigne(int $orderId, string $entity, string $event, array $snapshot, int $rowId = 1): void
    {
        \Illuminate\Support\Facades\DB::table('order_journal')->insert([
            'order_id' => $orderId, 'branch_id' => $this->branche->id, 'entity' => $entity, 'row_id' => $rowId,
            'event' => $event, 'snapshot' => json_encode($snapshot), 'recorded_at' => now(),
        ]);
    }

    public function test_le_journal_montre_une_commande_effacee_de_la_base_avec_son_contenu(): void
    {
        $this->patron();
        $it = Item::factory()->create(['name' => 'Tacos Fantôme']);
        // commande 9999 : n'existe plus dans `orders`, seul le journal en garde la trace
        $this->journalLigne(9999, 'order', 'insert', ['id' => 9999, 'order_serial_no' => 'FANT-1', 'status' => 4, 'total' => 42.5, 'business_date' => self::JOUR]);
        $this->journalLigne(9999, 'line', 'insert', ['id' => 5, 'order_id' => 9999, 'item_id' => $it->id, 'quantity' => 2, 'price' => 21.25, 'total_price' => 42.5,
            'composition_snapshot' => json_encode(['lines' => [['attribute_name' => 'Taille', 'variation_name' => 'XL']], 'extras' => [['name' => 'Bacon']]])], 5);
        $this->journalLigne(9999, 'line', 'delete', ['id' => 5, 'order_id' => 9999, 'item_id' => $it->id, 'quantity' => 2, 'price' => 21.25, 'total_price' => 42.5,
            'composition_snapshot' => json_encode(['lines' => [['attribute_name' => 'Taille', 'variation_name' => 'XL']], 'extras' => [['name' => 'Bacon']]])], 5);
        $this->journalLigne(9999, 'order', 'delete', ['id' => 9999, 'order_serial_no' => 'FANT-1', 'status' => 16, 'total' => 42.5, 'business_date' => self::JOUR]);

        $r = $this->withHeader('x-api-key', '123456')->withHeader('X-Suivi-Token', $this->jeton)
            ->getJson('/api/admin/suivi-commandes/journal')->assertOk();

        $this->assertSame(4, $r->json('total'));
        $d = $r->json('disparues.0');
        $this->assertSame('FANT-1', $d['numero']);
        $this->assertSame('Annulée', $d['statut']);
        $this->assertEquals(42.5, $d['total']);
        $this->assertCount(1, $d['lignes']);            // une seule ligne : la dernière photo de chaque ligne
        $this->assertSame('Tacos Fantôme', $d['lignes'][0]['nom']);
        $this->assertSame([['label' => 'Taille', 'value' => 'XL']], $d['lignes'][0]['options']);
        $this->assertSame([['name' => 'Bacon']], $d['lignes'][0]['supplements']);
        $this->assertNotEmpty($r->json('recents'));
    }

    public function test_le_journal_signale_une_commande_sans_entree(): void
    {
        $this->patron();
        $a = $this->commande(['status' => OrderStatus::DELIVERED]);
        $this->journalLigne($a->id, 'order', 'insert', ['id' => $a->id, 'order_serial_no' => $a->order_serial_no, 'status' => 4, 'total' => 10]);
        \Illuminate\Support\Facades\DB::table('order_journal')->update(['recorded_at' => now()->subHour()]);
        $this->commande(['status' => OrderStatus::DELIVERED]); // créée après le début du journal, aucune entrée

        $r = $this->withHeader('x-api-key', '123456')->withHeader('X-Suivi-Token', $this->jeton)
            ->getJson('/api/admin/suivi-commandes/journal')->assertOk();

        $this->assertSame(1, $r->json('sans_entree'));
    }
}
