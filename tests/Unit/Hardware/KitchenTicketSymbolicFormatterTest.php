<?php

namespace Tests\Unit\Hardware;

use App\Services\Hardware\KitchenTicketSymbolicFormatter;
use PHPUnit\Framework\TestCase;

/**
 * [KITCHEN-SYMBOLS 2026-06-28] PHP twin of resources/js/helpers/kdsSymbolic.js.
 * The printed kitchen ticket and the KDS screen MUST produce identical symbolic
 * lines — these cases mirror tests/js/kdsSymbolic.spec.js one-for-one.
 */
class KitchenTicketSymbolicFormatterTest extends TestCase
{
    private KitchenTicketSymbolicFormatter $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = new KitchenTicketSymbolicFormatter;
    }

    public function test_sandwich_main_line(): void
    {
        $snap = [
            'lines' => [
                ['attribute_name' => 'Pain', 'variation_name' => 'Galette'],
                ['attribute_name' => 'Viande 1', 'variation_name' => 'Poulet mariné'],
                ['attribute_name' => 'Sauce', 'variation_name' => 'Samouraï'],
            ],
            'extras' => [
                ['extra_name' => 'Salade'],
                ['extra_name' => 'Tomate'],
                ['extra_name' => 'Oignon'],
            ],
        ];
        $this->assertSame('G | SANDWICH | P | STO | SAM', $this->f->mainLine('Sandwich', $snap));
    }

    public function test_tacos_main_line_with_default_support(): void
    {
        $snap = [
            'lines' => [
                ['attribute_name' => 'Viande 1', 'variation_name' => 'Viande Hachée'],
                ['attribute_name' => 'Sauce', 'variation_name' => 'Mayonnaise'],
            ],
        ];
        // [MEGA-BORNE 2026-07-22] Un tacos ne montre PAS la taille (le nombre de viandes porte l'info).
        $this->assertSame('Tacos | K | MAY', $this->f->mainLine('Tacos M', $snap));
    }

    /**
     * [OWNER SANDWICH-CLASSIQUE 2026-08-12] Le clone sans mélange fromager du Cayenne n'affiche
     * AUCUN nom produit en cuisine — juste le support (S) et la viande — contrairement au Cayenne
     * lui-même (CAY), inchangé. Jumeau : tests/js/kdsSymbolic.spec.js.
     */
    public function test_sandwich_classique_shows_support_and_meat_only(): void
    {
        $snap = [
            'lines' => [
                ['attribute_name' => 'Viande 1', 'variation_name' => 'Poulet mariné'],
                ['attribute_name' => 'Sauce', 'variation_name' => 'Algérienne'],
            ],
        ];
        $this->assertSame('S | P | ALG', $this->f->mainLine('Sandwich Classique', $snap));
        $this->assertSame('G | P | ALG', $this->f->mainLine('Galette Classique', $snap));
        // Le Cayenne original reste INCHANGÉ (pas de S, code produit CAY conservé).
        $this->assertSame('CAY | P | ALG', $this->f->mainLine('Cayenne', $snap));
    }

    public function test_two_meats_space_joined(): void
    {
        $snap = [
            'lines' => [
                ['attribute_name' => 'Viande 1', 'variation_name' => 'Viande Hachée'],
                ['attribute_name' => 'Viande 2', 'variation_name' => 'Poulet mariné'],
                ['attribute_name' => 'Sauce', 'variation_name' => 'Curry'],
            ],
        ];
        // [MEGA-BORNE 2026-07-22] Plus de « L » : les 2 viandes (K P) portent l'info de taille.
        $this->assertSame('Tacos | K P | CURY', $this->f->mainLine('Tacos L', $snap));
    }

    public function test_crudites_canonical_order(): void
    {
        $snap = [
            'lines' => [['attribute_name' => 'Sauce', 'variation_name' => 'Blanche']],
            'extras' => [['extra_name' => 'Oignon'], ['extra_name' => 'Salade']],
        ];
        $this->assertSame('SANDWICH | SO | BL', $this->f->mainLine('Sandwich', $snap));
    }

    public function test_meat_not_dropped_when_attribute_name_null(): void
    {
        $snap = [
            'lines' => [
                ['attribute_name' => null, 'variation_name' => 'Poulet mariné'],
                ['attribute_name' => 'Sauce', 'variation_name' => 'Mayonnaise'],
            ],
        ];
        // [MEGA-BORNE 2026-07-22] tacos → pas de taille ; la viande (P) survit malgré attribute_name null.
        $this->assertSame('Tacos | P | MAY', $this->f->mainLine('Tacos M', $snap));
    }

    public function test_drink_is_just_the_name(): void
    {
        $this->assertSame('COC', $this->f->mainLine('Coca 33cl', []));
    }

    public function test_supplement_lines_exclude_crudites(): void
    {
        $snap = [
            'extras' => [
                ['extra_name' => 'Salade'],
                ['extra_name' => 'Cheddar'],
                ['extra_name' => 'Œuf', 'quantity' => 2],
            ],
        ];
        $this->assertSame(['+ Cheddar', '+ Œuf ×2'], $this->f->supplementLines($snap));
    }

    public function test_clean_instruction_drops_compo_blob_keeps_free_note(): void
    {
        // pos-wizard.js (frozen) writes: line0 = PRODUCT NAME, line1 = compo blob,
        // then free notes. The symbolic Line 1 already carries the compo → drop it.
        $raw = "TACOS L\nViandes : Poulet Sauce : Samouraï\n[Sans oignon]\nBien cuit";
        $this->assertSame("[Sans oignon]\nBien cuit", $this->f->cleanInstruction($raw, 'Tacos L'));
        $this->assertSame('', $this->f->cleanInstruction("SANDWICH\nSauce : Blanche", 'Sandwich'));
    }

    public function test_clean_instruction_drops_standalone_viandes_en_plus_line(): void
    {
        // [VIANDE-TICKET 2026-08-03] La caisse single-page émet une ligne dédiée
        // « Viandes en plus : X » pour que le ticket cuisine NOMME la viande payée.
        // Repliée dans « + Viande supplémentaire : X » → jamais gardée en note (doublon).
        $raw = "TACOS L\nViandes : Poulet mariné, +Kefta - Salade\nViandes en plus : Kefta";
        $this->assertSame('', $this->f->cleanInstruction($raw, 'Tacos L'));
        // Miroir sauce : ligne seule « Sauces en plus : … » également repliée.
        $this->assertSame('', $this->f->cleanInstruction("TACOS M\nSauces en plus : Andalouse", 'Tacos M'));
        // La note libre qui suit survit.
        $this->assertSame('Bien cuit', $this->f->cleanInstruction("TACOS L\nViandes en plus : Kefta\nBien cuit", 'Tacos L'));
    }

    public function test_clean_instruction_mono_line_borne_keeps_colocated_client_note(): void
    {
        // [RED 2026-08-03 P1 FOOD-SAFETY] La borne/web écrivent TOUT sur UNE ligne
        // (join '. ') : la note client — dont une ALLERGIE — partage la ligne avec les
        // marqueurs « Viandes/Sauces en plus : ». On STRIPPE le segment replié, jamais
        // la ligne entière : l'allergie reste visible en cuisine.
        $raw = 'ALLERGIE ARACHIDE — sans cacahuète. Viandes en plus : Tenders, Nuggets. Sauces en plus : Algérienne';
        $out = $this->f->cleanInstruction($raw, 'Tacos L');
        $this->assertStringContainsString('ALLERGIE ARACHIDE', $out);
        $this->assertStringNotContainsString('en plus', $out);
        // Note après le marqueur (séparateur '|' legacy) : conservée aussi.
        $out2 = $this->f->cleanInstruction('Sauces en plus : Ketchup | ZZ-TEST bien cuit', 'Cayenne');
        $this->assertStringContainsString('bien cuit', $out2);
        $this->assertStringNotContainsString('Ketchup', $out2);
    }

    /** Couverture EXHAUSTIVE du vrai menu Le Cayenne : chaque valeur → symbole attendu. */
    public function test_every_real_menu_value_maps_to_expected_symbol(): void
    {
        $meats = [
            'Mexicanos' => 'Mex', 'Cordon Bleu' => 'Cordon', 'Viande Hachée' => 'K',
            'Nuggets' => 'Nug', 'Tenders' => 'Tender', 'Fricadelle' => 'Frec', 'Poulet mariné' => 'P',
            // [OWNER 2026-07-31] Le Cayenne « Mixte » (hachée + poulet) affiche les DEUX lettres,
            // poulet en tête → « P K » (avant : « K » seul). Cuisine voit qu'il y a 2 viandes.
            'Mixte (hachée + poulet)' => 'P K',
        ];
        foreach ($meats as $name => $sym) {
            $this->assertSame($sym, $this->f->meatSymbol($name), "viande $name");
        }
        $sauces = [
            'Mayonnaise' => 'MAY', 'Ketchup' => 'KTP', 'Blanche' => 'BL', 'Hannibal' => 'HAN',
            'Samouraï' => 'SAM', 'Algérienne' => 'ALG', 'Andalouse' => 'AND', 'Curry' => 'CURY',
            'Barbecue' => 'BBQ', 'Harissa' => 'HH', 'Fromagère maison' => 'FRO', 'Spicy maison' => 'SPI',
        ];
        $seen = [];
        foreach ($sauces as $name => $sym) {
            $this->assertSame($sym, $this->f->sauceSymbol($name), "sauce $name");
            $seen[$sym] = ($seen[$sym] ?? 0) + 1;
        }
        $this->assertSame('X', $this->f->sauceSymbol('Sans sauce'));
        $this->assertSame('X', $this->f->sauceSymbol('Sans sauces'));
        // Les 12 sauces produisent 12 symboles DISTINCTS (pas de collision en cuisine).
        $this->assertCount(12, $seen, 'collision de symboles sauce');
        foreach (['Salade' => 'S', 'Tomate' => 'T', 'Oignon' => 'O'] as $name => $sym) {
            $this->assertSame($sym, $this->f->cruditeSymbol($name), "crudité $name");
        }
        $this->assertSame('S', $this->f->supportSymbol('Pain'));
        $this->assertSame('G', $this->f->supportSymbol('Galette'));
    }

    public function test_paid_supplement_named_like_a_crudite_is_not_folded(): void
    {
        // "Oignons frits" (0,90€ supplement) must NOT collapse into the crudités slot
        // like the free "Oignon" garniture, and must appear as a paid line.
        $snap = [
            'lines' => [['attribute_name' => 'Sauce', 'variation_name' => 'Mayonnaise']],
            'extras' => [
                ['extra_name' => 'Salade', 'unit_price' => 0],
                ['extra_name' => 'Oignon', 'unit_price' => 0],
                ['extra_name' => 'Oignons frits', 'unit_price' => 0.90],
            ],
        ];
        // crudités = S + O (free garnitures only), NOT a 2nd O from "Oignons frits".
        $this->assertSame('SANDWICH | SO | MAY', $this->f->mainLine('Sandwich', $snap));
        $this->assertSame(['+ Oignons frits'], $this->f->supplementLines($snap));
    }

    public function test_frites_sauce_symbol_from_instruction(): void
    {
        // Owner: la sauce frites du menu s'affiche en SYMBOLE, pas en nom.
        $this->assertSame('AND', $this->f->fritesSauceSymbol("** + Menu (Frites + Boisson)\n↳ Sauce frites: Andalouse"));
        $this->assertSame('ALG', $this->f->fritesSauceSymbol('Sauce frites : Algérienne'));
        $this->assertSame('', $this->f->fritesSauceSymbol('Bien cuit svp'));
    }

    public function test_frites_sauce_symbol_lists_all_sauces(): void
    {
        // [MULTIFRITES 2026-07-18] owner : le client peut prendre PLUSIEURS sauces frites
        // (gratuites). Le ticket cuisine + le KDS doivent les montrer TOUTES, pas seulement
        // la 1ère. « Sauce frites : Ketchup, Mayonnaise » → « KTP MAY » (ordre de sélection
        // préservé — jamais l'ordre de la table de symboles).
        $this->assertSame('KTP MAY', $this->f->fritesSauceSymbol('Sauce frites : Ketchup, Mayonnaise'));
        $this->assertSame('AND ALG', $this->f->fritesSauceSymbol("Menu (Frites + Boisson)\n↳ Sauce frites: Andalouse, Algérienne"));
        // Rétro-compat STRICTE : 1 seule sauce = symbole unique comme avant.
        $this->assertSame('ALG', $this->f->fritesSauceSymbol('Sauce frites : Algérienne'));
    }

    public function test_clean_instruction_drops_menu_and_frites_sauce_lines(): void
    {
        // Le menu + la sauce frites sont représentés par la ligne « MENU : SYM »,
        // donc on les retire de l'instruction cuisine (anti double-menu / verbeux).
        $raw = "TACOS L\nViandes : Poulet\n+ Menu (Frites + Boisson) (+2,50€)\n↳ Sauce frites: Andalouse\n[Sans oignon]";
        $this->assertSame('[Sans oignon]', $this->f->cleanInstruction($raw, 'Tacos L'));
    }

    public function test_is_menu_item(): void
    {
        $this->assertTrue($this->f->isMenuItem('Menu (Frites + Boisson)'));
        $this->assertTrue($this->f->isMenuItem('Formule midi'));
        $this->assertFalse($this->f->isMenuItem('Cayenne'));
        // [SYNC-BORNE 2026-07-01] Un VRAI produit dont le nom contient "menu"
        // (Menu Enfant Burger/Nuggets) ne doit PAS se réduire à « MENU » : la cuisine
        // doit pouvoir distinguer le Burger des Nuggets. Seul l'ADDON menu/formule se réduit.
        $this->assertFalse($this->f->isMenuItem('Menu Enfant Burger'), 'Menu Enfant Burger doit garder son identité');
        $this->assertFalse($this->f->isMenuItem('Menu Enfant Nuggets'), 'Menu Enfant Nuggets doit garder son identité');
    }

    public function test_clean_instruction_strips_price_annotations(): void
    {
        // Cuisine = ZÉRO prix, quel que soit le format : (+2,00 €), (+2,50), (+€1.00).
        // [OWNER 2026-08-19] L'échantillon était « + Boisson Seule » : depuis que le badge REND
        // les formules revendiquées (MENU / FRITES / BOISSON), cette ligne-là est retirée des
        // notes — la garder l'afficherait deux fois (constaté sur la commande réelle 5135).
        // On garde ici un supplément PAYANT, qui reste bien une note : c'est le retrait du PRIX
        // que ce test verrouille, pas la survie d'une revendication de formule.
        $this->assertSame('+ Cheddar', $this->f->cleanInstruction("TACOS M\n+ Cheddar (+2,00 €)", 'Tacos M'));
        $this->assertSame('+ Extra', $this->f->cleanInstruction("X\n+ Extra (+2,50)", 'X'));
        $this->assertSame('', $this->f->cleanInstruction("TACOS M\n+ Boisson Seule (+2,00 €)", 'Tacos M'), 'rendue par le badge BOISSON');
        // € AVANT le nombre + décimale point (vrai cas commande #4509).
        $out = $this->f->cleanInstruction("TACOS\nViandes : Poulet Sauce : Algérienne\n↳ Grande Portion (+€1.00)\n↳ Cheddar Fondu (+€1.00)", 'Tacos');
        $this->assertStringNotContainsString('€', $out, 'aucun € en cuisine');
        $this->assertStringNotContainsString('1.00', $out);
        $this->assertStringNotContainsString('TACOS', $out, 'nom produit échoé retiré');
        $this->assertStringContainsString('Grande Portion', $out);
        $this->assertStringContainsString('Cheddar Fondu', $out);
    }

    public function test_menu_line(): void
    {
        // [CLUSTER-2 2026-07-11] Formule complète → MENU ; formule PARTIELLE distinguée :
        // frites seules → FRITES (+1,50), boisson seule → BOISSON (+1,00). Le cuisinier
        // ne doit PAS servir la formule entière quand le client n'a payé qu'une partie.
        $full = ['addons' => [['addon_name' => 'Menu (Frites + Boisson)', 'role' => 'menu_full']]];
        $this->assertSame('MENU', $this->f->menuLine($full));

        $formule = ['addons' => [['addon_name' => 'Menu', 'role' => 'menu_formule']]];
        $this->assertSame('MENU', $this->f->menuLine($formule));

        $fritesMenu = ['addons' => [['addon_name' => 'Frites Moyennes', 'role' => 'menu_frites']]];
        $this->assertSame('FRITES', $this->f->menuLine($fritesMenu));

        $boissonMenu = ['addons' => [['addon_name' => 'Coca 33cl', 'role' => 'menu_boisson']]];
        $this->assertSame('BOISSON', $this->f->menuLine($boissonMenu));

        $frites = ['addons' => [['addon_name' => 'Frites', 'role' => null]]];
        $this->assertSame('F', $this->f->menuLine($frites));

        $this->assertSame('', $this->f->menuLine([]));
    }

    public function test_drink_lines_reject_formule_container_keep_real_drink(): void
    {
        // [CLUSTER-6 2026-07-11] role 'menu_boisson' portant le NOM DU CONTENEUR de
        // formule (« Menu (Frites + Boisson) ») n'est PAS une boisson → aucune ligne.
        $container = ['addons' => [['addon_name' => 'Menu (Frites + Boisson)', 'role' => 'menu_boisson', 'quantity' => 1]]];
        $this->assertSame([], $this->f->drinkLines($container));

        // Une vraie boisson (role drink ou menu_boisson) reste émise.
        $real = ['addons' => [['addon_name' => 'Coca 33cl', 'role' => 'menu_boisson', 'quantity' => 1]]];
        $this->assertSame(['1 Coca 33cl'], $this->f->drinkLines($real));

        $drink = ['addons' => [['addon_name' => 'Boisson Seule', 'role' => 'drink', 'quantity' => 2]]];
        $this->assertSame(['2 Boisson Seule'], $this->f->drinkLines($drink));
    }
}
