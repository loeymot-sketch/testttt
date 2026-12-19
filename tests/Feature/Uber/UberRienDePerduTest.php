<?php

namespace Tests\Feature\Uber;

use App\Enums\Status;
use App\Models\Branch;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * [RIEN DE PERDU 2026-12-16] Contre-expertise du « comme il y a deux mois » : depuis le 2026-11-20, des
 * informations du ticket Uber disparaissaient, se transformaient en code cuisine, ou changeaient de produit
 * sans alerte. Règle : ce que la cuisine ne reconnaît pas s'écrit EN TOUTES LETTRES.
 */
class UberRienDePerduTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{papier: string, non_reconnus: int, cuisson: string} */
    private function imprimer(array $items): array
    {
        config(['uber_photo.vision_enabled' => false]);
        $this->seedMinimalSettings();
        $this->seedSpatieRoles();
        Storage::fake('local');
        if (! Branch::query()->whereKey(1)->exists()) {
            Branch::factory()->create(['id' => 1]);
        }
        $cats = [];
        foreach (['Sandwichs', 'Boissons', 'Desserts'] as $c) {
            $cats[$c] = ItemCategory::create(['name' => $c, 'slug' => Str::slug($c).'-'.Str::random(6), 'status' => Status::ACTIVE]);
        }
        foreach (['Tacos M' => 'Sandwichs', 'Cayenne' => 'Sandwichs', 'Galette Cayenne' => 'Sandwichs', 'Cheese Burger' => 'Sandwichs',
            'Chicken burger' => 'Sandwichs', 'Bol frites' => 'Sandwichs', 'Grande Frites' => 'Sandwichs',
            'Coca-Cola' => 'Boissons', 'Tiramisu' => 'Desserts'] as $nom => $c) {
            Item::forceCreate(['name' => $nom, 'slug' => Str::slug($nom).'-'.Str::random(6), 'item_category_id' => $cats[$c]->id,
                'item_type' => 1, 'price' => 8.5, 'status' => Status::ACTIVE]);
        }
        $user = User::factory()->create(['branch_id' => 1]);
        $user->givePermissionTo(['pos-orders']);
        Sanctum::actingAs($user, ['*']);
        \App\Models\Printer::withoutGlobalScopes()->forceCreate(['branch_id' => 1, 'name' => 'Cuisine', 'type' => 'network',
            'host' => '127.0.0.1', 'port' => 9100, 'station' => 'kitchen_hot', 'width_chars' => 42, 'status' => Status::ACTIVE]);
        $capteur = new class implements \App\Services\Hardware\PrinterTransport\PrinterTransportInterface {
            public array $papier = [];

            public function send(string $bytes, array $config): bool
            {
                $this->papier[] = $bytes;

                return true;
            }

            public function lastError(): ?string
            {
                return null;
            }
        };
        $this->app->instance(\App\Services\Hardware\PrinterTransport\PrinterTransportInterface::class, $capteur);
        $this->app->forgetInstance(\App\Services\Hardware\EscPosPrinterService::class);

        foreach (['Bol Frites', 'Sandwich 2 Viandes', 'Galette Cayenne 2', 'Sauce Algérienne', 'Tacos (L)'] as $nom) {
            if (! Item::query()->where('name', $nom)->exists()) {
                Item::forceCreate(['name' => $nom, 'slug' => Str::slug($nom).'-'.Str::random(6), 'item_category_id' => $cats['Sandwichs']->id,
                    'item_type' => 1, 'price' => 8.5, 'status' => Status::ACTIVE]);
            }
        }
        $t = ['customer_name' => 'Client', 'display_id' => '#R2', 'order_type' => 'delivery', 'total' => 9.0, 'items' => $items];
        $scan = $this->postJson('/api/admin/uber/photo/scan', ['photos' => [UploadedFile::fake()->createWithContent('r.json', json_encode($t, JSON_UNESCAPED_UNICODE))]])->assertOk();
        $this->postJson('/api/admin/uber/photo/'.$scan->json('id').'/confirm')->assertOk();
        $this->assertCount(1, $capteur->papier);
        $s = preg_replace('/\x1B[aEtd!@].|\x1D[!B].|\x1B-.|\x1DV.|\x1B\x40/s', '', $capteur->papier[0]);
        $papier = (string) preg_replace('/[\x00-\x09\x0B-\x1F]/', '', (string) iconv('CP858', 'UTF-8//IGNORE', (string) $s));

        return ['papier' => (string) preg_replace('/\s+/u', ' ', $papier), 'non_reconnus' => (int) $scan->json('articles_non_reconnus'), 'cuisson' => (string) $scan->json('apercu.cuisson')];
    }

    private static function ligne(string $titre, array $options = [], int $q = 1): array
    {
        return ['title' => $titre, 'quantity' => $q, 'options' => $options, 'note' => ''];
    }

    public static function produitsAbsentsDeLaCarte(): array
    {
        return [['Bol Poulet'], ['Chicken Wrap'], ['Tacos Poulet'], ['Sandwich Kebab'], ['Galette Poulet'], ['Frites Cheddar']];
    }

    /**
     * @test
     * @dataProvider produitsAbsentsDeLaCarte
     */
    public function un_produit_absent_de_la_carte_garde_son_nom_et_alerte(string $titre): void
    {
        $r = $this->imprimer([self::ligne($titre)]);

        $this->assertSame(1, $r['non_reconnus'], $r['papier']);
        $this->assertStringContainsStringIgnoringCase($titre, $r['papier']);
    }

    public static function produitsAvecHabillage(): array
    {
        return [['Menu sandwich Cayenne', 'CAY'], ['Sandwich Cayenne, Ultra GOURMAND et Original', 'CAY'],
            ['Tiramisu maison', 'Tiramisu'], ['Le Cheese Burger maison', 'CHEESE BURGER'],
            ['Menu burger Cheese Burger', 'CHEESE BURGER'], ['Burger Cayenne', 'CAY'], ['Galette Cayenne', 'GAL CAY']];
    }

    /**
     * @test
     * @dataProvider produitsAvecHabillage
     */
    public function un_habillage_uber_retrouve_toujours_le_produit(string $titre, string $attendu): void
    {
        $r = $this->imprimer([self::ligne($titre)]);

        $this->assertSame(0, $r['non_reconnus'], $r['papier']);
        $this->assertStringContainsString($attendu, $r['papier']);
    }

    public static function choixQuiDisparaissaient(): array
    {
        return [
            'tortilla après PAIN' => [['PAIN', '1x Tortilla'], 'Tortilla'],
            'cheddar payant après PAIN' => [['PAIN', '1x Galette', 'Suppléments', '1x Cheddar 0,90 €'], 'Cheddar'],
            'oeuf après PAIN' => [['PAIN', '1x Oeuf 1,00 €'], 'Oeuf'],
            'allergie après PAIN' => [['PAIN', 'Allergie au sésame'], 'Allergie au sésame'],
            'allergie sous VIANDE' => [['VIANDE', '1x Poulet', 'Allergie au lactose'], 'Allergie au lactose'],
            'cuisson sous VIANDE' => [['VIANDE', '1x Poulet', 'Bien cuit svp'], 'Bien cuit svp'],
            'allergie sous SAUCE' => [['SAUCE', 'Allergie au sésame'], 'Allergie au sésame'],
            'peu de sauce' => [['SAUCE', 'Pas trop de sauce'], 'Pas trop de sauce'],
            'cheddar sous SAUCE FRITES' => [['FORMULE', '1x Frites seules', 'SAUCE FRITES', '1x Cheddar 1,00 €'], 'Cheddar'],
            'supplément en capitales' => [['SUPPLÉMENT BACON'], 'BACON'],
            'galette de pommes de terre' => [['1x Galette pommes de terre 1,00 €'], 'Galette pommes de terre'],
        ];
    }

    /**
     * @test
     * @dataProvider choixQuiDisparaissaient
     */
    public function un_choix_du_ticket_se_lit_en_toutes_lettres(array $options, string $attendu): void
    {
        $r = $this->imprimer([self::ligne('Cayenne', $options)]);

        $this->assertStringContainsStringIgnoringCase($attendu, $r['papier']);
    }

    /** @test */
    public function un_texte_sous_viande_ne_divise_pas_la_cuisson(): void
    {
        $this->assertSame('2P', $this->imprimer([self::ligne('Cayenne', ['VIANDE', '1x Poulet', 'Allergie au lactose'])])['cuisson']);
    }

    /** @test */
    public function un_article_qui_ressemble_a_une_rubrique_n_est_pas_efface(): void
    {
        $r = $this->imprimer([self::ligne('Cayenne'), self::ligne('Supplément Cheddar'), self::ligne('Boisson 33cl', ['1x Coca-Cola'], 2)]);

        $this->assertStringContainsStringIgnoringCase('Cheddar', $r['papier']);
        $this->assertStringContainsString('2 x', $r['papier']);
    }

    /** @test */
    public function la_grande_frite_du_menu_n_est_pas_perdue(): void
    {
        $this->assertStringContainsString('2F', $this->imprimer([self::ligne('Cheese Burger', ['1x Menu (Grande Frites + Boisson)', '1x En menu'])])['cuisson']);
    }

    public static function rubriquesSansChoix(): array
    {
        return [['SUPPLÉMENTS BURGERS'], ['VOS SAUCES'], ['DESSERT'], ['SEUL OU EN MENU']];
    }

    /**
     * @test
     * @dataProvider rubriquesSansChoix
     */
    public function une_rubrique_lue_comme_article_sans_choix_n_est_pas_un_plat(string $rubrique): void
    {
        $r = $this->imprimer([self::ligne('Cayenne'), self::ligne($rubrique)]);

        $this->assertSame(0, $r['non_reconnus'], $r['papier']);
        $this->assertStringNotContainsStringIgnoringCase($rubrique, $r['papier']);
        $this->assertSame('', trim(str_replace('1P', '', $r['cuisson'])), $r['papier']);
    }

    /** @test */
    public function le_titre_singulier_d_une_categorie_reste_un_titre(): void
    {
        foreach (['SUPPLÉMENT BURGER', 'Suppléments Burgers'] as $titre) {
            $r = $this->imprimer([self::ligne('Cayenne', [$titre, '1x Cheddar 0,90 €'])]);
            $this->assertStringContainsString('Cheddar', $r['papier']);
            $this->assertStringNotContainsString('Burg', $r['papier'], $r['papier']);
            \App\Models\UberTicketCapture::query()->delete();
        }
    }

    /** @test */
    public function un_supplement_en_capitales_ne_devient_pas_une_sauce_fantome(): void
    {
        $r = $this->imprimer([self::ligne('Cayenne', ['SUPPLÉMENT FROMAGE'])]);

        $this->assertStringContainsStringIgnoringCase('SUPPLÉMENT FROMAGE', $r['papier']);
    }

    /** @test */
    public function un_pain_payant_reste_le_pain(): void
    {
        $this->assertStringContainsString('G | CAY', $this->imprimer([self::ligne('Cayenne', ['PAIN', '1x Galette 0,50 €'])])['papier']);
    }
}
