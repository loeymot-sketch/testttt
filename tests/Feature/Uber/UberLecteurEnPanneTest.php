<?php

namespace Tests\Feature\Uber;

use App\Models\Branch;
use App\Models\UberTicketCapture;
use App\Models\User;
use App\Services\Uber\Vision\OpenAiUberTicketVisionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * [LECTEUR EN PANNE 2026-12-06 · propriétaire « toujours erreur ticket illisible alors que c'est bien lisible »]
 *
 * Constaté en production le 2026-12-05 : 7 scans de suite en « Ticket illisible ». Le fournisseur répondait
 * 404 « google/gemini-2.5-flash is no longer available » ; le lecteur rendait un ticket VIDE, que l'écran
 * présentait comme une mauvaise photo. Ce banc prouve :
 *   · un modèle retiré bascule sur le modèle de secours, et le ticket est lu ;
 *   · si aucun modèle ne répond, l'écran dit « lecteur en panne », JAMAIS « illisible » ;
 *   · renvoyer les mêmes photos après un échec RELIT le ticket (avant : l'échec ressortait à vie) ;
 *   · un ticket réellement vide reste « illisible » (pas de faux « panne »).
 */
class UberLecteurEnPanneTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://lecteur.test/v1/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedMinimalSettings();
        $this->seedSpatieRoles();
        Storage::fake('local');

        if (! Branch::query()->whereKey(1)->exists()) {
            Branch::factory()->create(['id' => 1]);
        }

        config([
            'uber_photo.vision_enabled' => true,
            'services.openai.key' => 'cle-de-test',
            'services.openai.base_url' => 'https://lecteur.test/v1',
            'services.openai.model' => 'modele/retire',
            'services.openai.fallback_models' => 'modele/secours, modele/retire ,',
        ]);

        $user = User::factory()->create(['branch_id' => 1]);
        $user->givePermissionTo(['pos-orders']);
        Sanctum::actingAs($user, ['*']);
    }

    private function photo(string $contenu = 'octets-photo-ticket'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('ticket.jpg', $contenu);
    }

    private static function reponseTicket(array $items): array
    {
        return ['choices' => [['message' => ['content' => json_encode([
            'customer_name' => 'Client', 'display_id' => 'A1B2C', 'order_type' => 'delivery',
            'items' => $items, 'total' => 12.5,
        ])]]]];
    }

    private static function retire(): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['error' => ['message' => 'modele/retire is no longer available on OpenRouter', 'code' => 404]], 404);
    }

    /** @test */
    public function les_modeles_sont_le_principal_puis_les_secours_sans_doublon_ni_vide(): void
    {
        $this->assertSame(['modele/retire', 'modele/secours'], OpenAiUberTicketVisionService::modeles());
    }

    /** @test */
    public function un_modele_retire_bascule_sur_le_secours_et_le_ticket_est_lu(): void
    {
        Http::fake(function (Request $req) {
            return $req['model'] === 'modele/retire'
                ? self::retire()
                : Http::response(self::reponseTicket([['title' => 'Cheese Burger', 'quantity' => 1, 'options' => []]]));
        });

        $res = $this->postJson('/api/admin/uber/photo/scan', ['photos' => [$this->photo()]]);

        $res->assertOk()->assertJsonPath('status', 'extracted')->assertJsonPath('panne_lecteur', false);
        $this->assertSame('Cheese Burger', $res->json('ticket.items.0.title'));
        Http::assertSentCount(2);
    }

    /** @test */
    public function aucun_modele_ne_repond_l_ecran_dit_panne_et_jamais_illisible(): void
    {
        Http::fake([self::URL => self::retire()]);

        $res = $this->postJson('/api/admin/uber/photo/scan', ['photos' => [$this->photo()]]);

        $res->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('panne_lecteur', true);
        $erreur = (string) $res->json('erreur');
        $this->assertStringStartsWith(OpenAiUberTicketVisionService::PANNE_LECTEUR, $erreur);
        $this->assertStringContainsString('erreur 404', $erreur);
        $this->assertStringNotContainsString('Aucune ligne lisible', $erreur);
        Http::assertSentCount(2);
    }

    /** @test */
    public function les_memes_photos_renvoyees_apres_un_echec_sont_relues(): void
    {
        $enPanne = true;
        Http::fake(function () use (&$enPanne) {
            return $enPanne
                ? self::retire()
                : Http::response(self::reponseTicket([['title' => 'Tacos M', 'quantity' => 2, 'options' => []]]));
        });

        $premier = $this->postJson('/api/admin/uber/photo/scan', ['photos' => [$this->photo()]]);
        $premier->assertJsonPath('status', 'failed');

        $enPanne = false;
        $second = $this->postJson('/api/admin/uber/photo/scan', ['photos' => [$this->photo()]]);

        $second->assertOk()
            ->assertJsonPath('id', $premier->json('id'))
            ->assertJsonPath('status', 'extracted')
            ->assertJsonPath('deja_lue', false)
            ->assertJsonPath('erreur', '');
        $this->assertSame(1, UberTicketCapture::query()->count());
    }

    /** @test */
    public function une_lecture_reussie_n_est_pas_relue_au_second_envoi(): void
    {
        Http::fake([self::URL => Http::response(self::reponseTicket([['title' => 'Tacos M', 'quantity' => 1, 'options' => []]]))]);

        $this->postJson('/api/admin/uber/photo/scan', ['photos' => [$this->photo()]])->assertJsonPath('status', 'extracted');
        $this->postJson('/api/admin/uber/photo/scan', ['photos' => [$this->photo()]])->assertJsonPath('deja_lue', true);

        Http::assertSentCount(1);
    }

    /** @test */
    public function un_ticket_vraiment_vide_reste_illisible_et_pas_en_panne(): void
    {
        Http::fake([self::URL => Http::response(self::reponseTicket([]))]);

        $res = $this->postJson('/api/admin/uber/photo/scan', ['photos' => [$this->photo()]]);

        $res->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('panne_lecteur', false)
            ->assertJsonPath('erreur', 'Aucune ligne lisible sur la photo.');
    }
}
