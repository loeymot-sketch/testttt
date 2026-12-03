<?php

namespace App\Services\Orders;

/**
 * LE NUMÉRO QUE VOIT LE CLIENT EN LIGNE — un « ticket » à 5 chiffres tiré comme au hasard (propriétaire, 2026-12-02 :
 * « pour les clients, ça n'affiche pas le numéro de la commande, juste un ticket avec un numéro au hasard ; pour nous,
 * pour le suivi en cuisine, c'est mieux d'afficher les numéros »).
 *
 * Notre numéro de file (A0063…) et la série (date + identifiant) se SUIVENT : un client y lit combien de commandes sont
 * passées. Ce code ne se suit pas.
 *
 * ── COMMENT ─────────────────────────────────────────────────────────────────────────────────────────────────────
 * Permutation de Feistel à clé (APP_KEY) sur le domaine 300 × 300 = 90 000 : BIJECTIVE (deux commandes distantes de
 * moins de 90 000 identifiants n'ont jamais le même code, donc pas de confusion au comptoir), stable (même commande →
 * même code, sans colonne en base), et illisible sans la clé. Ce n'est pas un secret d'accès : seulement un affichage.
 *
 * Ne concerne que les commandes passées À DISTANCE (site, application) : à la borne et au comptoir, le client est appelé
 * par son numéro de file sur l'écran des numéros.
 */
final class CustomerTicketCode
{
    public const SURFACES = ['web', 'delivery', 'mobile', 'app'];

    private const DEMI = 300;

    public static function forOrder(?object $order): ?string
    {
        if (! $order || ! in_array(strtolower((string) ($order->source_surface ?? '')), self::SURFACES, true)) {
            return null;
        }
        $id = (int) ($order->id ?? 0);

        return $id > 0 ? self::forId($id) : null;
    }

    public static function forId(int $id): string
    {
        $n = $id % (self::DEMI * self::DEMI);
        $gauche = intdiv($n, self::DEMI);
        $droite = $n % self::DEMI;
        $cle = (string) config('app.key', 'cle-de-repli');

        for ($tour = 0; $tour < 4; $tour++) {
            $f = hexdec(substr(hash_hmac('sha256', $tour . ':' . $droite, $cle), 0, 7));
            [$gauche, $droite] = [$droite, ($gauche + $f) % self::DEMI];
        }

        return 'T-' . (10000 + $gauche * self::DEMI + $droite);
    }
}
