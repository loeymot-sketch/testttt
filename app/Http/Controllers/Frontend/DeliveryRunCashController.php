<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\DeliveryBoyCashMovement;
use App\Models\DeliveryBoyCashSession;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\Delivery\DeliveryBoyCashSessionService;
use App\Services\Delivery\DeliveryCashRecapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * [LIVREUR CAISSE 2026-11-02] « Ma caisse » du livreur : le récapitulatif de SON service et sa clôture.
 *
 *  - GET  /api/frontend/delivery-run/cash         récap du service courant (fond de début, espèces / carte / titres-restaurant, espèces attendues) ;
 *  - POST /api/frontend/delivery-run/cash/close   {counted_cash, session_id?} clôture le service avec les espèces comptées, rend le récap final.
 *
 * Isolation : un livreur ne voit et ne clôture QUE son service (`delivery_boy_id` = lui, branche = la sienne) ; le service d'un autre
 * livreur répond « introuvable ». Le fond de début est celui de l'ouverture (administration, ou 0 € si le service s'est ouvert tout seul à
 * la première remise encaissée). L'argent n'est jamais modifié ici : on lit, et on clôture via {@see DeliveryBoyCashSessionService::closeSession}.
 */
class DeliveryRunCashController extends Controller
{
    public const ROLE = 'Delivery Boy';

    public function __construct(
        private readonly DeliveryBoyCashSessionService $sessions,
        private readonly DeliveryCashRecapService $recap,
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        $user = $this->courier($request);
        $open = $this->sessions->findOpenSessionForDeliveryBoy((int) $user->branch_id, (int) $user->id);
        if ($open) {
            return response()->json(['status' => true, 'data' => ['open' => true] + $this->payload($user, $open)]);
        }

        // Pas de service ouvert : message clair, jamais une erreur. Le dernier service clôturé reste consultable.
        $last = $this->mine($user)->orderByDesc('opened_at')->orderByDesc('id')->first();

        return response()->json(['status' => true, 'data' => [
            'open'    => false,
            'message' => 'Aucun service ouvert',
            'last'    => $last ? $this->payload($user, $last) : null,
        ]]);
    }

    public function close(Request $request): JsonResponse
    {
        $user = $this->courier($request);
        $counted = $this->euros($request->input('counted_cash'), 'Saisissez les espèces comptées (un nombre, par exemple 125,50).', 'Les espèces comptées doivent être un montant positif, au centime.');
        // [CAISSE LIVREUR 2026-12-01] Monnaie que le livreur GARDE (reportée au service suivant) ; absente = il a tout rendu.
        $kept = $request->filled('kept_cash')
            ? $this->euros($request->input('kept_cash'), 'La monnaie gardée doit être un nombre, par exemple 5,50.', 'La monnaie gardée doit être un montant positif, au centime.')
            : null;
        abort_if($kept !== null && $kept > $counted + 0.004, 422, 'La monnaie gardée ne peut pas dépasser les espèces comptées.');

        // Le service visé : celui que l'écran affichait (`session_id`) s'il est à moi, sinon mon service ouvert.
        $sessionId = $request->input('session_id');
        if ($sessionId !== null) {
            $session = is_numeric($sessionId) ? $this->mine($user)->whereKey((int) $sessionId)->first() : null;
            abort_if($session === null, 404, 'Service introuvable.'); // y compris le service d'un autre livreur : aucune fuite
        } else {
            $session = $this->sessions->findOpenSessionForDeliveryBoy((int) $user->branch_id, (int) $user->id)
                ?? $this->mine($user)->orderByDesc('opened_at')->orderByDesc('id')->first();
            abort_if($session === null, 422, 'Aucun service ouvert : rien à clôturer.');
        }

        // Clôture idempotente : un service déjà clôturé renvoie son récap final, sans rien changer (la valeur reçue est ignorée).
        if ($session->status !== DeliveryBoyCashSession::STATUS_OPEN) {
            return response()->json(['status' => true, 'already' => true, 'data' => $this->payload($user, $session)]);
        }

        $lock = Cache::lock('delivery-run-cash-close:'.$session->id, 15);
        if (! $lock->get()) {
            abort(409, 'Clôture en cours, réessayez dans un instant.');
        }
        try {
            $pending = $this->recap->pendingToCollect((int) $user->branch_id, (int) $user->id);
            if ($pending['count'] > 0) {
                abort(422, sprintf(
                    'Il reste %d livraison%s en route à encaisser (%s, %s) : remettez-%s ou rapportez-%s au restaurant avant de clôturer.',
                    $pending['count'], $pending['count'] > 1 ? 's' : '', implode(', ', $pending['orders']),
                    number_format($pending['amount'], 2, ',', ' ').' €',
                    $pending['count'] > 1 ? 'les' : 'la', $pending['count'] > 1 ? 'les' : 'la'
                ));
            }
            try {
                $closed = $this->sessions->closeSession((int) $session->id, $counted, $kept);
            } catch (HttpException $e) {
                abort($e->getStatusCode(), 'La caisse n\'a pas pu être clôturée : voyez la caisse du restaurant.');
            }
        } finally {
            $lock->release();
        }

        return response()->json(['status' => true, 'already' => false, 'data' => $this->payload($user, $closed)]);
    }

