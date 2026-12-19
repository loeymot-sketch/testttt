<?php

namespace Tests\Unit\Delivery;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Delivery\DeliveryDrinks;
use PHPUnit\Framework\TestCase;

/**
 * [BOISSONS LIVREUR 2026-12-01 · propriétaire] « Chaque commande doit montrer ses boissons au livreur, pour qu'il n'oublie pas de
 * vérifier qu'il les a. » Formes réelles de la caisse, de la borne et du site.
 */
class DeliveryDrinksTest extends TestCase
{
    private function line(string $name, string $instruction = '', int $qty = 1, array $snapshot = []): OrderItem
    {
        $oi = (new OrderItem)->forceFill(['quantity' => $qty, 'instruction' => $instruction, 'composition_snapshot' => $snapshot + ['addons' => []]]);
        $oi->name = $name;

        return $oi;
    }

    private function order(OrderItem ...$items): Order
    {
        $o = new Order();
        $o->setRelation('orderItems', collect($items));

        return $o;
    }

    private function drinks(OrderItem ...$items): array
    {
        return (new DeliveryDrinks())->forOrder($this->order(...$items));
    }

    public function test_a_drink_ordered_alone_is_listed_with_its_quantity(): void
    {
        $this->assertSame([['qty' => 2, 'name' => 'Coca-Cola 33cl']], $this->drinks($this->line('Coca-Cola 33cl', '', 2)));
    }

    public function test_the_drink_written_in_a_formula_instruction_is_listed(): void
    {
        $r = $this->drinks($this->line('Menu (Frites + Boisson)', "Sauce frites: Mayonnaise\nBOISSON: Hawaï 33cl"));

        $this->assertSame([['qty' => 1, 'name' => 'Hawaï 33cl']], $r);
    }

    public function test_the_kiosk_formula_sentence_is_read_too(): void
    {
        $r = $this->drinks($this->line('Menu complet', 'Pain : Pain. Formule : Menu complet (frites + boisson) (Coca-Cola 33cl). Sauce frites : Algérienne'));

        $this->assertSame([['qty' => 1, 'name' => 'Coca-Cola 33cl']], $r, 'le libellé « frites + boisson » n\'est pas une boisson');
    }

    public function test_a_drink_addon_of_the_snapshot_counts_once_even_if_the_instruction_repeats_it(): void
    {
        $snap = ['addons' => [['role' => 'menu_boisson', 'addon_name' => 'Fanta 33cl', 'quantity' => 1]]];

        $r = $this->drinks($this->line('Menu (Frites + Boisson)', 'BOISSON: Fanta 33cl', 1, $snap));

        $this->assertSame([['qty' => 1, 'name' => 'Fanta 33cl']], $r);
    }

    public function test_drinks_of_two_identical_formulas_add_up_across_the_order(): void
    {
        $r = $this->drinks(
            $this->line('Menu (Frites + Boisson)', 'BOISSON: Coca-Cola 33cl', 2),
            $this->line('Coca-Cola 33cl', '', 1),
            $this->line('Menu (Frites + Boisson)', 'BOISSON: Orangina 33cl', 1),
        );

        $this->assertSame([['qty' => 3, 'name' => 'Coca-Cola 33cl'], ['qty' => 1, 'name' => 'Orangina 33cl']], $r);
    }

    public function test_food_desserts_and_sauces_are_never_drinks(): void
    {
        $r = $this->drinks(
            $this->line('Tacos Cayenne', "Sauce : Algérienne\n+ Menu (Frites + Boisson)"),
            $this->line('Tiramisu'),
            $this->line('Frites'),
        );

        $this->assertSame([], $r);
    }

    public function test_the_label_is_short_and_readable(): void
    {
        $this->assertSame('2× Coca-Cola 33cl · 1× Fanta', DeliveryDrinks::label([['qty' => 2, 'name' => 'Coca-Cola 33cl'], ['qty' => 1, 'name' => 'Fanta']]));
        $this->assertSame('', DeliveryDrinks::label([]));
    }
}
