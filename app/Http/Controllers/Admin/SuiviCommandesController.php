<?php

namespace App\Http\Controllers\Admin;

use App\Services\Admin\SuiviCommandesCode;
use App\Services\Admin\SuiviCommandesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * [SUIVI COMMANDES 2026-12-18] Espace du patron — lecture SEULE de toutes les commandes, derrière un code PIN.
 *
 *  POST /api/admin/suivi-commandes/deverrouiller   { pin }                 → { jeton, expire_en }   (essais limités)
 *  POST /api/admin/suivi-commandes/verrouiller                              → { status }
 *  GET  /api/admin/suivi-commandes?date=&vue=&q=&page=                      → chiffres + commandes  (jeton exigé)
 *  GET  /api/admin/suivi-commandes/journal                                  → journal de sécurité   (jeton exigé)
 *
 * Deux portes : le droit `permission:settings` (le responsable) PUIS le code PIN, vérifié côté serveur. Sans jeton
 * valide pour CE compte, les deux lectures répondent 423 et ne rendent AUCUN chiffre. Un compte de caisse n'a pas
 * le droit : il est refusé avant même le code. Aucune route d'écriture sur les commandes.
 */
class SuiviCommandesController extends AdminController
{
    public const ENTETE_JETON = 'X-Suivi-Token';

    public function __construct(
        private readonly SuiviCommandesService $service,
        private readonly SuiviCommandesCode $code,
    ) {
        parent::__construct();
        $this->middleware(['permission:settings']);
    }

    private function refusSiVerrouille(Request $request): ?JsonResponse
    {
        if ($this->code->valide($request->header(self::ENTETE_JETON), (int) $request->user()->id)) {
            return null;
        }

        return response()->json(['status' => false, 'verrouille' => true, 'message' => 'Saisissez le code pour accéder à cet espace.'], 423);
    }

    public function deverrouiller(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['pin' => ['required', 'string', 'regex:/^\d{4,8}$/']]);
        if ($v->fails()) {
            return response()->json(['status' => false, 'message' => 'Le code se compose de 4 à 8 chiffres.'], 422);
        }

        $r = $this->code->deverrouiller((int) $request->user()->id, (string) $request->input('pin'));

        if ($r['ok']) {
            return response()->json(['status' => true, 'jeton' => $r['jeton'], 'expire_en' => $r['expire_en']]);
        }
        if (! empty($r['sans_code'])) {
            return response()->json(['status' => false, 'sans_code' => true, 'message' => "Aucun code n'est encore défini pour cet espace."], 409);
        }
        if (($r['restants'] ?? 1) <= 0) {
            $min = (int) ceil(($r['attente'] ?? SuiviCommandesCode::BLOCAGE_SECONDES) / 60);

            return response()->json([
                'status' => false, 'bloque' => true, 'attente' => $r['attente'] ?? SuiviCommandesCode::BLOCAGE_SECONDES,
                'message' => "Trop d'essais. Réessayez dans {$min} min.",
            ], 429);
        }

        return response()->json([
            'status' => false, 'restants' => $r['restants'],
            'message' => 'Code incorrect. Il reste ' . $r['restants'] . ' ' . ($r['restants'] > 1 ? 'essais.' : 'essai.'),
        ], 422);
    }

    public function verrouiller(Request $request): JsonResponse
    {
        $this->code->verrouiller($request->header(self::ENTETE_JETON));

        return response()->json(['status' => true]);
    }

    public function index(Request $request): JsonResponse
    {
        if ($refus = $this->refusSiVerrouille($request)) {
            return $refus;
        }

        $v = Validator::make($request->query(), [
            'date' => ['nullable', 'date_format:Y-m-d'],
            'vue'  => ['nullable', 'in:en_cours,annulees,terminees,toutes'],
            'q'    => ['nullable', 'string', 'max:60'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        if ($v->fails()) {
            return response()->json(['status' => false, 'message' => 'Paramètres invalides.', 'errors' => $v->errors()], 422);
        }

        return response()->json($this->service->lire(
            (string) ($request->query('date') ?: now(config('app.timezone'))->toDateString()),
            (string) ($request->query('vue') ?: 'toutes'),
            $request->query('q') !== null ? (string) $request->query('q') : null,
            (int) ($request->query('page') ?: 1),
        ));
    }

    public function journal(Request $request): JsonResponse
    {
        if ($refus = $this->refusSiVerrouille($request)) {
            return $refus;
        }

        return response()->json($this->service->journal());
    }
}
