<?php

namespace Tests\Feature\Order;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Status;
use App\Models\Branch;
use App\Models\FrontendOrder;
use App\Models\Order;
use App\Services\OrderTrackingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * [SUIVI COMPTE À REBOURS 2026-11-22] Le bloc `tracking` porte une vraie cible de décompte :
 *  - `ready_target_at` = `accepted_at + preparation_time`, UNIQUEMENT quand la caisse a confirmé un temps et que la
 *    commande est acceptée / en préparation ; null avant l'acceptation, une fois prête, livrée, annulée, refusée ;
 *  - `server_now` (heure du serveur, pour corriger l'horloge du navigateur) ;
 *  - `links` (avis, réseaux) : les liens déjà réglés pour la roue, jamais inventés.
 * Rien d'existant n'est retiré ni renommé (`server_time`, `wait_low`, … restent).
 */
class OrderTrackingCibleDePreparationTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedMinimalSettings();
        $this->seedSpatieRoles();
        config(['app.api_key' => '123456']);
        $this->figer('2026-11-22 19:00:00');
        $this->branch = Branch::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function figer(string $instant): void
    {
        $maintenant = CarbonImmutable::parse($instant, config('app.timezone'));
        Carbon::setTestNow($maintenant);
        CarbonImmutable::setTestNow($maintenant);
    }

    private function commande(array $attributs = []): Order
    {
        return Order::factory()->create($attributs + [
            'branch_id' => $this->branch->id,
            'order_type' => OrderType::TAKEAWAY,
            'status' => OrderStatus::ACCEPT,
            'payment_status' => PaymentStatus::PENDING_COUNTER,
            'order_datetime' => now()->subMinutes(6),
            'preparation_time' => 15,
            'accepted_at' => now()->subMinutes(5),
            'preparation_time_confirmed_at' => now()->subMinutes(5),
        ]);
    }

    private function suivi(Order $commande): array
    {
        // Le modèle de la route du client (`accepted_at` y est une CHAÎNE, pas une date).
        return app(OrderTrackingService::class)->forOrder(FrontendOrder::query()->findOrFail($commande->id));
    }

    /** @test */
    public function la_route_du_client_donne_la_cible_l_heure_du_serveur_et_les_liens(): void
    {
        $client = UserFactory::new()->create(['branch_id' => $this->branch->id, 'status' => Status::ACTIVE]);
        $commande = $this->commande(['user_id' => $client->id]);

        $reponse = $this->actingAs($client)->withHeader('x-api-key', '123456')
            ->getJson('/api/frontend/order/show/' . $commande->id);

        $reponse->assertOk();
        $cible = $reponse->json('tracking.ready_target_at');
        $this->assertIsString($cible);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $cible);
        // Acceptée à 18:55, 15 min choisies → prête à 19:10.
        $this->assertSame(
            CarbonImmutable::parse('2026-11-22 19:10:00', config('app.timezone'))->getTimestamp(),
            CarbonImmutable::parse($cible)->getTimestamp()
        );
        $this->assertSame(now()->getTimestamp(), CarbonImmutable::parse($reponse->json('tracking.server_now'))->getTimestamp());
        // L'existant reste servi, inchangé.
        $this->assertSame($reponse->json('tracking.server_time'), $reponse->json('tracking.server_now'));
        $this->assertSame(10, $reponse->json('tracking.wait_low'));
        $this->assertSame(
            ['review_url', 'instagram_url', 'facebook_url', 'snapchat_url', 'tiktok_url'],
            array_keys($reponse->json('tracking.links'))
        );
    }

    /** @test */
    public function la_cible_reste_servie_en_preparation(): void
    {
        $suivi = $this->suivi($this->commande(['status' => OrderStatus::PREPARING]));

        $this->assertNotNull($suivi['ready_target_at']);
    }

    /**
     * @test
     * @dataProvider statutsSansCible
     */
    public function pas_de_cible_hors_acceptee_ou_en_preparation(int $statut): void
    {
        $suivi = $this->suivi($this->commande(['status' => $statut]));

        $this->assertArrayHasKey('ready_target_at', $suivi);
        $this->assertNull($suivi['ready_target_at']);
        $this->assertArrayHasKey('server_now', $suivi);
    }

    public static function statutsSansCible(): array
    {
        return [
            'en attente (avant acceptation)' => [OrderStatus::PENDING],
            'prête' => [OrderStatus::PREPARED],
            'en livraison' => [OrderStatus::OUT_FOR_DELIVERY],
            'livrée' => [OrderStatus::DELIVERED],
            'annulée' => [OrderStatus::CANCELED],
            'refusée' => [OrderStatus::REJECTED],
        ];
    }

    /** @test */
    public function pas_de_cible_si_la_caisse_n_a_pas_confirme_de_temps(): void
    {
        // `preparation_time` porte le défaut des réglages dès la création : sans confirmation, ce n'est pas un engagement.
        $this->assertNull($this->suivi($this->commande(['preparation_time_confirmed_at' => null]))['ready_target_at']);
        $this->assertNull($this->suivi($this->commande(['preparation_time' => 0]))['ready_target_at']);
        // Le modèle date lui-même l'acceptation à la création : on l'efface en base pour mesurer le cas « non datée ».
        $sansDate = $this->commande();
        \Illuminate\Support\Facades\DB::table('orders')->where('id', $sansDate->id)->update(['accepted_at' => null]);
        $this->assertNull($this->suivi($sansDate)['ready_target_at']);
    }

    /** @test */
    public function la_cible_franchit_minuit_sans_se_tromper_de_jour(): void
    {
        $this->figer('2026-11-22 23:50:00');
        $commande = $this->commande([
            'order_datetime' => now()->subMinutes(3),
            'accepted_at' => now()->subMinutes(2), // 23:48
            'preparation_time_confirmed_at' => now()->subMinutes(2),
            'preparation_time' => 25,              // → 00:13 le 23
        ]);

        $suivi = $this->suivi($commande);

        $attendu = CarbonImmutable::parse('2026-11-23 00:13:00', config('app.timezone'));
        $this->assertSame($attendu->getTimestamp(), CarbonImmutable::parse($suivi['ready_target_at'])->getTimestamp());
        $this->assertStringStartsWith('2026-11-23T00:13:00', $suivi['ready_target_at']);
        // Cohérent avec le décompte en minutes déjà servi.
        $this->assertSame(23, $suivi['wait_low']);

        // Passé minuit, la cible ne bouge pas ; passé la cible, elle reste la même (le site affiche alors « d'un instant à l'autre »).
        $this->figer('2026-11-23 00:20:00');
        $this->assertStringStartsWith('2026-11-23T00:13:00', $this->suivi($commande)['ready_target_at']);
    }

    /** @test */
    public function les_liens_viennent_des_reglages_de_la_roue_et_valent_null_sinon(): void
    {
        config([
            'wheel.steps.review.derive_fallback' => false,
            'wheel.steps.review.url' => '',
            'wheel.steps.follow.instagram' => '',
            'wheel.steps.follow.snapchat' => '',
            'wheel.steps.follow.facebook' => '',
        ]);
        $reglages = app(\App\Services\Wheel\WheelSettingsService::class);
        $reglages->save([
            'review_url' => '',
            'instagram_url' => 'https://www.instagram.com/lecayenne',
            'snapchat_url' => '',
            'facebook_url' => 'javascript:alert(1)',
        ]);

        $liens = app(OrderTrackingService::class)->publicLinks();

        $this->assertSame('https://www.instagram.com/lecayenne', $liens['instagram_url']);
        $this->assertNull($liens['review_url']);
        $this->assertNull($liens['snapchat_url']);
        $this->assertNull($liens['facebook_url'], 'seul un lien http(s) part vers le navigateur');
        $this->assertNull($liens['tiktok_url'], 'aucun réglage TikTok : jamais un lien inventé');
    }

    /** @test */
    public function le_suivi_public_par_jeton_porte_les_memes_champs(): void
    {
        $commande = $this->commande();

        $reponse = $this->withHeader('x-api-key', '123456')
            ->getJson('/api/frontend/order/track/' . $commande->fresh()->tracking_token);

        $reponse->assertOk()->assertJsonStructure(['ready_target_at', 'server_now', 'server_time', 'links' => ['review_url', 'tiktok_url']]);
    }
}
