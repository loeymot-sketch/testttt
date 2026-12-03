<?php

namespace App\Http\Controllers\Admin;

use App\Models\CustomerFeedback;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * [REMARQUES CLIENTS 2026-11-22] Lecture SEULE des remarques laissées sur le site.
 *
 *  GET /api/admin/customer-feedback?page=N   → { data: [...], meta: { current_page, last_page, per_page, total } }
 *
 * Porte : `permission:settings` (le responsable, comme la vitrine). Isolation : `BranchScope` du modèle — un employé
 * d'une branche ne lit que les remarques de SA branche ; l'administrateur (branche 0) les lit toutes.
 * Le texte part en JSON brut : l'écran l'affiche en TEXTE (interpolation Vue), jamais en HTML.
 */
class CustomerFeedbackController extends AdminController
{
    public function __construct()
    {
        parent::__construct();
        $this->middleware(['permission:settings']);
    }

    public function index(Request $request): JsonResponse
    {
        $page = CustomerFeedback::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(30, ['id', 'branch_id', 'order_id', 'user_id', 'message', 'contact', 'page', 'created_at']);

        return response()->json([
            'data' => collect($page->items())->map(static fn (CustomerFeedback $f): array => [
                'id' => $f->id,
                'created_at' => $f->created_at?->copy()->timezone(config('app.timezone'))->toIso8601String(),
                'message' => (string) $f->message,
                'contact' => $f->contact,
                'page' => $f->page,
                'order_id' => $f->order_id,
                'has_account' => $f->user_id !== null,
            ])->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
