<?php

namespace Tests\Feature\Feedback;

use App\Models\Branch;
use App\Models\CustomerFeedback;
use App\Models\Order;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Smartisan\Settings\Facades\Settings;
use Tests\TestCase;

/**
 * [REMARQUES CLIENTS 2026-11-22] « Un problème rencontré sur le site, une suggestion — nous vous écoutons. »
 *
 * POST /api/frontend/feedback est PUBLIC (les clients du site commandent le plus souvent sans compte) :
 * la branche est celle du site (jamais lue dans la requête), l'envoi est plafonné par adresse et par commande,
 * une commande inconnue ou d'une autre branche est écartée sans le dire. GET /api/admin/customer-feedback est
 * réservé au droit `settings` et isolé par branche.
 */
class CustomerFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private const MERCI = 'Merci, votre message nous est bien parvenu.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSpatieRoles();
        $this->seedMinimalSettings();
        config(['app.api_key' => '123456']);
        Branch::factory()->create(['id' => 1]);
        Branch::factory()->create(['id' => 2]);
        Settings::group('site')->set(['site_default_branch' => 1]);
        Mail::fake();
    }

    private function envoyer(array $corps, string $ip = '203.0.113.10')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeader('x-api-key', '123456')
            ->postJson('/api/frontend/feedback', $corps);
    }

    private function toutes()
    {
        return CustomerFeedback::withoutGlobalScope(BranchScope::class)->orderBy('id')->get();
    }

    private function responsable(int $branche): User
    {
        $u = User::factory()->create(['branch_id' => $branche]);
        $u->givePermissionTo('settings');
        Sanctum::actingAs($u, ['*']);

        return $u;
    }

    // ------------------------------------------------------------------ envoi public

    public function test_un_visiteur_sans_compte_peut_ecrire(): void
    {
        $r = $this->envoyer([
            'message' => "  Le bouton « Payer » ne répondait pas sur mon téléphone.\r\nMerci pour le repas !  ",
            'contact' => 'client@example.com',
            'page' => 'suivi',
        ]);

        $r->assertStatus(201)->assertExactJson(['message' => self::MERCI]);
        $ligne = $this->toutes()->sole();
        $this->assertSame(1, $ligne->branch_id);
        $this->assertSame("Le bouton « Payer » ne répondait pas sur mon téléphone.\nMerci pour le repas !", $ligne->message);
        $this->assertSame('client@example.com', $ligne->contact);
        $this->assertSame('suivi', $ligne->page);
        $this->assertNull($ligne->order_id);
        $this->assertNull($ligne->user_id);
        $this->assertSame(64, strlen((string) $ligne->getRawOriginal('ip_hash')));
        $this->assertStringNotContainsString('203.0.113.10', json_encode($ligne->getRawOriginal()));
        Mail::assertNothingSent();
    }

    public function test_un_client_connecte_est_reconnu_sans_que_le_compte_soit_exige(): void
    {
        $client = User::factory()->create(['branch_id' => 0]);
        Sanctum::actingAs($client, ['*']);

        $this->envoyer(['message' => 'Une suggestion : proposer une sauce de plus.', 'contact' => '06 12 34 56 78'])
            ->assertStatus(201);

        $ligne = $this->toutes()->sole();
        $this->assertSame($client->id, $ligne->user_id);
        $this->assertSame(1, $ligne->branch_id, 'la branche est celle du site, pas celle du compte');
        $this->assertSame('06 12 34 56 78', $ligne->contact);
    }

    public function test_la_branche_ne_se_choisit_pas_dans_la_requete(): void
    {
        $this->envoyer(['message' => 'Message tout à fait ordinaire.', 'branch_id' => 2, 'user_id' => 999, 'ip_hash' => 'x'])
            ->assertStatus(201);

        $ligne = $this->toutes()->sole();
        $this->assertSame(1, $ligne->branch_id);
        $this->assertNull($ligne->user_id);
    }

    /** @dataProvider corpsRefuses */
    public function test_une_saisie_invalide_repond_422_en_francais_jamais_500(array $corps, string $champ): void
    {
        $r = $this->envoyer($corps);

        $r->assertStatus(422)->assertJsonStructure(['message', 'errors' => [$champ]]);
        $this->assertNotSame('', (string) $r->json('message'));
        $this->assertDoesNotMatchRegularExpression('/\b(The|field|must|required|validation\.)\b/', (string) $r->json('message'));
        $this->assertCount(0, $this->toutes());
    }

    public static function corpsRefuses(): array
    {
        $ok = 'Un message de longueur correcte.';

        return [
            'sans message' => [[], 'message'],
            'message vide' => [['message' => ''], 'message'],
            'trop court' => [['message' => 'Trop peu'], 'message'],
            'court une fois les espaces retirés' => [['message' => "   abc   \n\n   "], 'message'],
            'trop long' => [['message' => str_repeat('a', 1001)], 'message'],
            'tableau' => [['message' => ['a', 'b']], 'message'],
            'tableau associatif' => [['message' => ['$gt' => '']], 'message'],
            'nombre' => [['message' => 1234567890123], 'message'],
            'contact en tableau' => [['message' => $ok, 'contact' => ['x']], 'contact'],
            'contact ni e-mail ni téléphone' => [['message' => $ok, 'contact' => 'appelez-moi'], 'contact'],
            'contact trop long' => [['message' => $ok, 'contact' => str_repeat('a', 185) . '@ex.fr'], 'contact'],
            'page trop longue' => [['message' => $ok, 'page' => str_repeat('p', 61)], 'page'],
            'page en tableau' => [['message' => $ok, 'page' => ['x']], 'page'],
            'commande en tableau' => [['message' => $ok, 'order_id' => [1]], 'order_id'],
            'commande en texte' => [['message' => $ok, 'order_id' => '1 OR 1=1'], 'order_id'],
        ];
    }

    public function test_les_bornes_de_longueur_sont_acceptees(): void
    {
        $this->envoyer(['message' => str_repeat('é', 10)])->assertStatus(201);
        $this->envoyer(['message' => str_repeat('é', 1000)])->assertStatus(201);
        $this->assertCount(2, $this->toutes());
    }

    public function test_les_caracteres_de_controle_sont_retires(): void
    {
        $this->envoyer(['message' => "Bonjour\x00\x07 l'équipe,\x1b[31m tout\u{202E} était parfait.", 'page' => "sui\x00vi"])
            ->assertStatus(201);

        $ligne = $this->toutes()->sole();
        $this->assertSame("Bonjour l'équipe,[31m tout était parfait.", $ligne->message);
        $this->assertSame('suivi', $ligne->page);
    }

    // ------------------------------------------------------------------ commande rattachée

    public function test_la_commande_n_est_rattachee_que_si_elle_existe_dans_la_branche_du_site(): void
    {
        $ici = Order::factory()->create(['branch_id' => 1]);
        $ailleurs = Order::factory()->create(['branch_id' => 2]);
        $ancienne = Order::factory()->create(['branch_id' => 1]);
        Order::withoutGlobalScope(BranchScope::class)->whereKey($ancienne->id)->update(['created_at' => now()->subDays(30)]);

        $reponses = [
            $this->envoyer(['message' => 'À propos de ma commande du jour.', 'order_id' => $ici->id], '203.0.113.1'),
            $this->envoyer(['message' => 'À propos de ma commande du jour.', 'order_id' => $ailleurs->id], '203.0.113.2'),
            $this->envoyer(['message' => 'À propos de ma commande du jour.', 'order_id' => 987654321], '203.0.113.3'),
            $this->envoyer(['message' => 'À propos de ma commande du jour.', 'order_id' => $ancienne->id], '203.0.113.4'),
        ];

        // Quatre réponses IDENTIQUES : rien n'apprend au visiteur si une commande existe.
        foreach ($reponses as $r) {
            $r->assertStatus(201)->assertExactJson(['message' => self::MERCI]);
        }
        $this->assertSame([$ici->id, null, null, null], $this->toutes()->pluck('order_id')->all());
        $this->assertSame([1, 1, 1, 1], $this->toutes()->pluck('branch_id')->all());
    }

    // ------------------------------------------------------------------ plafonds

    public function test_plafond_par_adresse_puis_429_en_francais(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->envoyer(['message' => "Message numéro {$i} du même visiteur."])->assertStatus(201);
        }

        $r = $this->envoyer(['message' => 'Un quatrième message dans la foulée.']);

        $r->assertStatus(429)->assertJsonStructure(['message', 'retry_after']);
        $this->assertStringContainsString('patienter', (string) $r->json('message'));
        $this->assertGreaterThan(0, (int) $r->json('retry_after'));
        $this->assertNotNull($r->headers->get('Retry-After'));
        $this->assertCount(3, $this->toutes());

        // Une autre adresse n'est pas pénalisée.
        $this->envoyer(['message' => 'Un autre visiteur écrit à son tour.'], '198.51.100.7')->assertStatus(201);
    }

    public function test_plafond_par_commande_quelle_que_soit_l_adresse(): void
    {
        $commande = Order::factory()->create(['branch_id' => 1]);

        for ($i = 1; $i <= 3; $i++) {
            $this->envoyer(['message' => "Remarque {$i} sur la commande.", 'order_id' => $commande->id], "203.0.113.{$i}")
                ->assertStatus(201);
        }
        $this->envoyer(['message' => 'Remarque de trop sur la commande.', 'order_id' => $commande->id], '203.0.113.99')
            ->assertStatus(429);

        $this->assertCount(3, $this->toutes());
    }

    public function test_les_envois_invalides_en_boucle_sont_bornes_aussi(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->envoyer(['message' => 'x'])->assertStatus(422);
        }

        $this->envoyer(['message' => 'x'])->assertStatus(429);
    }

    // ------------------------------------------------------------------ lecture admin

    public function test_la_lecture_exige_une_connexion_et_le_droit_settings(): void
    {
        $this->withHeader('x-api-key', '123456')->getJson('/api/admin/customer-feedback')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['branch_id' => 1]), ['*']);
        $this->withHeader('x-api-key', '123456')->getJson('/api/admin/customer-feedback')->assertForbidden();
    }

    public function test_un_employe_d_une_branche_ne_lit_pas_les_remarques_d_une_autre(): void
    {
        CustomerFeedback::query()->create(['branch_id' => 1, 'message' => 'Remarque pour la branche une.']);
        CustomerFeedback::query()->create(['branch_id' => 2, 'message' => 'Remarque pour la branche deux.']);

        $this->responsable(2);
        $r = $this->withHeader('x-api-key', '123456')->getJson('/api/admin/customer-feedback');

        $r->assertOk();
        $this->assertSame(['Remarque pour la branche deux.'], array_column($r->json('data'), 'message'));
        $this->assertSame(1, $r->json('meta.total'));
        $this->assertStringNotContainsString('branche une', $r->getContent());
    }

    public function test_le_responsable_lit_les_remarques_de_sa_branche_les_plus_recentes_d_abord(): void
    {
        $this->envoyer(['message' => 'Première remarque de la soirée.', 'contact' => 'a@example.com'], '203.0.113.1');
        $this->travel(5)->minutes();
        $this->envoyer(['message' => 'Seconde remarque de la soirée.', 'page' => 'confirmation'], '203.0.113.2');

        $this->responsable(1);
        $r = $this->withHeader('x-api-key', '123456')->getJson('/api/admin/customer-feedback');

        $r->assertOk()->assertJsonStructure([
            'data' => [['id', 'created_at', 'message', 'contact', 'page', 'order_id', 'has_account']],
            'meta' => ['current_page', 'last_page', 'per_page', 'total'],
        ]);
        $this->assertSame(['Seconde remarque de la soirée.', 'Première remarque de la soirée.'], array_column($r->json('data'), 'message'));
        $this->assertStringNotContainsString('ip_hash', $r->getContent());
    }

    public function test_un_texte_qui_ressemble_a_du_html_reste_du_texte(): void
    {
        $piege = '<script>alert("x")</script><img src=x onerror=alert(1)> bonjour';
        $this->envoyer(['message' => $piege])->assertStatus(201);

        $this->responsable(1);
        $r = $this->withHeader('x-api-key', '123456')->getJson('/api/admin/customer-feedback');

        // Servi en JSON (jamais en HTML), restitué tel quel comme DONNÉE…
        $this->assertStringStartsWith('application/json', (string) $r->headers->get('Content-Type'));
        $this->assertSame($piege, $r->json('data.0.message'));
        // …et l'écran d'administration ne l'injecte jamais comme du HTML : interpolation de texte seulement.
        $ecran = file_get_contents(resource_path('js/components/admin/feedback/CustomerFeedbackComponent.vue'));
        $this->assertStringNotContainsString('v-html', $ecran);
        $this->assertStringNotContainsString('innerHTML', $ecran);
        $this->assertStringContainsString('{{ f.message }}', $ecran);
    }
}
