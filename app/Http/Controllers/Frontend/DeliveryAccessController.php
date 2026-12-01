<?php

namespace App\Http\Controllers\Frontend;

use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\Auth\DeviceTokenService;
use App\Services\Fiscal\AuditLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * [ACCÈS LIVREUR 2026-12-01 · propriétaire : « un accès livreur facile à faire »] Le livreur n'a plus à taper e-mail et mot de passe :
 * la caisse affiche un QR, il le scanne avec son téléphone et arrive connecté sur son espace (`/livreur`).
 *
 *  - POST /api/admin/pos-delivery/couriers/{courier}/access   (caisse, permission `pos`) → lien + QR, valable quelques minutes ;
 *  - POST /api/frontend/delivery-access/redeem                (public) {code} → session du livreur (comme la connexion).
 *
 * Le code est aléatoire (192 bits), jamais stocké en clair (seul son hachage est en mémoire), à USAGE UNIQUE (consommé sous verrou),
 * il expire (15 min) et ne vaut que pour un compte « Delivery Boy » actif rattaché à un restaurant. Il voyage dans le FRAGMENT de
 * l'URL (`#acces=…`) : jamais envoyé au serveur par la navigation, jamais dans un journal d'accès. Un code inconnu, expiré ou déjà
 * utilisé donne UNE seule réponse. Chaque émission et chaque usage laissent une trace d'audit.
 */
class DeliveryAccessController extends Controller
{
    public const ROLE = 'Delivery Boy';
    private const CACHE_PREFIX = 'delivery-access:';

    public function issue(Request $request, User $courier): JsonResponse
    {
        $caller = $request->user();
        $courier = User::query()->withoutGlobalScope(BranchScope::class)->findOrFail($courier->id);
        abort_unless($courier->roles()->pluck('name')->all() === [self::ROLE], 422, 'Ce compte n\'est pas un livreur.');
        abort_unless((int) $courier->status === Status::ACTIVE, 422, 'Ce livreur est désactivé.');
        abort_unless((int) $courier->branch_id > 0, 422, 'Ce livreur n\'est rattaché à aucun restaurant.');
        // Un membre d'un restaurant ne donne accès qu'à SES livreurs ; l'administration (branche 0) à tous.
        abort_if((int) $caller->branch_id > 0 && (int) $caller->branch_id !== (int) $courier->branch_id, 403, 'Ce livreur n\'est pas de votre restaurant.');

        $ttl = max(1, (int) config('delivery.access.ttl_minutes', 15));
        $code = bin2hex(random_bytes(24));
        Cache::put(self::CACHE_PREFIX.hash('sha256', $code), ['courier_id' => (int) $courier->id, 'issued_by' => (int) $caller->id], now()->addMinutes($ttl));
        $url = rtrim((string) config('app.url'), '/').'/livreur#acces='.$code;

        $this->audit($request, 'delivery.access_link.issued', $courier, (int) $caller->id, ['ttl_minutes' => $ttl]);

        return response()->json(['status' => true, 'data' => [
            'name'       => $courier->name,
            'url'        => $url,
            'qr_svg'     => (string) QrCode::format('svg')->size(300)->margin(1)->errorCorrection('M')->generate($url),
            'expires_at' => now()->addMinutes($ttl)->toDateTimeString(),
            'ttl_minutes' => $ttl,
        ]]);
    }

    public function redeem(Request $request, DeviceTokenService $tokens): JsonResponse
    {
        $code = $request->input('code');
        if (! is_string($code) || ! preg_match('/^[a-f0-9]{48}$/', $code)) {
            return $this->refused();
        }
        $key = self::CACHE_PREFIX.hash('sha256', $code);

        // Consommation atomique : deux scans simultanés ne passent jamais tous les deux.
        $payload = null;
        $lock = Cache::lock($key.':lock', 10);
        if (! $lock->get()) {
            return $this->refused();
        }
        try {
            $payload = Cache::get($key);
            if (is_array($payload)) {
                Cache::forget($key);
            }
        } finally {
            $lock->release();
        }
        if (! is_array($payload)) {
            return $this->refused();
        }

        $courier = User::query()->withoutGlobalScope(BranchScope::class)->find((int) ($payload['courier_id'] ?? 0));
        if (! $courier || (int) $courier->status !== Status::ACTIVE || (int) $courier->branch_id <= 0
            || $courier->roles()->pluck('name')->all() !== [self::ROLE]) {
            return $this->refused();
        }

        $issued = $tokens->issueForDevice($courier, 'auth_token', ['*'], $request, (int) config('sanctum.expiration', 480));
        $this->audit($request, 'delivery.access_link.redeemed', $courier, (int) $courier->id, ['device_id' => $issued->accessToken->device_id]);

        return response()->json([
            'status'     => true,
            'token'      => $issued->plainTextToken,
            'expires_in' => (int) config('sanctum.expiration', 480) * 60,
            'user'       => ['name' => $courier->name],
        ], 201);
    }

    private function refused(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Ce lien n\'est plus valable. Demandez-en un nouveau à la caisse.'], 404);
    }

    /** @param array<string,mixed> $payload */
    private function audit(Request $request, string $action, User $courier, int $actorId, array $payload): void
    {
        try {
            app(AuditLogService::class)->write([
                'branch_id' => (int) $courier->branch_id, 'user_id' => $actorId, 'action' => $action,
                'resource' => 'user', 'resource_id' => (int) $courier->id,
                'payload' => $payload + ['courier_id' => (int) $courier->id],
                'ip' => (string) ($request->ip() ?? ''), 'user_agent' => substr((string) $request->userAgent(), 0, 512),
            ]);
        } catch (\Throwable $e) {
            Log::warning('delivery.access_link.audit_failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
