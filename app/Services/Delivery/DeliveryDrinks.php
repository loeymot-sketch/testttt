<?php

namespace App\Services\Delivery;

use App\Models\Order;
use App\Services\Hardware\KitchenBundledAddonCollapser;
use App\Services\Hardware\KitchenTicketSymbolicFormatter;

/**
 * [BOISSONS LIVREUR 2026-12-01 · propriétaire : « sur chaque commande, qu'il y ait les boissons, pour que le livreur n'oublie pas de
 * vérifier qu'il les a »] Les boissons d'une commande, lues EXACTEMENT comme la cuisine les lit (même collapse des formules, mêmes
 * règles de reconnaissance) pour qu'une boisson visible en cuisine soit visible sur l'écran du livreur — et jamais deux fois.
 *
 * Trois endroits où une boisson se cache, comme sur le ticket cuisine :
 *  - une ligne BOISSON commandée seule (« Coca-Cola 33cl ») ;
 *  - la ligne « BOISSON: Hawaï 33cl » écrite dans la consigne d'une formule (cas réel : la caisse ne scelle aucun addon) ;
 *  - un addon « boisson » du snapshot de composition, ou « Formule : … (Hawaï 33cl) » dans la consigne de la borne.
 * Dans une même ligne, une boisson trouvée par plusieurs voies ne compte qu'UNE fois ; sur la commande, les mêmes boissons se cumulent.
 */
final class DeliveryDrinks
{
    public function __construct(
        private readonly KitchenTicketSymbolicFormatter $symbolic = new KitchenTicketSymbolicFormatter(),
        private readonly KitchenBundledAddonCollapser $collapser = new KitchenBundledAddonCollapser(),
    ) {
    }

    /**
     * @return list<array{qty: int, name: string}> triées par nom ; vide si la commande n'a aucune boisson
     */
    public function forOrder(Order $order): array
    {
        $totals = [];
        foreach ($this->collapser->collapse($order->orderItems ?? collect()) as $line) {
            $qty = max(1, (int) ($line->quantity ?? 1));
            foreach ($this->namesOf($line) as $name => $perUnit) {
                $key = mb_strtolower($name);
                $totals[$key] ??= ['qty' => 0, 'name' => $name];
                $totals[$key]['qty'] += $perUnit * $qty;
            }
        }
        usort($totals, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return array_values($totals);
    }

    /** « 2× Coca-Cola 33cl · 1× Fanta » — pour un libellé court (panneau de la caisse, ticket). */
    public static function label(array $drinks): string
    {
        return implode(' · ', array_map(fn (array $d) => $d['qty'].'× '.$d['name'], $drinks));
    }

    /** @return array<string,int> nom => quantité PAR EXEMPLAIRE de la ligne */
    private function namesOf(object $line): array
    {
        $name = trim((string) ($line->manual_label ?? $line->name ?? optional($line->orderItem ?? null)->name ?? ''));
        $snap = is_array($line->composition_snapshot ?? null) ? $line->composition_snapshot : [];
        $instruction = (string) ($line->instruction ?? '');

        // Un supplément libre ou une formule ne sont pas des boissons ; seul le produit boisson lui-même l'est.
        if ($name !== '' && ! $this->symbolic->isMenuItem($name) && $this->symbolic->isDrinkItem($name)) {
            return [$name => 1];
        }

        $found = [];
        $add = function (string $drink, int $q = 1) use (&$found): void {
            $drink = trim($drink);
            if ($drink === '' || $this->symbolic->isMenuItem($drink)) {
                return;
            }
            $key = mb_strtolower($drink);
            // La même boisson trouvée par deux voies dans UNE ligne n'est comptée qu'une fois (le maximum fait foi).
            $found[$key] = ['name' => $drink, 'qty' => max($found[$key]['qty'] ?? 0, $q)];
        };

        $formule = [];
        foreach ($this->symbolic->drinkLines($snap) as $row) {          // « 1 Coca-Cola 33cl » — deux lignes identiques = 2
            if (preg_match('/^(\d+)\s+(.+)$/u', $row, $m)) {
                $cle = mb_strtolower(trim($m[2]));
                $formule[$cle] = ['nom' => trim($m[2]), 'q' => ($formule[$cle]['q'] ?? 0) + (int) $m[1]];
            }
        }
        foreach ($formule as $f) {
            $add($f['nom'], $f['q']);
        }
        foreach (preg_split('/\R/u', $instruction) ?: [] as $ln) {      // « BOISSON: Hawaï 33cl »
            if (preg_match('/^\s*(?:↳\s*)?boissons?(?:\s+menu)?\s*:\s*(.+?)\s*\.?\s*$/iu', $ln, $m)) { // « BOISSON: X » (caisse), « Boisson menu: X » (site)
                // « Boisson : pas de glaçons, allergie » n'est pas une canette ; « Coca sans sucre » en reste une.
                if (preg_match(\App\Services\Hardware\KitchenTicketSymbolicFormatter::CONSIGNE_BOISSON_RE, $m[1]) && ! $this->symbolic->isDrinkItem($m[1])) {
                    continue;
                }
                $add($m[1]);
            }
        }
        foreach ($this->symbolic->formuleDrinkNames($instruction) as $drink) { // « Formule : … (Hawaï 33cl) »
            $add($drink);
        }

        $out = [];
        foreach ($found as $d) {
            $out[$d['name']] = $d['qty'];
        }

        return $out;
    }
}
