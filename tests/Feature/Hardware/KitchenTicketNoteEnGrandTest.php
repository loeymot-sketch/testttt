<?php

namespace Tests\Feature\Hardware;

use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Hardware\EscPosCommandBuilder;
use App\Services\Hardware\OrderReceiptEscPosRenderer;
use Tests\TestCase;

/**
 * [NOTES-EN-GRAND 2026-10-19 · owner] « Quand on met une note (ex. : pas d'œuf dans la formule),
 * c'est toujours écrit très fin sur la cuisine, et on oublie de la lire. »
 *
 * La note du client sort sur le ticket cuisine en GRAS et en DOUBLE TAILLE (comme la ligne
 * produit), jamais plus petite que le reste, et jamais coupée en largeur.
 */
class KitchenTicketNoteEnGrandTest extends TestCase
{
    private function order(string $instruction): Order
    {
        $oi = (new OrderItem)->forceFill([
            'quantity' => 1, 'total_price' => 8.9, 'tax_rate' => 10, 'tax_name' => 'TVA', 'tax_type' => 1, 'tax_amount' => 0.8,
            'instruction' => $instruction,
            'composition_snapshot' => ['lines' => [['attribute_name' => 'Sauce (1ère Gratuite)', 'variation_name' => 'Algérienne']], 'extras' => [], 'addons' => []],
        ]);
        $oi->name = 'Tacos M';
        $order = (new Order)->forceFill([
            'order_serial_no' => 'TEST-NOTE', 'queue_number' => 'A0042', 'order_type' => \App\Enums\OrderType::TAKEAWAY,
            'subtotal' => 8.9, 'total' => 8.9, 'pos_payment_method' => 1, 'order_datetime' => '2026-10-19 12:00:00', 'fiscal_sequence_no' => 3002,
        ]);
        $order->setRelation('branch', (new Branch)->forceFill(['name' => 'Le Cayenne', 'address' => 'x', 'phone' => '+33600000000']));
        $order->setRelation('user', null);
        $order->setRelation('orderItems', collect([$oi]));

        return $order;
    }

    private function bytes(Order $o, int $width = 48): string
    {
        return app(OrderReceiptEscPosRenderer::class)->renderKitchenTicket($o, ['width_chars' => $width]);
    }

    /** Une ligne de note = « deux espaces, bande inversée [ espace + texte + espace ] ». */
    private static function bande(string $texte): string
    {
        return '  '.EscPosCommandBuilder::invert(true).' '.$texte.' '.EscPosCommandBuilder::invert(false);
    }

    /**
     * [OWNER 2026-11-22 · « les instructions spéciales en blanc sur un cadre rouge, 20 % plus grand »]
     * La note sort sur une BANDE INVERSÉE (blanc sur noir : une thermique n'imprime pas de rouge), largeur ×2
     * et hauteur ×3 — l'imprimante ne sait faire que des multiples entiers, ×3 est le cran juste au-dessus de 2×2.
     */
    public function test_la_note_du_client_sort_en_bande_inversee_grande_et_grasse(): void
    {
        $b = $this->bytes($this->order('[sans oeuf]'));

        $this->assertStringContainsString(
            EscPosCommandBuilder::textSize(2, 3).EscPosCommandBuilder::bold(true).self::bande('[sans oeuf]'),
            $b,
            'la note doit être ouverte en 2×3 + gras, puis imprimée sur une bande inversée'
        );
        $this->assertStringNotContainsString('** [sans', $b, 'le cadre inversé remplace le préfixe « ** »');
    }

    public function test_le_style_est_referme_apres_la_note(): void
    {
        $b = $this->bytes($this->order('[sans oeuf]'));
        $apres = substr($b, (int) strpos($b, 'sans oeuf'));

        $this->assertStringContainsString(EscPosCommandBuilder::bold(false).EscPosCommandBuilder::doubleSize(false), $apres, 'le gras et la double taille doivent être refermés');
        $this->assertStringContainsString(EscPosCommandBuilder::invert(false), substr($apres, 0, 40), 'la bande inversée doit être refermée sur la ligne même');
    }

    public function test_une_note_longue_est_enroulee_jamais_coupee_en_double_largeur(): void
    {
        $note = 'sans oeuf dans la formule il y en a deja dans le sandwich merci beaucoup';
        $b = $this->bytes($this->order("[$note]"), 42);

        // En double largeur une ligne tient 21 caractères sur 42 colonnes : deux espaces d'indentation,
        // un espace de chaque côté du texte, donc 17 caractères de note au plus par bande.
        foreach (explode(' ', $note) as $mot) {
            $this->assertStringContainsString($mot, $b, "le mot « $mot » de la note doit être imprimé");
        }
        // Pas de drapeau /u : ce sont des OCTETS d'imprimante (CP858) — « Algérienne » n'y est pas
        // de l'UTF-8 valide, et une regex Unicode échouerait sur tout le ticket sans rien dire.
        preg_match_all('/  \x1DB\x01 (.*?) \x1DB\x00/s', $b, $m);
        $this->assertNotEmpty($m[1], 'la note doit sortir en bandes inversées');
        foreach ($m[1] as $texte) {
            $this->assertLessThanOrEqual(17, mb_strlen($texte), "bande trop large en double taille : « $texte »");
        }
        $this->assertGreaterThan(1, count($m[1]), 'une note longue fait plusieurs bandes');
    }

    public function test_sans_note_aucune_bande_en_plus(): void
    {
        $avec = $this->bytes($this->order('[sans oeuf]'));
        $sans = $this->bytes($this->order(''));

        // « *** EMPORTER *** » de l'en-tête contient « ** » : on cherche l'ANCIEN préfixe de note.
        $this->assertStringNotContainsString('  ** ', $sans);
        $this->assertGreaterThan(substr_count($sans, EscPosCommandBuilder::textSize(2, 3)), substr_count($avec, EscPosCommandBuilder::textSize(2, 3)));
        $this->assertGreaterThan(substr_count($sans, EscPosCommandBuilder::invert(true)), substr_count($avec, EscPosCommandBuilder::invert(true)));
    }
}
