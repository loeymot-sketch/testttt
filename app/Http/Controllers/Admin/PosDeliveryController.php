<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Delivery\GeocodeUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\Branch;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use App\Services\Delivery\AddressNormalizer;
use App\Services\Delivery\DeliveryAvailability;
use App\Services\Delivery\DeliveryQuoteService;
use App\Services\Delivery\DeliveryTariff;
use App\Services\Delivery\DeliveryWaveService;
use App\Models\DeliveryStop;
use Carbon\Carbon;
use App\Services\Fiscal\AuditLogService;
use App\Services\Identity\CustomerAccountProvisioner;
use App\Services\Identity\PhoneIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * [LIVRAISON 2026-10-20] La livraison se pilote DEPUIS LA CAISSE : suspendre / remettre d'un appui,
 * retrouver ou créer le client par son téléphone, lui enregistrer son adresse UNE fois (géocodée par
 * le serveur) et connaître tout de suite le prix. Porte : `permission:pos` (routes).
 */
class PosDeliveryController extends Controller
{
    public function __construct(
        private readonly DeliveryAvailability $availability,
        private readonly CustomerAccountProvisioner $provisioner,
        private readonly PhoneIdentity $phones,
        private readonly AddressNormalizer $normalizer,
        private readonly DeliveryQuoteService $quotes,
        private readonly DeliveryTariff $tariff,
        private readonly DeliveryWaveService $waves,
        private readonly \App\Services\UberDirect\UberDirectDispatchService $uber,
    ) {
    }

    public function status(): JsonResponse
    {
        return response()->json(['status' => true, 'enabled' => $this->availability->isEnabled(), 'grid' => $this->availability->publicGrid()]);
    }

