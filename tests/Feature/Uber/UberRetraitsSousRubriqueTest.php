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
 * [RETRAITS 2026-12-16] Depuis l'étiquetage par rubrique (2026-11-20), un « Sans oignons » imprimé sous SAUCE,
 * VIANDE ou PAIN DISPARAISSAIT du ticket cuisine ; sous SAUCE FRITES il devenait une sauce. En octobre, il
 * sortait toujours. Ce banc va jusqu'au papier : une consigne de retrait doit s'y lire sous TOUS les titres.
 */
class UberRetraitsSousRubriqueTest extends TestCase
{
    use RefreshDatabase;

    public static function retraits(): array
    {
        $cas = [];
        foreach (['SAUCE', 'SAUCE FRITES', 'CRUDITÉS', 'VIANDE', 'SUPPLÉMENTS', 'BOISSON', 'PAIN', 'SUPPLÉMENTS BURGERS'] as $titre) {
            foreach (['Sans oignons', 'Pas de tomate'] as $retrait) {
                $cas["$titre > $retrait"] = [$titre, $retrait];
            }
        }

        return $cas;
    }

    /**
     * @test
     * @dataProvider retraits
     */
    public function le_retrait_du_client_s_imprime_sous_tous_les_titres(string $titre, string $retrait): void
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

        $t = ['customer_name' => 'Client', 'display_id' => '#R1', 'order_type' => 'delivery', 'total' => 9.0, 'items' => [
            ['title' => 'Cayenne', 'quantity' => 1, 'note' => '', 'options' => [$titre, '1x Poulet', '1x '.$retrait]],
        ]];
        $scan = $this->postJson('/api/admin/uber/photo/scan', ['photos' => [UploadedFile::fake()->createWithContent('r.json', json_encode($t, JSON_UNESCAPED_UNICODE))]])->assertOk();
        $this->postJson('/api/admin/uber/photo/'.$scan->json('id').'/confirm')->assertOk();

        $this->assertCount(1, $capteur->papier);
        $s = preg_replace('/\x1B[aEtd!@].|\x1D[!B].|\x1B-.|\x1DV.|\x1B\x40/s', '', $capteur->papier[0]);
        $papier = (string) preg_replace('/[\x00-\x09\x0B-\x1F]/', '', (string) iconv('CP858', 'UTF-8//IGNORE', (string) $s));
        $plat = (string) preg_replace('/\s+/u', ' ', $papier);

        $this->assertStringContainsString($retrait, $plat, $papier);
        $this->assertDoesNotMatchRegularExpression('/FRITES : (SAN|PAS)|CRUDITÉS :|SUPPLÉMENTS|SAUCE :|BOISSON :/u', $plat, $papier);
    }
}
