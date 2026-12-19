<?php

namespace Tests\Feature\Loyalty;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Events\OrderStatusChanged;
use App\Listeners\SendReviewInviteOnPickup;
use App\Mail\ReviewInviteMail;
use App\Models\Branch;
use App\Models\CustomerReviewReward;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Smartisan\Settings\Facades\Settings;
use Tests\TestCase;

/**
 * [AVIS GOOGLE · 50 POINTS 2026-12-02 · propriétaire] « Il met son avis, ça prend cinq secondes, il gagne 50 points. Attendre
 * 10 secondes : s'il revient avant, ce n'est pas pris en compte. Faisable une seule fois. Un e-mail après le retrait, une
 * seule fois par client, puis un rappel toutes les 5 commandes tant qu'il n'a pas donné son avis. »
 *
 * Chaque test passe par les VRAIES routes (jeton client) ; le temps est figé avec `Carbon::setTestNow`.
 */
class ReviewRewardTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSpatieRoles();
        $this->seedMinimalSettings();
        config(['app.api_key' => '123456']);
        Settings::group('loyalty_setup')->set(['loyalty_points_per_euro' => 10]);
        config([
            'loyalty.review_reward.enabled' => true, 'loyalty.review_reward.points' => 50,
            'loyalty.review_reward.dwell_seconds' => 10, 'loyalty.review_reward.invite_every_orders' => 5,
            'loyalty.review_reward.url' => 'https://g.page/r/CYrCBqa1D3dYEBM/review',
        ]);
        $this->branch = Branch::factory()->create();
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function client(bool $avecCommande = true, array $extra = []): User
    {
        $u = User::factory()->create(array_merge([
            'branch_id' => $this->branch->id, 'status' => \App\Enums\Status::ACTIVE, 'loyalty_points' => 0,
            'loyalty_code' => 'AVI' . strtoupper(substr(uniqid(), -6)), 'email' => 'c' . uniqid() . '@example.test',
        ], $extra));
        $u->assignRole('Customer');
        if ($avecCommande) {
            $this->commande($u, OrderStatus::ACCEPT);
        }

        return $u;
    }

    private function commande(User $u, int $statut): Order
    {
        return Order::factory()->create([
            'branch_id' => $this->branch->id, 'user_id' => $u->id, 'source_surface' => 'web', 'order_type' => OrderType::TAKEAWAY,
            'status' => $statut, 'payment_status' => PaymentStatus::PAID, 'total' => 12.40, 'subtotal' => 12.40,
            'discount' => 0, 'total_tax' => 0, 'delivery_charge' => 0,
        ]);
    }

    private function appeler(User $u, string $methode, string $chemin = ''): \Illuminate\Testing\TestResponse
    {
        $jeton = $u->createToken('auth_token')->plainTextToken;

        return $this->withHeaders(['Authorization' => 'Bearer ' . $jeton, 'x-api-key' => '123456'])
            ->{$methode . 'Json'}('/api/frontend/review-reward' . $chemin);
    }

    private function solde(User $u): int
    {
        return (int) DB::table('users')->where('id', $u->id)->value('loyalty_points');
    }

    public function test_ouvrir_attendre_dix_secondes_puis_revenir_credite_cinquante_points_une_seule_fois(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:00:00');
        $u = $this->client();

        $this->assertTrue($this->appeler($u, 'get')->assertOk()->json('data.available'));
        $ouv = $this->appeler($u, 'post', '/open')->assertOk();
        $this->assertSame('https://g.page/r/CYrCBqa1D3dYEBM/review', $ouv->json('data.url'));

        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:00:11');
        $r = $this->appeler($u, 'post', '/claim')->assertOk();
        $this->assertSame('credited', $r->json('data.result'));
        $this->assertSame(50, $this->solde($u));
        $this->assertSame(1, DB::table('loyalty_transactions')->where('user_id', $u->id)->where('description', 'Avis Google')->count());

        // Une seule fois : ni un second claim, ni une réouverture ne recréditent.
        $this->assertSame('already', $this->appeler($u, 'post', '/claim')->json('data.result'));
        $this->assertSame('already', $this->appeler($u, 'post', '/open')->json('data.result'));
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:05:00');
        $this->assertSame('already', $this->appeler($u, 'post', '/claim')->json('data.result'));
        $this->assertSame(50, $this->solde($u));
        $this->assertTrue($this->appeler($u, 'get')->json('data.claimed'));
        $this->assertNull($this->appeler($u, 'get')->json('data.url'), 'plus rien à proposer une fois gagné');
    }

    public function test_retour_avant_dix_secondes_n_est_pas_pris_en_compte_et_il_faut_rouvrir(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:00:00');
        $u = $this->client();
        $this->appeler($u, 'post', '/open')->assertOk();

        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:00:04');
        $r = $this->appeler($u, 'post', '/claim')->assertOk();
        $this->assertSame('too_early', $r->json('data.result'));
        $this->assertSame(0, $this->solde($u));

        // Attendre ensuite ne répare rien : le chronomètre a été remis à zéro, il faut rouvrir la page d'avis.
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:01:00');
        $this->assertSame('not_started', $this->appeler($u, 'post', '/claim')->json('data.result'));
        $this->assertSame(0, $this->solde($u));

        $this->appeler($u, 'post', '/open')->assertOk();
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:01:12');
        $this->assertSame('credited', $this->appeler($u, 'post', '/claim')->json('data.result'));
        $this->assertSame(50, $this->solde($u));
    }

    public function test_un_claim_sans_ouverture_ne_credite_rien(): void
    {
        $u = $this->client();
        $this->assertSame('not_started', $this->appeler($u, 'post', '/claim')->json('data.result'));
        $this->assertSame(0, $this->solde($u));
    }

    public function test_une_ouverture_trop_ancienne_expire(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:00:00');
        $u = $this->client();
        $this->appeler($u, 'post', '/open');
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 13:00:00');
        $this->assertSame('expired', $this->appeler($u, 'post', '/claim')->json('data.result'));
        $this->assertSame(0, $this->solde($u));
    }

    public function test_sans_commande_validee_la_recompense_n_est_pas_proposee(): void
    {
        $u = $this->client(false);
        $this->commande($u, OrderStatus::PENDING);
        $this->assertFalse($this->appeler($u, 'get')->json('data.available'));
        $this->assertSame('not_eligible', $this->appeler($u, 'post', '/open')->json('data.result'));
        $this->assertSame(0, CustomerReviewReward::count());
    }

    public function test_le_personnel_n_y_a_pas_droit(): void
    {
        $caissier = User::factory()->create(['branch_id' => $this->branch->id, 'loyalty_code' => 'STF' . strtoupper(substr(uniqid(), -6))]);
        $caissier->assignRole('POS Operator');
        $this->commande($caissier, OrderStatus::ACCEPT);
        $this->assertFalse($this->appeler($caissier, 'get')->json('data.available'));
        $this->assertSame('not_eligible', $this->appeler($caissier, 'post', '/open')->json('data.result'));
    }

    public function test_interrupteur_general_coupe_tout(): void
    {
        config(['loyalty.review_reward.enabled' => false]);
        $u = $this->client();
        $this->assertFalse($this->appeler($u, 'get')->json('data.available'));
        $this->assertSame('disabled', $this->appeler($u, 'post', '/open')->json('data.result'));
        $this->assertSame('disabled', $this->appeler($u, 'post', '/claim')->json('data.result'));
    }

    public function test_les_routes_exigent_un_client_connecte(): void
    {
        $this->withHeaders(['x-api-key' => '123456'])->getJson('/api/frontend/review-reward')->assertUnauthorized();
        $this->withHeaders(['x-api-key' => '123456'])->postJson('/api/frontend/review-reward/claim')->assertUnauthorized();
    }

    // ── E-mail d'invitation ───────────────────────────────────────────────────────────────────────────────────────

    private function remise(User $u): void
    {
        $o = $this->commande($u, OrderStatus::DELIVERED);
        (new SendReviewInviteOnPickup())->handle(new OrderStatusChanged($o, OrderStatus::PREPARED, OrderStatus::DELIVERED));
    }

    public function test_un_mail_a_la_premiere_remise_puis_un_toutes_les_cinq_commandes_tant_que_l_avis_n_est_pas_fait(): void
    {
        Mail::fake();
        $u = $this->client(false);

        $this->remise($u); // 1re commande terminée → invitation
        Mail::assertSent(ReviewInviteMail::class, 1);

        foreach (range(2, 5) as $_) { // commandes 2 à 5 : silence
            $this->remise($u);
        }
        Mail::assertSent(ReviewInviteMail::class, 1);

        $this->remise($u); // 6e = 5 de plus que la 1re → rappel
        Mail::assertSent(ReviewInviteMail::class, 2);
        foreach (range(7, 10) as $_) {
            $this->remise($u);
        }
        Mail::assertSent(ReviewInviteMail::class, 2);
        $this->remise($u); // 11e
        Mail::assertSent(ReviewInviteMail::class, 3);
    }

    public function test_pas_de_mail_une_fois_l_avis_donne_et_jamais_deux_pour_la_meme_commande(): void
    {
        Mail::fake();
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:00:00');
        $u = $this->client(false);
        $o = $this->commande($u, OrderStatus::DELIVERED);
        $evenement = new OrderStatusChanged($o, OrderStatus::PREPARED, OrderStatus::DELIVERED);

        (new SendReviewInviteOnPickup())->handle($evenement);
        (new SendReviewInviteOnPickup())->handle($evenement); // même événement rejoué
        Mail::assertSent(ReviewInviteMail::class, 1);

        // L'avis est donné : plus aucune invitation, même 5 commandes plus tard.
        $this->appeler($u, 'post', '/open');
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:00:20');
        $this->assertSame('credited', $this->appeler($u, 'post', '/claim')->json('data.result'));
        foreach (range(1, 6) as $_) {
            $this->remise($u);
        }
        Mail::assertSent(ReviewInviteMail::class, 1);
    }

    public function test_pas_de_mail_pour_un_compte_sans_courriel_ni_pour_les_autres_statuts(): void
    {
        Mail::fake();
        $sansMail = $this->client(false, ['email' => null]);
        $this->remise($sansMail);

        $u = $this->client(false);
        $o = $this->commande($u, OrderStatus::PREPARED);
        (new SendReviewInviteOnPickup())->handle(new OrderStatusChanged($o, OrderStatus::PREPARING, OrderStatus::PREPARED));

        Mail::assertNothingSent();
    }

    public function test_le_mail_contient_le_lien_du_site_et_les_points(): void
    {
        $mail = new ReviewInviteMail('Sam', 50, 'https://www.lecayenne.fr/');
        $rendu = $mail->render();
        $this->assertStringContainsString('https://www.lecayenne.fr/#orders', $rendu);
        $this->assertStringContainsString('50 points', $rendu);
        $this->assertStringNotContainsString('étoile', mb_strtolower($rendu), 'aucune note précise n’est demandée');
    }
}