    /** Suspendre ou remettre la livraison. Tracé dans le journal d'audit (qui, quand, vers quel état). */
    public function toggle(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), ['enabled' => ['required', 'boolean']])->validate();
        $enabled = (bool) $data['enabled'];
        $before = $this->availability->isEnabled();

        $this->availability->set($enabled);

        try {
            app(AuditLogService::class)->write([
                'branch_id'   => (int) ($request->user()?->branch_id ?? 0),
                'user_id'     => (int) $request->user()?->id,
                'action'      => $enabled ? 'delivery.resumed' : 'delivery.suspended',
                'resource'    => 'setting',
                'resource_id' => 0,
                'payload'     => ['from' => $before, 'to' => $enabled],
                'ip'          => (string) ($request->ip() ?? ''),
                'user_agent'  => substr((string) $request->userAgent(), 0, 512),
            ]);
        } catch (\Throwable $e) {
            // Le changement a eu lieu ; une trace manquante est signalée, jamais avalée en silence.
            Log::error('delivery.toggle.audit_failed', ['error' => $e->getMessage()]);
        }

        return response()->json(['status' => true, 'enabled' => $this->availability->isEnabled()]);
    }

    /** Recherche SEULE (aucune création) : le caissier tape le numéro, on propose le client et ses adresses. */
    public function lookup(Request $request): JsonResponse
    {
        $data = Validator::make($request->query(), ['phone' => ['required', 'string', 'min:9', 'max:32']])->validate();

        if (! $this->phones->looksComplete($data['phone'])) {
            return response()->json(['status' => true, 'found' => false]);
        }

        $user = User::withoutGlobalScope(BranchScope::class)
            ->whereIn('phone', $this->phones->variants($data['phone']))
            ->orderBy('id')->first();

        // Un compte de l'équipe n'est jamais proposé comme « client à livrer ».
        if (! $user || ! app(\App\Services\Identity\CustomerAccount::class)->isCustomer($user)) {
            return response()->json(['status' => true, 'found' => false]);
        }

        return response()->json(['status' => true, 'found' => true, 'data' => $this->presentCustomer((int) $user->id)]);
    }

    /** Retrouve — ou crée — le client par téléphone et renvoie ses adresses déjà enregistrées. */
    public function customer(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'phone' => ['required', 'string', 'min:9', 'max:32'],
            'name'  => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
        ], ['phone.min' => 'Ce numéro est incomplet.'])->validate();

        $res = $this->provisioner->ensure($data['phone'], $data['email'] ?? null, $data['name'] ?? null, 'comptoir');
        if (! $res['user_id']) {
            return response()->json(['status' => false, 'code' => strtoupper($res['reason']), 'message' => $this->reasonMessage($res['reason'])], 422);
        }

        return response()->json(['status' => true, 'created' => $res['created'], 'data' => $this->presentCustomer((int) $res['user_id'])]);
    }

    /** Enregistre l'adresse d'un client (une seule fois), géocodée par le serveur, et donne le prix. */
    public function address(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'customer_id' => ['required', 'integer'],
            'address'     => ['required', 'string', 'min:5', 'max:500'],
            'apartment'   => ['nullable', 'string', 'max:200'],
        ])->validate();

        $customer = User::withoutGlobalScope(BranchScope::class)->find($data['customer_id']);
        if (! $customer) {
            return response()->json(['status' => false, 'message' => 'Client introuvable.'], 404);
        }
        // [relecture adverse P1] Une adresse de livraison se rattache à un VRAI client : ni un compte de l'équipe,
        // ni le client « de passage » (compte partagé par toutes les ventes comptoir).
        if (! app(\App\Services\Identity\CustomerAccount::class)->isCustomer($customer)
            || strcasecmp((string) $customer->email, \App\Services\Pos\WalkInCustomerResolver::EMAIL) === 0) {
            return response()->json(['status' => false, 'message' => 'Choisissez le vrai client (téléphone) : ce compte ne reçoit pas d\'adresse de livraison.'], 422);
        }

        $payload = $this->normalizer->normalize([
            'address'   => $data['address'],
            'apartment' => $data['apartment'] ?? null,
            'label'     => 'Livraison',
            'user_id'   => $customer->id,
        ]);

        $address = $this->normalizer->findSamePlace((int) $customer->id, $payload);
        if (! $address) {
            // Étiquette unique par client (contrainte existante). Jamais « nombre d'adresses + 1 » : après une
            // suppression il collisionnerait avec une étiquette existante (500). On cherche la première libre.
            $taken = Address::query()->where('user_id', $customer->id)->pluck('label')->all();
            $label = 'Livraison';
            for ($i = 2; in_array($label, $taken, true); $i++) {
                $label = 'Livraison ' . $i;
            }
            $payload['label'] = $label;
            $address = Address::create($payload);
        }

        return response()->json(['status' => true, 'data' => $this->presentAddress($address)]);
    }

    /** Suggestions d'adresse pour la caisse (même moteur que le site, mais authentifié et limité par utilisateur). */
    public function suggest(Request $request): JsonResponse
    {
        $data = Validator::make($request->query(), ['q' => ['required', 'string', 'min:3', 'max:200']])->validate();

        $r = app(\App\Services\Delivery\AddressGeocoder::class)->suggestions($data['q']);

        // [test-e2e stores F-004] Même contrat que le site : liste vide + code/message quand le service d'adresses est en panne.
        return response()->json(['status' => true, 'data' => $r['data']] + ($r['panne'] ? [
            'code'    => \App\Exceptions\Delivery\GeocodeUnavailableException::SERVICE_DOWN_CODE,
            'message' => \App\Exceptions\Delivery\GeocodeUnavailableException::SERVICE_DOWN_MESSAGE,
        ] : []));
    }

    /** Devis pour une adresse choisie : prix, commune, distance, trajet estimé. */
    public function quote(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), ['q' => ['required', 'string', 'min:5', 'max:300']])->validate();

        return response()->json(app(\App\Services\Delivery\DeliveryTextQuote::class)->build($data['q']));
    }

    /** Tableau des tournées d'aujourd'hui pour la caisse : qui part quand, avec quoi, quel livreur. */
    public function board(Request $request): JsonResponse
    {
        // [UBER-DIRECT 2026-10-22] Filet quand le webhook n'est pas branché : les courses Uber actives sont relues (≤ 1 fois / 15 s).
        $this->uber->syncActive();
        $stops = DeliveryStop::query()
            // Tournées à venir ou en cours, et celles remises depuis ce matin — pas celles d'hier soir.
            ->where('wave_at', '>=', Carbon::now()->subDay())
            ->where(fn ($q) => $q->whereNull('delivered_at')->orWhere('delivered_at', '>=', Carbon::today()))
            ->with(['order' => fn ($q) => $q->withoutGlobalScope(BranchScope::class), 'order.user', 'order.address', 'order.orderItems.orderItem'])
            ->orderBy('wave_at')->orderBy('sequence')->get();
        $couriers = User::query()->withoutGlobalScope(BranchScope::class)->role('Delivery Boy', 'sanctum')
            ->where('status', \App\Enums\Status::ACTIVE)->get(['id', 'name'])->keyBy('id');

        // [E2E UBER 2026-10-24 · U-3] Seul le départ de NOTRE livreur fait partir la tournée. L'arrêt d'un coursier Uber qui a pris
        // le sac porte un `left_at` posé par le webhook : constaté sur la planche, la tournée entière passait « parti », le sélecteur
        // de livreur disparaissait et l'en-tête disait « Aucun livreur » (le 1er arrêt était celui d'Uber, sans livreur à nous)
        // alors que cinq arrêts restaient à livrer par nous.
        $uberBag = DeliveryWaveService::uberBagTakenOrderIds()->pluck('order_id')->map(fn ($id) => (int) $id);
        // [AUDIT ABUSIF 2026-11-06 · W5-P1-1] Espèces RÉELLEMENT encaissées par arrêt = même source que le registre de caisse du
        // livreur : les lignes order_payments « livraison » en espèces (règlement en plusieurs moyens compris). Avant, la planche
        // ne comptait que les arrêts 100 % espèces, au montant DÉCLARÉ par le livreur : 5 € carte + 4,60 € espèces faisaient
        // disparaître 4,60 €, et collected_cents=1 affichait 0,01 € pour 9,60 € encaissés.
        $especesParCommande = \App\Models\OrderPayment::query()->withoutGlobalScope(BranchScope::class)
            ->whereIn('order_id', $stops->pluck('order_id')->filter()->unique()->values())
            ->where('reference', 'livraison')->get(['order_id', 'mode', 'amount'])
            ->groupBy('order_id')
            ->map(fn ($rows) => [
                'lignes' => true,
                'cash'   => (int) round($rows->filter(fn ($p) => \App\Services\Delivery\DoorPaymentSplit::modeOfPosMethod((int) $p->mode) === \App\Services\Delivery\DoorPaymentSplit::CASH)->sum('amount') * 100),
            ]);
        $especesEncaissees = function ($s) use ($especesParCommande): int {
            $e = $especesParCommande->get($s->order_id);
            if ($e !== null) {
                return $e['cash'];
            }
            // Chemin historique (un seul moyen, aucune ligne order_payments) : le dû de l'arrêt, jamais le chiffre envoyé par le livreur.
            return $s->collect_method === DeliveryStop::COLLECT_CASH ? (int) $s->amount_due_cents : 0;
        };
        $annulee = fn ($s) => $s->order && in_array((int) $s->order->status, [\App\Enums\OrderStatus::CANCELED, \App\Enums\OrderStatus::REJECTED], true);
        $ownLeft = fn ($s) => $s->left_at !== null && ! $uberBag->contains((int) $s->order_id);
        $waves = $stops->groupBy(fn ($s) => $s->wave_at->toDateTimeString())->map(fn ($g, $at) => [
            'wave_at' => $at,
            'time'    => Carbon::parse($at)->format('H:i'),
            // [VG-2026-10-21 M4-005] Le jour de la tournée (date, is_today, day_label) : la planche n'affichait que l'heure.
            ...$this->waves->waveDay(Carbon::parse($at)),
            'left'    => $g->contains($ownLeft),
            // [ÉTAT DES LIEUX 2026-10-23 P3] Heure de départ dépassée sans que la tournée soit partie : la planche l'étiquetait « à venir ».
            'overdue' => ! $g->contains($ownLeft) && Carbon::parse($at)->isPast(),
            // [2026-10-23] Durée RÉELLE de la tournée ALLER-RETOUR (restaurant → arrêts → restaurant) pour gérer les livreurs.
            // Pas pour une tournée entièrement remise. N'a aucun lien avec le prix ni avec l'ETA vu par le client (aller simple).
            // Les arrêts confiés à Uber ne comptent pas : ce n'est pas du temps de NOS livreurs.
            'tour'    => $this->ownTour($g),
            // Le livreur de la tournée = celui du premier arrêt qui en a un (pas celui d'Uber, qui n'en a plus).
            'courier' => ($lead = $g->first(fn ($s) => $s->delivery_boy_id !== null)) ? ($couriers[$lead->delivery_boy_id]->name ?? null) : null,
            'courier_id' => $lead?->delivery_boy_id,
            // [E2E 2026-10-30 · propriétaire : « le suivi de la caisse du livreur très bien fait »] Espèces de la tournée : déjà
            // encaissées par le livreur (à lui réclamer au retour) et encore à encaisser. Avant, aucun écran ne disait « le
            // livreur X doit reverser Y € ». Les arrêts d'Uber sont payés en ligne : jamais comptés ici.
            'cash' => [
                'collected' => round($g->filter(fn ($s) => $s->delivered_at !== null)->sum($especesEncaissees) / 100, 2),
                // Une commande ANNULÉE en route n'est plus « à encaisser » (W5-P2-3).
                'to_collect' => round($g->filter(fn ($s) => $s->delivered_at === null && $s->collect_method === 'cash' && ! $annulee($s))->sum('amount_due_cents') / 100, 2),
            ],
            'stops'   => $g->map(fn ($s) => [
                'id' => $s->id, 'order_id' => $s->order_id, 'order_number' => $s->order?->order_serial_no,
                'customer' => $s->order?->user?->name,
                // [GOAL LIVRAISON-TICKETS 2026-11-10 · T-1.2.2] Même source que le ticket (CoordonneesClientTicket) : adresse
                // complète (complément, CP ville) et téléphone — la planche disait la rue seule et jamais le numéro.
                'address' => $s->order ? (\App\Support\CoordonneesClientTicket::adresseLivraisonUneLigne($s->order) ?: $s->order->address?->address) : null,
                'phone' => $s->order ? (\App\Support\CoordonneesClientTicket::telephone($s->order) ?: null) : null,
                'collect_method' => $s->collect_method, 'amount_due' => round($s->amount_due_cents / 100, 2),
                'left_at' => $s->left_at?->toDateTimeString(), 'arrived_at' => $s->arrived_at?->toDateTimeString(),
                'delivered_at' => $s->delivered_at?->toDateTimeString(), 'has_photo' => (bool) $s->proof_photo_path,
                // [AUDIT ABUSIF tour 3 · ECR-R3-004] Commande annulée en route : l'écran ne l'annonce plus « Espèces 9,60 € ».
                'cancelled' => $annulee($s),
                // [CAISSE GÈRE TOUT 2026-11-22] Le panneau Livraisons de la caisse : où en est la commande (cuisine / prête / en
                // route), qui la livre, combien elle vaut, et son numéro d'appel.
                'order_status' => $s->order ? (int) $s->order->status : null,
                'delivery_boy_id' => $s->delivery_boy_id ? (int) $s->delivery_boy_id : null,
                'courier' => $s->delivery_boy_id ? ($couriers[$s->delivery_boy_id]->name ?? null) : null,
                'total' => $s->order ? round((float) $s->order->total, 2) : null,
                'queue_number' => $s->order?->queue_number,
                // [BOISSONS LIVREUR 2026-12-01] Le caissier les voit aussi : il les remet au livreur avec le sac.
                'drinks' => $s->order ? app(\App\Services\Delivery\DeliveryDrinks::class)->forOrder($s->order) : [],
                ...$this->uberView($s),
            ])->values()->all(),
        ])->values()->all();

        return response()->json(['status' => true, 'enabled' => $this->availability->isEnabled(), 'uber_enabled' => $this->uber->isAvailable(), 'couriers' => $couriers->values(), 'data' => $waves]);
    }

    /** Désigne le livreur d'une tournée (quand il y en a plusieurs). */
    public function assignCourier(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'wave_at' => ['required', 'date_format:Y-m-d H:i:s'],
            'delivery_boy_id' => ['required', 'integer'],
        ])->validate();

        $isCourier = User::query()->withoutGlobalScope(BranchScope::class)->role('Delivery Boy', 'sanctum')->whereKey($data['delivery_boy_id'])->exists();
        abort_unless($isCourier, 422, 'Ce compte n\'est pas un livreur.');

        $branchId = (int) ($request->user()?->branch_id ?: Branch::query()->orderBy('id')->value('id'));
        $n = $this->waves->assignCourier($branchId, Carbon::parse($data['wave_at']), (int) $data['delivery_boy_id']);

        return response()->json(['status' => true, 'assigned' => $n]);
    }

    /** [UBER-DIRECT 2026-10-22] Qui livre cet arrêt (nos livreurs ou Uber), l'état de la course, et pourquoi Uber est impossible le cas échéant. */
    /** Tournée aller-retour de NOS livreurs : sans les arrêts confiés à Uber, et null si tout est remis. */
    private function ownTour(\Illuminate\Support\Collection $stops): ?array
    {
        $own = $stops->reject(fn ($s) => $this->uber->activeCourse((int) $s->order_id) !== null);
        if ($own->isEmpty() || $own->every(fn ($s) => $s->delivered_at !== null)) {
            return null;
        }

        return $this->waves->tourSummary((int) $own->first()->branch_id, $own);
    }

    private function uberView(DeliveryStop $s): array
    {
        $course = $this->uber->activeCourse((int) $s->order_id);
        // [E2E 2026-10-22 · B-001/B-002] Une course qui a mal fini (renvoyée après la prise du sac, annulation non confirmée,
        // réponse perdue) reste dite à la caisse tant que l'arrêt n'est pas remis : jamais une course facturée sans trace.
        $trace = \App\Models\UberDirectDelivery::query()->withoutGlobalScope(BranchScope::class)->where('order_id', $s->order_id)->first();

        return [
            'uber_attention' => $trace && $trace->failure_code && ! $s->delivered_at ? $trace->failure_message : null,
            'dispatch' => $course ? 'uber' : 'own',
            'uber' => $course ? [
                'status' => $course->status, 'tracking_url' => $course->tracking_url,
                'fee' => $course->quote_fee_cents !== null ? round($course->quote_fee_cents / 100, 2) : null,
                'courier_name' => data_get($course->delivery_payload, 'courier.name'),
                'courier_phone' => data_get($course->delivery_payload, 'courier.phone_number'),
                'bag_taken' => in_array((string) $course->status, ['pickup_complete', 'dropoff', 'delivered'], true),
                // [E2E UBER 2026-10-24 · U1-014] Arrivée estimée par Uber (heure locale), lue dans sa réponse ; null si absente.
                'eta' => ($eta = data_get($course->delivery_payload, 'dropoff_eta') ?? data_get($course->quote_payload, 'dropoff_eta'))
                    ? \Carbon\Carbon::parse($eta)->setTimezone(config('app.timezone'))->format('H:i') : null,
                // [U1-004] Uber a le sac mais la cuisine n'a pas marqué la commande prête : la commande attend le KDS.
                'kitchen_pending' => $this->uber->kitchenPending($course, $s->order),
            ] : null,
            'uber_blocked' => $course || $s->delivered_at ? null : $this->uber->blockedReason($s),
        ];
    }

    private function stopOf(Request $request): DeliveryStop
    {
        $data = Validator::make($request->all(), ['stop_id' => ['required', 'integer']])->validate();

        return DeliveryStop::query()->findOrFail((int) $data['stop_id']);
    }

    /** Prix et délai d'Uber pour cet arrêt (gratuit, sans engagement) : le caissier le voit avant de confirmer. */
    public function uberQuote(Request $request): JsonResponse
    {
        $r = $this->uber->quote($this->stopOf($request));

        return response()->json(['status' => $r['ok']] + $r, $r['ok'] ? 200 : 422);
    }

    /** Confie l'arrêt à Uber au prix du devis vu. */
    public function uberDispatch(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), ['quote_id' => ['required', 'string', 'max:191']])->validate();
        $r = $this->uber->dispatch($this->stopOf($request), $data['quote_id'], (int) $request->user()?->id);

        return response()->json(['status' => $r['ok']] + $r, $r['ok'] ? 200 : ((($r['code'] ?? '') === 'quote_changed') ? 409 : 422));
    }

    /** Rend l'arrêt à nos livreurs. */
    public function uberRelease(Request $request): JsonResponse
    {
        $r = $this->uber->release($this->stopOf($request), (int) $request->user()?->id);

        return response()->json(['status' => $r['ok']] + $r, $r['ok'] ? 200 : 422);
    }

    /**
     * [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] « Le livreur est parti avec » — confirmé À LA CAISSE.
     *
     * « Le livreur ne se connecte pas sur son interface » : sans ce bouton, une livraison partie restait « prête » à la caisse
     * et en cuisine, sans fin (une est restée environ dix heures). La caisse désigne le livreur s'il le faut, puis fait partir
     * l'arrêt PAR LA VOIE DU LIVREUR (`DeliveryStopActions::depart` → `deliveryBoyOrderChangeStatus`) : mêmes contrôles, même
     * journal ; une trace `delivery.pos_on_behalf` dit en plus QUI, à la caisse, l'a fait pour quel livreur.
     */
    public function stopDepart(Request $request, \App\Services\Delivery\DeliveryStopActions $actions): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'stop_id'         => ['required', 'integer'],
            'delivery_boy_id' => ['nullable', 'integer'],
        ])->validate();

        return $this->underStopLock((int) $data['stop_id'], function () use ($data, $request, $actions) {
            [$stop, $order] = $this->openStop((int) $data['stop_id']);
            abort_if($stop->left_at !== null || (int) $order->status === \App\Enums\OrderStatus::OUT_FOR_DELIVERY, 409, 'Cette livraison est déjà partie.');
            $this->assertReadyToLeave($order);
            $this->assertDepartureWindow($stop);
            $driver = $this->driverFor($stop, $order, $data['delivery_boy_id'] ?? null);
            $previous = $this->assign($stop, $order, $driver);

            $this->asDriver($driver, fn () => $actions->depart($stop, $order->fresh()));
            $this->auditOnBehalf($request, 'depart', $stop->fresh(), $driver, null, $previous);

            return response()->json(['status' => true, 'stop_id' => (int) $stop->id, 'driver' => $driver->name]);
        });
    }

    /**
     * [CAISSE GÈRE TOUT 2026-11-22] « Livrée » confirmé À LA CAISSE, encaissement compris, pour le livreur désigné.
     *
     * L'argent encaissé à la porte reste attribué AU LIVREUR (escrow, « Ma caisse ») : c'est lui qui l'a en poche jusqu'à son
     * retour — la planche « Tournées » affiche toujours « à récupérer auprès du livreur ». Une livraison pas encore partie part
     * d'abord (la cuisine doit l'avoir marquée prête). `payments` : moyens choisis à la porte, sinon le mode du client.
     */
    public function stopDeliver(Request $request, \App\Services\Delivery\DeliveryStopActions $actions): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'stop_id'         => ['required', 'integer'],
            'delivery_boy_id' => ['nullable', 'integer'],
            'payments'        => ['nullable', 'array', 'max:3'],
        ])->validate();
        $payments = $data['payments'] ?? null;

        return $this->underStopLock((int) $data['stop_id'], function () use ($data, $request, $actions, $payments) {
            [$stop, $order] = $this->openStop((int) $data['stop_id']);
            // [revue adverse 2026-11-22 · P1] Déjà EN ROUTE par une autre voie (ancienne app livreur, changement de statut admin)
            // sans heure de départ sur l'arrêt : on ne la refait pas partir (elle n'est plus « prête ») — on note le départ et on remet.
            $enRoute = (int) $order->status === \App\Enums\OrderStatus::OUT_FOR_DELIVERY;
            $doitPartir = $stop->left_at === null && ! $enRoute;
            if ($doitPartir) {
                $this->assertReadyToLeave($order);
                $this->assertDepartureWindow($stop);
            }
            $driver = $this->driverFor($stop, $order, $data['delivery_boy_id'] ?? null);
            // Moyens contrôlés AVANT toute écriture : une saisie fausse ne fait ni partir ni réattribuer la commande.
            $tranches = null;
            if ($payments !== null) {
                $due = (int) $this->waves->collectionFor($order)['amount_due_cents'];
                abort_if($due <= 0, 422, 'Cette commande est déjà payée : il n\'y a rien à encaisser.');
                $tranches = \App\Services\Delivery\DoorPaymentSplit::normalize($payments, $due);
            }
            $previous = $this->assign($stop, $order, $driver);

            $stop = $this->asDriver($driver, function () use ($stop, $order, $actions, $payments, $doitPartir) {
                if ($doitPartir) {
                    $actions->depart($stop, $order->fresh());
                } elseif ($stop->left_at === null) {
                    $stop->forceFill(['left_at' => now()])->save();
                }

                return $actions->deliver($stop->fresh(), $payments);
            });
            $this->auditOnBehalf($request, 'deliver', $stop, $driver, $tranches, $previous);

            return response()->json(['status' => true, 'stop_id' => (int) $stop->id, 'driver' => $driver->name,
                'collect_method' => $stop->collect_method, 'collected' => round(((int) $stop->amount_collected_cents) / 100, 2)]);
        });
    }

    /** Un seul appui à la fois par arrêt (double tape, deux caisses) : l'autre reçoit 409, jamais un double encaissement. */
    private function underStopLock(int $stopId, callable $fn): JsonResponse
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('pos-delivery:stop:' . $stopId, 30);
        if (! $lock->get()) {
            return response()->json(['status' => false, 'message' => 'Validation déjà en cours sur cette livraison : réessayez dans un instant.'], 409);
        }
        try {
            return $fn();
        } finally {
            $lock->release();
        }
    }

    /** @return array{0: DeliveryStop, 1: \App\Models\Order} Arrêt de MA branche (scope), non remis, pas chez Uber, commande vivante. */
    private function openStop(int $stopId): array
    {
        $stop = DeliveryStop::query()->findOrFail($stopId);
        abort_if($stop->delivered_at !== null, 409, 'Cette livraison est déjà remise.');
        abort_if($this->uber->activeCourse((int) $stop->order_id) !== null, 409,
            'Cette livraison est confiée à Uber : elle se termine quand le coursier Uber la remet.');
        $order = \App\Models\Order::query()->withoutGlobalScope(BranchScope::class)->findOrFail($stop->order_id);
        abort_if((int) $order->branch_id !== (int) $stop->branch_id, 404);
        abort_if(\App\Services\Delivery\DeliveryStopActions::isCancelled($order), 422, 'Commande annulée : elle ne part pas et ne s\'encaisse pas.');

        return [$stop, $order];
    }

    private function assertReadyToLeave(\App\Models\Order $order): void
    {
        abort_if((int) $order->status !== \App\Enums\OrderStatus::PREPARED, 409,
            'La cuisine n\'a pas encore marqué cette commande prête : appuyez d\'abord sur « Prête ».');
    }

    /**
     * Le livreur qui part : celui choisi à la caisse (désigné ici, sur l'arrêt ET la commande), sinon celui déjà désigné.
     * Jamais deviné : sans livreur, la caisse doit le choisir.
     */
    private function driverFor(DeliveryStop $stop, \App\Models\Order $order, ?int $chosenId): User
    {
        $id = $chosenId ?: ($stop->delivery_boy_id ?: $order->delivery_boy_id);
        abort_if(! $id, 422, 'Choisissez le livreur qui part avec la commande.');
        $driver = User::query()->withoutGlobalScope(BranchScope::class)->role('Delivery Boy', 'sanctum')
            ->where('status', \App\Enums\Status::ACTIVE)->whereKey($id)->first();
        abort_if($driver === null, 422, 'Ce compte n\'est pas un livreur actif.');
        abort_if((int) $driver->branch_id > 0 && (int) $driver->branch_id !== (int) $order->branch_id, 422, 'Ce livreur n\'est pas de ce restaurant.');

        return $driver;
    }

    /**
     * Désigne le livreur sur l'arrêt ET la commande — APRÈS tous les contrôles (revue adverse P2-3 : une requête refusée ne
     * réattribue plus rien). Rend l'attribution d'avant (null si inchangée), que la trace d'audit garde.
     *
     * @return array{stop: ?int, order: ?int}|null
     */
    private function assign(DeliveryStop $stop, \App\Models\Order $order, User $driver): ?array
    {
        if ((int) $stop->delivery_boy_id === (int) $driver->id && (int) $order->delivery_boy_id === (int) $driver->id) {
            return null;
        }
        $previous = ['stop' => $stop->delivery_boy_id ? (int) $stop->delivery_boy_id : null, 'order' => $order->delivery_boy_id ? (int) $order->delivery_boy_id : null];
        $stop->forceFill(['delivery_boy_id' => $driver->id])->save();
        $order->forceFill(['delivery_boy_id' => $driver->id])->saveQuietly();

        return $previous;
    }

    /** [revue adverse P2-1] Même fenêtre que l'écran du livreur (M4-004) : partir trop tôt FERME la tournée à toute nouvelle commande. */
    private function assertDepartureWindow(DeliveryStop $stop): void
    {
        $opensAt = $this->waves->departureOpensAt(Carbon::parse($stop->wave_at));
        if (Carbon::now()->lt($opensAt)) {
            abort(422, $opensAt->isSameDay(Carbon::now())
                ? 'Départ possible à partir de ' . $opensAt->format('H:i') . '.'
                : 'Départ possible le ' . $opensAt->format('d/m') . ' à partir de ' . $opensAt->format('H:i') . '.');
        }
    }

    /**
     * Exécute la voie OFFICIELLE du livreur sous son identité : `deliveryBoyOrderChangeStatus` vérifie que la commande lui est
     * attribuée et range l'encaissement à son nom (c'est lui qui a l'argent). L'identité de la caisse est rendue quoi qu'il
     * arrive, et la trace `delivery.pos_on_behalf` garde QUI l'a fait réellement.
     */
    private function asDriver(User $driver, callable $fn): mixed
    {
        $guard = \Illuminate\Support\Facades\Auth::guard();
        $cashier = $guard->user();
        $guard->setUser($driver);
        try {
            return $fn();
        } finally {
            if ($cashier !== null) {
                $guard->setUser($cashier);
            }
        }
    }

    /** @param list<array{mode: string, cents: int}>|null $tranches moyens VÉRIFIÉS (jamais la saisie brute : revue adverse P2-2) */
    private function auditOnBehalf(Request $request, string $step, DeliveryStop $stop, User $driver, ?array $tranches, ?array $previous): void
    {
        try {
            app(AuditLogService::class)->write([
                'branch_id'   => (int) $stop->branch_id,
                'user_id'     => (int) $request->user()?->id,
                'action'      => 'delivery.pos_on_behalf',
                'resource'    => 'order',
                'resource_id' => (int) $stop->order_id,
                'payload'     => ['step' => $step, 'stop_id' => (int) $stop->id, 'driver_id' => (int) $driver->id,
                    'collect_method' => $stop->collect_method, 'collected_cents' => (int) $stop->amount_collected_cents,
                    'tranches' => $tranches, 'reassigned_from' => $previous],
                'ip'          => (string) ($request->ip() ?? ''),
                'user_agent'  => substr((string) $request->userAgent(), 0, 512),
            ]);
        } catch (\Throwable $e) {
            // L'action a eu lieu (la voie officielle a écrit son propre journal) : une trace manquante est signalée, jamais avalée.
            Log::error('delivery.pos_on_behalf.audit_failed', ['error' => $e->getMessage(), 'stop_id' => $stop->id]);
        }
    }

    private function presentCustomer(int $userId): array
    {
        $u = User::withoutGlobalScope(BranchScope::class)->find($userId);

        return [
            'id'             => (int) $u->id,
            'name'           => (string) $u->name,
            'phone'          => (string) $u->phone,
            'email'          => $u->email,
            'email_verified' => $u->email_verified_at !== null && $u->email !== null,
            'addresses'      => Address::query()->where('user_id', $u->id)->orderByDesc('id')->get()->map(fn (Address $a) => $this->presentAddress($a))->all(),
        ];
    }

    private function presentAddress(Address $a): array
    {
        $branch = Branch::query()->orderBy('id')->first();
        $quote = ['allowed' => false, 'fee' => 0.0, 'tier' => 'unknown', 'suggest_uber_eats' => false];
        $legacy = config('delivery.geocoder.enabled', true) && blank($a->city) && blank($a->postal_code);
        if ($legacy) {
            // Adresse d'avant le géocodage serveur : jamais facturée, à ressaisir.
            $quote = ['allowed' => false, 'fee' => 0.0, 'tier' => 'unverified', 'suggest_uber_eats' => false];
        } elseif ($branch && $a->geocode_status === 'OK' && is_numeric($a->latitude) && is_numeric($a->longitude)) {
            try {
                $km = $this->quotes->distanceFromBranch($branch, (float) $a->latitude, (float) $a->longitude);
                $quote = $this->tariff->quote($km, $a->city, $a->postal_code) + ['distance_km' => round($km, 2)];
            } catch (GeocodeUnavailableException) {
            }
        }

        return [
            'id' => (int) $a->id, 'address' => (string) $a->address, 'apartment' => $a->apartment,
            'city' => $a->city, 'postal_code' => $a->postal_code,
            'allowed' => $quote['allowed'], 'fee' => $quote['fee'], 'tier' => $quote['tier'],
            'suggest_uber_eats' => $quote['suggest_uber_eats'], 'distance_km' => $quote['distance_km'] ?? null,
        ];
    }

    private function reasonMessage(string $reason): string
    {
        return match ($reason) {
            'phone_invalid'   => 'Ce numéro de téléphone n\'est pas valide.',
            'staff_phone'     => 'Ce numéro appartient à un compte de l\'équipe.',
            'deleted_account' => 'Ce compte client a été supprimé.',
            default           => 'Impossible de créer le compte client.',
        };
    }
}