    /**
     * [CAISSE LIVREUR 2026-12-01] « J'ai rendu X € au restaurant » : le livreur déclare l'argent qu'il vient de remettre pour ne pas
     * garder toute la caisse sur lui. Le montant sort de « attendu » tout de suite ; la caisse le CONFIRME ensuite (jamais l'inverse :
     * le livreur ne valide pas lui-même sa propre déclaration). Il ne peut pas rendre plus que ce qu'il est censé détenir.
     */
    public function handover(Request $request): JsonResponse
    {
        $user = $this->courier($request);
        $amount = $this->euros($request->input('amount'), 'Saisissez le montant rendu (un nombre, par exemple 40).', 'Le montant rendu doit être positif, au centime.');
        abort_if($amount < 0.01, 422, 'Le montant rendu doit être d\'au moins 0,01 €.');

        $session = $this->sessions->findOpenSessionForDeliveryBoy((int) $user->branch_id, (int) $user->id);
        abort_if($session === null, 422, 'Aucun service ouvert : vous n\'avez encore rien encaissé.');

        $lock = Cache::lock('delivery-run-cash-move:'.$session->id, 15);
        if (! $lock->get()) {
            abort(409, 'Une opération est en cours, réessayez dans un instant.');
        }
        try {
            $expected = (float) $this->recap->recap($session)['expected_cash'];
            abort_if($amount > $expected + 0.004, 422, sprintf('Vous ne pouvez pas rendre plus que ce que vous devez avoir (%s €).', number_format($expected, 2, ',', ' ')));
            $this->sessions->recordMovement(
                (int) $session->id, DeliveryBoyCashMovement::TYPE_HANDOVER, $amount, DeliveryBoyCashMovement::DIRECTION_OUT,
                null, 'Déclaré par le livreur', true
            );
        } finally {
            $lock->release();
        }

        return response()->json(['status' => true, 'data' => ['open' => true] + $this->payload($user, $session->fresh())]);
    }

    /** Montant en euros, au centime, borné ; tout autre chose = 422 en français. */
    private function euros(mixed $value, string $missing, string $invalid): float
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && preg_match('/^\d+([.,]\d{1,2})?$/', trim($value)) === 1)) {
            abort(422, $missing);
        }
        $n = (float) (is_string($value) ? str_replace(',', '.', trim($value)) : $value);
        if ($n < 0 || $n > 1000000 || abs($n * 100 - round($n * 100)) > 0.0001) {
            abort(422, $invalid);
        }

        return $n;
    }

    /** @return array<string,mixed> */
    private function payload(User $user, DeliveryBoyCashSession $session): array
    {
        $pending = $session->status === DeliveryBoyCashSession::STATUS_OPEN
            ? $this->recap->pendingToCollect((int) $user->branch_id, (int) $user->id)
            : ['count' => 0, 'amount' => 0.0, 'orders' => []];

        return $this->recap->recap($session) + ['pending' => $pending];
    }

    /** Les services DE CE livreur, sur SA branche — jamais ceux d'un autre. */
    private function mine(User $user): \Illuminate\Database\Eloquent\Builder
    {
        return DeliveryBoyCashSession::query()->withoutGlobalScope(BranchScope::class)
            ->where('delivery_boy_id', (int) $user->id)->where('branch_id', (int) $user->branch_id);
    }

    /** Livreur actif rattaché à un restaurant ; tout autre compte (client, caisse, administration) est refusé. */
    private function courier(Request $request): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && (int) $user->branch_id > 0, 403, 'Cet écran est réservé aux livreurs d\'un restaurant.');
        abort_unless($user->roles()->pluck('name')->contains(self::ROLE), 403, 'Cet écran est réservé aux livreurs.');

        return $user;
    }
}
