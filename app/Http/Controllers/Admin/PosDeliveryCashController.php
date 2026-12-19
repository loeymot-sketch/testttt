<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeliveryBoyCashMovement;
use App\Models\DeliveryBoyCashSession;
use App\Services\Delivery\DeliveryBoyCashSessionService;
use App\Services\Delivery\DeliveryCashRecapService;
use App\Services\Fiscal\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * [CAISSE LIVREUR 2026-12-01 · propriétaire] La caisse voit et règle l'argent de chaque livreur : ce qu'il a encaissé (espèces /
 * carte / titres), la paie qu'on lui verse, l'argent qu'il rend, la monnaie qu'il garde, puis VALIDE son service.
 *
 *  - GET  /api/admin/pos-delivery/cash                      les services ouverts, et ceux clôturés pas encore validés ;
 *  - POST /api/admin/pos-delivery/cash/{session}/pay        paie du livreur, prélevée sur ses espèces ;
 *  - POST /api/admin/pos-delivery/cash/{session}/receive    espèces reçues du livreur (rendues au restaurant) ;
 *  - POST /api/admin/pos-delivery/cash/movements/{m}/confirm confirme un « rendu » déclaré par le livreur ;
 *  - POST /api/admin/pos-delivery/cash/{session}/close      clôture À SA PLACE (espèces comptées, monnaie gardée) ;
 *  - POST /api/admin/pos-delivery/cash/{session}/validate   valide la clôture (rapprochement) : plus rien ne bouge ensuite.
 *
 * Permission `pos` (la caisse manie déjà l'argent). Tout passe par {@see DeliveryBoyCashSessionService} : chaque mouvement écrit
 * son audit ; rien n'est jamais supprimé. Les livraisons ne sont pas touchées ici, ni le tiroir-caisse du restaurant.
 */
class PosDeliveryCashController extends Controller
{
    public function __construct(
        private readonly DeliveryBoyCashSessionService $sessions,
        private readonly DeliveryCashRecapService $recap,
    ) {
    }

    public function index(): JsonResponse
    {
        $rows = DeliveryBoyCashSession::query()
            ->with('deliveryBoy:id,name,phone')
            ->where(function ($q) {
                $q->where('status', DeliveryBoyCashSession::STATUS_OPEN)
                    ->orWhere(fn ($c) => $c->where('status', DeliveryBoyCashSession::STATUS_CLOSED));
            })
            ->orderByRaw("case when status = 'open' then 0 else 1 end")->orderByDesc('opened_at')->orderByDesc('id')
            ->limit(30)->get();

        return response()->json(['status' => true, 'data' => $rows->map(fn (DeliveryBoyCashSession $s) => [
            'name'  => $s->deliveryBoy?->name,
            'phone' => $s->deliveryBoy?->phone,
            'pending_to_collect' => $s->status === DeliveryBoyCashSession::STATUS_OPEN
                ? $this->recap->pendingToCollect((int) $s->branch_id, (int) $s->delivery_boy_id) : null,
        ] + $this->recap->recap($s))->values()]);
    }

    public function pay(Request $request, DeliveryBoyCashSession $session): JsonResponse
    {
        return $this->take($request, $session, DeliveryBoyCashMovement::TYPE_DRIVER_PAY, 'Paie du livreur');
    }

    public function receive(Request $request, DeliveryBoyCashSession $session): JsonResponse
    {
        return $this->take($request, $session, DeliveryBoyCashMovement::TYPE_HANDOVER, 'Reçu du livreur');
    }

    public function confirm(Request $request, DeliveryBoyCashMovement $movement): JsonResponse
    {
        abort_unless($movement->type === DeliveryBoyCashMovement::TYPE_HANDOVER, 404);
        $session = DeliveryBoyCashSession::query()->findOrFail($movement->delivery_boy_cash_session_id);
        abort_if($session->status === DeliveryBoyCashSession::STATUS_RECONCILED, 422, 'Ce service est déjà validé : on ne le modifie plus.');

        if ($movement->confirmed_at === null) {
            $movement->forceFill(['confirmed_at' => now(), 'confirmed_by_user_id' => (int) $request->user()->id])->save();
            $this->audit($request, 'cash.delivery.handover.confirmed', $session, ['movement_id' => (int) $movement->id, 'amount' => (float) $movement->amount]);
        }

        return $this->state($session);
    }

    public function close(Request $request, DeliveryBoyCashSession $session): JsonResponse
    {
        $counted = $this->euros($request->input('counted_cash'), 'Saisissez les espèces comptées.');
        $kept = $request->filled('kept_cash') ? $this->euros($request->input('kept_cash'), 'La monnaie gardée doit être un montant, par exemple 5,50.') : null;
        abort_if($kept !== null && $kept > $counted + 0.004, 422, 'La monnaie gardée ne peut pas dépasser les espèces comptées.');
        if ($session->status !== DeliveryBoyCashSession::STATUS_OPEN) {
            return $this->state($session);
        }
        $pending = $this->recap->pendingToCollect((int) $session->branch_id, (int) $session->delivery_boy_id);
        abort_if($pending['count'] > 0, 422, sprintf(
            'Il reste %d livraison(s) en route à encaisser (%s) : remettez-les ou rapportez-les avant de clôturer.',
            $pending['count'], implode(', ', $pending['orders'])
        ));
        $this->guarded(fn () => $this->sessions->closeSession((int) $session->id, $counted, $kept));

        return $this->state($session->fresh());
    }

    public function validateSession(Request $request, DeliveryBoyCashSession $session): JsonResponse
    {
        abort_if($session->status === DeliveryBoyCashSession::STATUS_OPEN, 422, 'Le service est encore ouvert : clôturez-le d\'abord.');
        if ($session->status === DeliveryBoyCashSession::STATUS_RECONCILED) {
            return $this->state($session);
        }
        $pending = $this->recap->recap($session)['handover_pending'];
        abort_if($pending['count'] > 0, 422, sprintf('Confirmez d\'abord l\'argent rendu par le livreur (%s €).', number_format($pending['amount'], 2, ',', ' ')));
        $reason = trim((string) $request->input('variance_reason', ''));
        abort_if(mb_strlen($reason) > 255, 422, 'Le motif est trop long (255 caractères au plus).');

        try {
            $this->sessions->reconcileSession((int) $session->id, $reason !== '' ? $reason : null, $request->user());
        } catch (\App\Exceptions\CashVarianceRequiresApprovalException $e) {
            return response()->json([
                'status' => false, 'message' => $e->getMessage(), 'code' => $e->getErrorCode(),
                'variance' => $e->getVariance(), 'threshold' => $e->getThreshold(),
            ], $e->getStatusCode());
        } catch (HttpException $e) {
            abort($e->getStatusCode(), $e->getMessage());
        }

        return $this->state($session->fresh());
    }

    /** Paie (TYPE_DRIVER_PAY) ou argent reçu (TYPE_HANDOVER) : une sortie des espèces du livreur, confirmée d'emblée par la caisse. */
    private function take(Request $request, DeliveryBoyCashSession $session, string $type, string $label): JsonResponse
    {
        $amount = $this->euros($request->input('amount'), 'Saisissez un montant, par exemple 15 ou 12,50.');
        abort_if($amount < 0.01, 422, 'Le montant doit être d\'au moins 0,01 €.');
        abort_if($session->status !== DeliveryBoyCashSession::STATUS_OPEN, 422, 'Ce service est clôturé : on ne le modifie plus.');
        $note = trim((string) $request->input('note', ''));
        abort_if(mb_strlen($note) > 120, 422, 'La note est trop longue (120 caractères au plus).');

        $lock = Cache::lock('delivery-run-cash-move:'.$session->id, 15);
        if (! $lock->get()) {
            abort(409, 'Une opération est en cours sur cette caisse, réessayez dans un instant.');
        }
        try {
            $expected = (float) $this->recap->recap($session)['expected_cash'];
            abort_if($amount > $expected + 0.004, 422, sprintf('Le livreur ne détient que %s € : ce montant est trop élevé.', number_format($expected, 2, ',', ' ')));
            $this->guarded(fn () => $this->sessions->recordMovement(
                (int) $session->id, $type, $amount, DeliveryBoyCashMovement::DIRECTION_OUT, null,
                $label.($note !== '' ? ' — '.$note : ''), true, (int) $request->user()->id
            ));
        } finally {
            $lock->release();
        }

        return $this->state($session->fresh());
    }

    private function state(DeliveryBoyCashSession $session): JsonResponse
    {
        $session = DeliveryBoyCashSession::query()->with('deliveryBoy:id,name,phone')->findOrFail($session->id);

        return response()->json(['status' => true, 'data' => [
            'name'  => $session->deliveryBoy?->name,
            'phone' => $session->deliveryBoy?->phone,
            'pending_to_collect' => $session->status === DeliveryBoyCashSession::STATUS_OPEN
                ? $this->recap->pendingToCollect((int) $session->branch_id, (int) $session->delivery_boy_id) : null,
        ] + $this->recap->recap($session)]);
    }

    private function euros(mixed $value, string $message): float
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && preg_match('/^\d+([.,]\d{1,2})?$/', trim($value)) === 1)) {
            abort(422, $message);
        }
        $n = (float) (is_string($value) ? str_replace(',', '.', trim($value)) : $value);
        abort_if($n < 0 || $n > 1000000 || abs($n * 100 - round($n * 100)) > 0.0001, 422, $message);

        return $n;
    }

    private function guarded(callable $fn): void
    {
        try {
            $fn();
        } catch (HttpException $e) {
            abort($e->getStatusCode(), $e->getMessage());
        }
    }

    /** @param array<string,mixed> $payload */
    private function audit(Request $request, string $action, DeliveryBoyCashSession $session, array $payload): void
    {
        try {
            app(AuditLogService::class)->write([
                'branch_id' => (int) $session->branch_id, 'user_id' => (int) $request->user()->id, 'action' => $action,
                'resource' => 'delivery_boy_cash_session', 'resource_id' => (int) $session->id, 'payload' => $payload,
                'ip' => (string) ($request->ip() ?? ''), 'user_agent' => substr((string) $request->userAgent(), 0, 512),
            ]);
        } catch (\Throwable $e) {
            Log::warning('delivery.cash.audit_failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
