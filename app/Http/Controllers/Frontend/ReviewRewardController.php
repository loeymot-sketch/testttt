<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\Loyalty\ReviewRewardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Récompense « avis Google » côté client (site et application) — voir `ReviewRewardService`.
 *
 *   GET  /api/frontend/review-reward        → état : le lien est-il à proposer, déjà gagné ?
 *   POST /api/frontend/review-reward/open   → le client ouvre la page d'avis (le serveur pose l'heure)
 *   POST /api/frontend/review-reward/claim  → il revient : crédit si au moins 10 s se sont écoulées
 *
 * Toutes les routes exigent un client connecté ; aucune n'accepte d'identifiant : on n'agit que sur SON compte.
 * `claim` est idempotent par construction (une seule récompense par compte, verrou de ligne).
 */
class ReviewRewardController extends Controller
{
    public function __construct(private readonly ReviewRewardService $service)
    {
    }

    public function status(Request $request): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->service->status($request->user())]);
    }

    public function open(Request $request): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->service->open($request->user())]);
    }

    public function claim(Request $request): JsonResponse
    {
        $r = $this->service->claim($request->user());
        $messages = [
            ReviewRewardService::OK          => 'Merci pour votre avis ! ' . $r['points'] . ' points ajoutés à votre compte.',
            ReviewRewardService::ALREADY     => 'Vos points d’avis ont déjà été ajoutés.',
            ReviewRewardService::TOO_EARLY   => 'Retour trop rapide : cette fois, rien n’est ajouté. Rouvrez la page d’avis et prenez votre temps.',
            ReviewRewardService::EXPIRED     => 'Cette ouverture est trop ancienne. Rouvrez la page d’avis pour gagner vos points.',
            ReviewRewardService::NOT_STARTED => 'Ouvrez d’abord la page d’avis.',
        ];

        return response()->json(['status' => true, 'data' => $r + ['message' => $messages[$r['result']] ?? null]]);
    }
}
