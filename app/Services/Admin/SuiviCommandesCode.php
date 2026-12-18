<?php

namespace App\Services\Admin;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * [SUIVI COMMANDES 2026-12-18] Code PIN de l'espace du patron.
 *
 *  • Le code est vérifié ICI, côté serveur, contre une empreinte bcrypt (table `suivi_commandes_pin`).
 *    Le navigateur ne connaît jamais le code et ne décide de rien : sans jeton valide, l'API ne rend AUCUN chiffre.
 *  • Essais limités : 5 erreurs par compte → verrouillage 10 minutes (même un faux code « presque bon » compte).
 *  • Le jeton est lié au COMPTE qui a saisi le code, dure 15 minutes d'inactivité, et se retire au verrouillage.
 *    Un jeton volé ne sert pas à un autre compte.
 */
class SuiviCommandesCode
{
    public const ESSAIS_MAX = 5;
    public const BLOCAGE_SECONDES = 600;
    public const DUREE_JETON_SECONDES = 900;

    private function cleLimite(int $userId): string
    {
        return 'suivi-commandes-code:' . $userId;
    }

    private function cleJeton(string $jeton): string
    {
        return 'suivi-commandes-jeton:' . hash('sha256', $jeton);
    }

    /** @return array{ok:bool, jeton?:string, expire_en?:int, restants?:int, attente?:int, sans_code?:bool} */
    public function deverrouiller(int $userId, string $pin): array
    {
        $cle = $this->cleLimite($userId);

        if (RateLimiter::tooManyAttempts($cle, self::ESSAIS_MAX)) {
            return ['ok' => false, 'restants' => 0, 'attente' => RateLimiter::availableIn($cle)];
        }

        $hash = DB::table('suivi_commandes_pin')->orderByDesc('id')->value('pin_hash');

        if (! is_string($hash) || $hash === '') {
            return ['ok' => false, 'sans_code' => true];
        }

        if (is_string($hash) && $hash !== '' && Hash::check($pin, $hash)) {
            RateLimiter::clear($cle);
            $jeton = Str::random(48);
            Cache::put($this->cleJeton($jeton), $userId, self::DUREE_JETON_SECONDES);

            return ['ok' => true, 'jeton' => $jeton, 'expire_en' => self::DUREE_JETON_SECONDES];
        }

        RateLimiter::hit($cle, self::BLOCAGE_SECONDES);

        return ['ok' => false, 'restants' => max(0, self::ESSAIS_MAX - RateLimiter::attempts($cle))];
    }

    /** Le jeton est-il valide POUR CE COMPTE ? Chaque usage prolonge la durée (inactivité, pas durée totale). */
    public function valide(?string $jeton, int $userId): bool
    {
        if (! is_string($jeton) || strlen($jeton) < 40) {
            return false;
        }
        $cle = $this->cleJeton($jeton);
        if ((int) Cache::get($cle, 0) !== $userId) {
            return false;
        }
        Cache::put($cle, $userId, self::DUREE_JETON_SECONDES);

        return true;
    }

    public function verrouiller(?string $jeton): void
    {
        if (is_string($jeton) && $jeton !== '') {
            Cache::forget($this->cleJeton($jeton));
        }
    }

    public function changer(string $nouveau): void
    {
        $hash = Hash::make($nouveau);
        $id = DB::table('suivi_commandes_pin')->orderByDesc('id')->value('id');
        if ($id) {
            DB::table('suivi_commandes_pin')->where('id', $id)->update(['pin_hash' => $hash, 'updated_at' => now()]);
        } else {
            DB::table('suivi_commandes_pin')->insert(['pin_hash' => $hash, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
