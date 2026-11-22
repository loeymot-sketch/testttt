<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\CustomerFeedback;
use App\Models\Order;
use App\Models\Scopes\BranchScope;
use App\Services\Storefront\StorefrontService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * [REMARQUES CLIENTS 2026-11-22] « Un problème rencontré sur le site, une suggestion — nous vous écoutons. »
 *
 *  POST /api/frontend/feedback   PUBLIC (la plupart des clients du site commandent sans compte)
 *       { message: 10..1000 caractères, order_id?: entier, contact?: e-mail ou téléphone ≤ 190, page?: ≤ 60 }
 *       → 201 { message } · 422 { message, errors } · 429 { message, retry_after }
 *
 * Garde-fous : plafonds par adresse (court et journalier) et par commande ; la branche est celle du SITE, fixée ici
 * (jamais lue dans la requête) ; `order_id` n'est retenu que si la commande existe dans cette branche et qu'elle est
 * récente — sinon il est écarté SANS le dire (la réponse est la même : rien n'apprend si une commande existe).
 * Validation en ligne (pas de FormRequest) : un `authorize(): true` de plus ferait monter le cliquet
 * FormRequestAuthzDriftSentinelTest. Aucun e-mail n'est envoyé. Le texte est stocké tel quel et n'est JAMAIS rendu
 * comme du HTML (l'écran d'administration l'affiche en texte).
 */
class FeedbackController extends Controller
{
    /** Envois par adresse : 3 par 10 minutes, 10 par jour. Par commande : 3 par jour. */
    private const PAR_ADRESSE_COURT = [3, 600];
    private const PAR_ADRESSE_JOUR = [10, 86400];
    private const PAR_COMMANDE_JOUR = [3, 86400];
    /** Appels (acceptés ou refusés) par adresse : 20 par 10 minutes. */
    private const ESSAIS_PAR_ADRESSE = [20, 600];

    /** Une commande n'est rattachée que si elle date de moins de 7 jours (un numéro ancien deviné ne s'y accroche pas). */
    private const COMMANDE_RECENTE_JOURS = 7;

    public function store(Request $request, StorefrontService $storefront): JsonResponse
    {
        $ipHash = hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));
        $cles = [
            ['feedback:ip:c:' . $ipHash, ...self::PAR_ADRESSE_COURT],
            ['feedback:ip:j:' . $ipHash, ...self::PAR_ADRESSE_JOUR],
        ];
        foreach ($cles as [$cle, $max]) {
            if (RateLimiter::tooManyAttempts($cle, $max)) {
                return $this->tropDEnvois(RateLimiter::availableIn($cle));
            }
        }
        // Tout appel compte ici, même refusé à la validation : un envoi en boucle de requêtes invalides est borné aussi.
        $essais = 'feedback:ip:essais:' . $ipHash;
        if (RateLimiter::tooManyAttempts($essais, self::ESSAIS_PAR_ADRESSE[0])) {
            return $this->tropDEnvois(RateLimiter::availableIn($essais));
        }
        RateLimiter::hit($essais, self::ESSAIS_PAR_ADRESSE[1]);

        $entree = $request->only(['message', 'order_id', 'contact', 'page']);
        foreach (['message', 'contact', 'page'] as $champ) {
            if (isset($entree[$champ]) && is_string($entree[$champ])) {
                $entree[$champ] = $this->nettoyer($entree[$champ], $champ === 'message');
            }
        }

        $v = Validator::make($entree, [
            'message' => ['required', 'string', 'min:10', 'max:1000'],
            'order_id' => ['nullable', 'integer', 'min:1', 'max:9223372036854775807'],
            'contact' => ['nullable', 'string', 'max:190', function ($attr, $value, $fail) {
                if (! is_string($value) || $value === '') {
                    return;
                }
                $courriel = filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
                $telephone = preg_match('/^\+?[0-9][0-9 .()\-]{5,24}$/', $value) === 1;
                if (! $courriel && ! $telephone) {
                    $fail('Indiquez une adresse e-mail ou un numéro de téléphone valide, ou laissez ce champ vide.');
                }
            }],
            'page' => ['nullable', 'string', 'max:60'],
        ], [
            'message.required' => 'Écrivez votre message avant de l\'envoyer.',
            'message.string' => 'Votre message doit être un texte.',
            'message.min' => 'Votre message est un peu court : écrivez au moins 10 caractères.',
            'message.max' => 'Votre message est trop long : 1 000 caractères au maximum.',
            'order_id.*' => 'Le numéro de commande n\'est pas valide.',
            'contact.string' => 'Indiquez une adresse e-mail ou un numéro de téléphone valide, ou laissez ce champ vide.',
            'contact.max' => 'Votre contact est trop long : 190 caractères au maximum.',
            'page.*' => 'La page indiquée n\'est pas valide.',
        ]);
        if ($v->fails()) {
            return response()->json([
                'status' => false,
                'message' => (string) $v->errors()->first(),
                'errors' => $v->errors()->toArray(),
            ], 422);
        }
        $data = $v->validated();

        $branche = $storefront->branchForPublic();
        $commande = $this->commandeRattachee($data['order_id'] ?? null, $branche);

        if ($commande !== null) {
            $cleCommande = 'feedback:commande:' . $commande;
            if (RateLimiter::tooManyAttempts($cleCommande, self::PAR_COMMANDE_JOUR[0])) {
                // Même réponse que le plafond par adresse : elle ne dit pas que la commande existe.
                return $this->tropDEnvois(RateLimiter::availableIn($cleCommande));
            }
            RateLimiter::hit($cleCommande, self::PAR_COMMANDE_JOUR[1]);
        }
        foreach ($cles as [$cle, , $duree]) {
            RateLimiter::hit($cle, $duree);
        }

        CustomerFeedback::query()->create([
            'branch_id' => $branche,
            'order_id' => $commande,
            'user_id' => $this->clientConnecte($request),
            'message' => $data['message'],
            'contact' => ($data['contact'] ?? '') !== '' ? $data['contact'] : null,
            'page' => ($data['page'] ?? '') !== '' ? $data['page'] : null,
            'ip_hash' => $ipHash,
        ]);

        return response()->json(['message' => 'Merci, votre message nous est bien parvenu.'], 201);
    }

    /** Caractères de contrôle retirés (les retours à la ligne restent dans le message), espaces de bord retirés. */
    private function nettoyer(string $texte, bool $multiligne): string
    {
        if (! mb_check_encoding($texte, 'UTF-8')) {
            $texte = mb_convert_encoding($texte, 'UTF-8', 'UTF-8');
        }
        $texte = str_replace(["\r\n", "\r"], "\n", $texte);
        $texte = (string) preg_replace($multiligne ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $texte);

        return trim($texte);
    }

    /** L'identifiant de la commande si elle existe DANS la branche du site et qu'elle est récente ; sinon null, sans rien dire. */
    private function commandeRattachee(mixed $id, int $branche): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        try {
            $existe = Order::withoutGlobalScope(BranchScope::class)
                ->whereKey((int) $id)
                ->where('branch_id', $branche)
                ->where('created_at', '>=', now()->subDays(self::COMMANDE_RECENTE_JOURS))
                ->exists();
        } catch (\Throwable) {
            return null;
        }

        return $existe ? (int) $id : null;
    }

    /** Le compte du client s'il a envoyé son jeton ; jamais exigé, jamais bloquant. */
    private function clientConnecte(Request $request): ?int
    {
        try {
            $id = (int) ($request->user('sanctum')?->id ?? 0);
        } catch (\Throwable) {
            $id = 0;
        }

        return $id > 0 ? $id : null;
    }

    private function tropDEnvois(int $secondes): JsonResponse
    {
        $secondes = max(1, $secondes);

        return response()->json([
            'status' => false,
            'message' => 'Vous nous avez déjà écrit plusieurs fois. Merci de patienter un peu avant un nouvel envoi.',
            'retry_after' => $secondes,
        ], 429, ['Retry-After' => $secondes]);
    }
}
