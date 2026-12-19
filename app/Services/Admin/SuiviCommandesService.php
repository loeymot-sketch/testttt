<?php

namespace App\Services\Admin;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusTransition;
use App\Models\User;
use App\Support\Order\CompositionCompactor;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * [SUIVI COMMANDES 2026-12-18] Espace du patron : TOUTES les commandes, en lecture seule.
 *
 * DEMANDE PROPRIÉTAIRE
 * --------------------
 * « Un espace admin de suivi de commande, qui ne s'affiche pas sur la caisse : les commandes en cours,
 * en préparation, et toutes celles qui ont été annulées. Chaque commande avec ce qu'il y a dedans — produit,
 * taille, supplément —, son total, le total de la journée. Même annulée, la valeur reste visible. »
 *
 * CE QUE CE SERVICE FAIT ET NE FAIT PAS
 * -------------------------------------
 *  • LIT `orders`, `order_items` et `order_status_transitions`. N'écrit RIEN, ne touche ni le prix, ni la chaîne
 *    fiscale, ni la machine à états : aucune zone gelée n'est concernée.
 *  • Lit AVEC les lignes supprimées (`withTrashed`) : `OrderService::destroy` met la commande ET ses lignes en
 *    « supprimé » (jamais d'effacement réel) — une commande supprimée à la caisse doit rester visible du patron,
 *    marquée comme telle, avec sa valeur.
 *  • Une commande ANNULÉE garde ses lignes et son total : on les montre, et on les additionne à part — jamais dans
 *    le chiffre d'affaires de la journée.
 *
 * VOCABULAIRE (les trois groupes ne se recouvrent jamais)
 * ------------------------------------------------------
 *  • en_cours  : reçue, acceptée, en préparation, prête, en livraison — et NON supprimée.
 *  • annulees  : annulée, refusée, retournée, OU supprimée.
 *  • terminees : livrée / remise.
 */
class SuiviCommandesService
{
    public const EN_COURS = [
        OrderStatus::PENDING,
        OrderStatus::ACCEPT,
        OrderStatus::PREPARING,
        OrderStatus::PREPARED,
        OrderStatus::OUT_FOR_DELIVERY,
    ];

    public const ANNULEES = [
        OrderStatus::CANCELED,
        OrderStatus::REJECTED,
        OrderStatus::RETURNED,
    ];

    private const LIBELLES_STATUT = [
        OrderStatus::PENDING          => 'Reçue',
        OrderStatus::ACCEPT           => 'Acceptée',
        OrderStatus::PREPARING        => 'En préparation',
        OrderStatus::PREPARED         => 'Prête',
        OrderStatus::OUT_FOR_DELIVERY => 'En livraison',
        OrderStatus::DELIVERED        => 'Terminée',
        OrderStatus::CANCELED         => 'Annulée',
        OrderStatus::REJECTED         => 'Refusée',
        OrderStatus::RETURNED         => 'Retournée',
    ];

    private const LIBELLES_PAIEMENT = [
        PaymentStatus::PAID            => 'Payée',
        PaymentStatus::UNPAID          => 'Non payée',
        PaymentStatus::PENDING_COUNTER => 'À encaisser au comptoir',
        PaymentStatus::REFUNDED        => 'Remboursée',
    ];

    private const LIBELLES_TYPE = [
        OrderType::DELIVERY     => 'Livraison',
        OrderType::TAKEAWAY     => 'À emporter',
        OrderType::POS          => 'Caisse',
        OrderType::DINING_TABLE => 'Sur place',
        OrderType::KIOSK        => 'Borne',
    ];

    private const LIBELLES_SURFACE = [
        'kiosk'     => 'Borne',
        'pos'       => 'Caisse',
        'admin'     => 'Caisse',
        'phone'     => 'Téléphone',
        'web'       => 'Site',
        'delivery'  => 'Livraison',
        'uber_eats' => 'Uber',
        'wheel'     => 'Roue',
        'refund'    => 'Remboursement',
    ];

    private const LIBELLES_RAISON = [
        'tpe_cancel_user'  => 'Paiement abandonné par le client',
        'tpe_declined'     => 'Carte refusée',
        'tpe_timeout'      => 'Terminal de paiement sans réponse',
        'cashier_void'     => 'Annulée par le caissier',
        'customer_request' => 'Demande du client',
        'stockout'         => 'Rupture de stock',
        'kitchen_reject'   => 'Refusée par la cuisine',
        'duplicate'        => 'Doublon',
        'manager_override' => 'Décision du responsable',
        'system_timeout'   => 'Délai dépassé',
        'payment_failed'   => 'Paiement échoué',
        'other'            => 'Autre raison',
    ];

    /** Combien de jours le tableau « jour par jour » remonte. */
    public const JOURS_HISTORIQUE = 14;

    private const PAR_PAGE = 40;

    /**
     * @param  string  $date  AAAA-MM-JJ — la journée du résumé et de la liste « terminées / annulées / toutes ».
     * @param  string  $vue   en_cours | annulees | terminees | toutes
     * @return array{date:string, vue:string, resume:array, jours:array, commandes:array, meta:array}
     */
    public function lire(string $date, string $vue, ?string $recherche, int $page): array
    {
        $jour = Carbon::createFromFormat('Y-m-d', $date)->startOfDay();

        $liste = $this->requeteListe($jour->toDateString(), $vue, $recherche);
        $pagination = $liste->paginate(self::PAR_PAGE, ['*'], 'page', max(1, $page));

        return [
            'date'      => $jour->toDateString(),
            'vue'       => $vue,
            'resume'    => $this->resume($jour->toDateString()),
            'periodes'  => $this->periodes($jour),
            'jours'     => $this->jours($jour),
            'commandes' => $this->presenter($pagination),
            'meta'      => [
                'current_page' => $pagination->currentPage(),
                'last_page'    => $pagination->lastPage(),
                'per_page'     => $pagination->perPage(),
                'total'        => $pagination->total(),
            ],
        ];
    }

    /**
     * Chiffre d'affaires par période, jusqu'à la date choisie : le jour, la semaine (depuis lundi), le mois.
     * `ca` = commandes non annulées ; `annule` = annulées ou supprimées ; `total` = tout ce qui a été saisi.
     *
     * @return array<string,array{libelle:string,du:string,au:string,nb_valides:int,ca:float,nb_annulees:int,annule:float,total:float}>
     */
    private function periodes(Carbon $fin): array
    {
        $defs = [
            'jour'    => ['Jour', $fin->copy()],
            'semaine' => ['Semaine (depuis lundi)', $fin->copy()->startOfWeek(Carbon::MONDAY)],
            'mois'    => ['Mois', $fin->copy()->startOfMonth()],
        ];
        $expr = $this->exprJour();
        $out = [];
        foreach ($defs as $cle => [$libelle, $debut]) {
            $l = Order::withTrashed()
                ->whereRaw($expr . ' BETWEEN ? AND ?', [$debut->toDateString(), $fin->toDateString()])
                ->selectRaw(
                    'SUM(CASE WHEN orders.deleted_at IS NULL AND orders.status NOT IN (' . $this->liste(self::ANNULEES) . ') THEN 1 ELSE 0 END) AS nb_valides, '
                    . 'SUM(CASE WHEN orders.deleted_at IS NULL AND orders.status NOT IN (' . $this->liste(self::ANNULEES) . ') THEN orders.total ELSE 0 END) AS ca, '
                    . 'SUM(CASE WHEN orders.deleted_at IS NOT NULL OR orders.status IN (' . $this->liste(self::ANNULEES) . ') THEN 1 ELSE 0 END) AS nb_annulees, '
                    . 'SUM(CASE WHEN orders.deleted_at IS NOT NULL OR orders.status IN (' . $this->liste(self::ANNULEES) . ') THEN orders.total ELSE 0 END) AS annule'
                )
                ->first();
            $ca = $this->euros($l->ca ?? 0);
            $an = $this->euros($l->annule ?? 0);
            $out[$cle] = [
                'libelle'     => $libelle,
                'du'          => $debut->toDateString(),
                'au'          => $fin->toDateString(),
                'nb_valides'  => (int) ($l->nb_valides ?? 0),
                'ca'          => $ca,
                'nb_annulees' => (int) ($l->nb_annulees ?? 0),
                'annule'      => $an,
                'total'       => round($ca + $an, 2),
            ];
        }

        return $out;
    }

    private const LIBELLES_EVENT = ['insert' => 'Créée', 'update' => 'Modifiée', 'delete' => 'Effacée de la base'];

    /**
     * Journal de sécurité (table `order_journal`, remplie par la base elle-même, jamais modifiable).
     *
     * @return array{total:int, depuis:?string, derniere:?string, sans_entree:int, disparues:list<array<string,mixed>>, recents:list<array<string,mixed>>}
     */
    public function journal(): array
    {
        $branche = (new \App\Models\Scopes\BranchScope())->branch();
        $base = static fn () => DB::table('order_journal')->when((int) $branche !== 0, fn ($q) => $q->where('branch_id', $branche));

        $total = (int) $base()->count();
        $depuis = $base()->min('recorded_at');
        $derniere = $base()->max('recorded_at');

        // Commandes (même supprimées) postérieures au début du journal et SANS aucune entrée : le journal a raté quelque chose.
        $sansEntree = $depuis === null ? 0 : Order::withTrashed()
            ->where('orders.created_at', '>=', $depuis)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('order_journal')
                    ->whereColumn('order_journal.order_id', 'orders.id')->where('order_journal.entity', 'order');
            })->count();

        $effacees = $base()->where('entity', 'order')->where('event', 'delete')->orderByDesc('id')->limit(50)->get();
        $ids = $effacees->pluck('order_id')->all();

        $photosLignes = $ids === [] ? collect() : $base()->where('entity', 'line')->whereIn('order_id', $ids)
            ->orderBy('id')->get()->groupBy('order_id')
            ->map(fn ($rows) => $rows->groupBy('row_id')->map(fn ($r) => $r->last())->values());

        $items = \App\Models\Item::withTrashed()->whereIn('id', $photosLignes->flatten(1)->map(fn ($r) => (json_decode($r->snapshot, true)['item_id'] ?? null))->filter()->unique()->all())->pluck('name', 'id');
        $annulations = $ids === [] ? [] : $this->annulations($ids);

        $disparues = $effacees->map(function ($e) use ($photosLignes, $items, $annulations): array {
            $s = json_decode($e->snapshot, true) ?: [];
            $statut = (int) ($s['status'] ?? 0);

            return [
                'id'         => (int) $e->order_id,
                'numero'     => (string) ($s['order_serial_no'] ?? ''),
                'file'       => $s['queue_number'] ?? null,
                'jour'       => $s['business_date'] ?? null,
                'statut'     => self::LIBELLES_STATUT[$statut] ?? 'Statut ' . $statut,
                'total'      => $this->euros($s['total'] ?? 0),
                'effacee_le' => Carbon::parse($e->recorded_at)->timezone(config('app.timezone'))->format('d/m/Y H:i'),
                'annulation' => $annulations[(int) $e->order_id] ?? null,
                'lignes'     => ($photosLignes->get($e->order_id) ?? collect())->map(function ($r) use ($items): array {
                    $d = json_decode($r->snapshot, true) ?: [];
                    $l = new OrderItem();
                    $l->forceFill($d);
                    $l->setRelation('orderItem', isset($d['item_id'], $items[$d['item_id']]) ? (new \App\Models\Item())->forceFill(['name' => $items[$d['item_id']]]) : null);

                    return $this->ligne($l);
                })->all(),
            ];
        })->all();

        $recents = $base()->orderByDesc('id')->limit(60)->get();
        $idsRecents = $recents->pluck('order_id')->unique()->all();
        $numeros = Order::withTrashed()->whereIn('id', $idsRecents)->pluck('order_serial_no', 'id');
        // Commande effacée de la base : son numéro ne vit plus que dans les photos du journal.
        foreach ($base()->where('entity', 'order')->whereIn('order_id', $idsRecents)->orderBy('id')->get() as $o) {
            $n = (json_decode($o->snapshot, true) ?: [])['order_serial_no'] ?? null;
            if ($n && ! isset($numeros[$o->order_id])) {
                $numeros[$o->order_id] = $n;
            }
        }

        return [
            'total'       => $total,
            'depuis'      => $depuis ? Carbon::parse($depuis)->timezone(config('app.timezone'))->format('d/m/Y H:i') : null,
            'derniere'    => $derniere ? Carbon::parse($derniere)->timezone(config('app.timezone'))->format('d/m/Y H:i') : null,
            'sans_entree' => (int) $sansEntree,
            'disparues'   => $disparues,
            'recents'     => $recents->map(function ($r) use ($numeros): array {
                $s = json_decode($r->snapshot, true) ?: [];
                $ligne = $r->entity === 'line';

                return [
                    'le'        => Carbon::parse($r->recorded_at)->timezone(config('app.timezone'))->format('d/m H:i:s'),
                    'order_id'  => (int) $r->order_id,
                    'numero'    => (string) ($numeros[$r->order_id] ?? ($s['order_serial_no'] ?? '')),
                    'objet'     => $ligne ? 'Ligne' : 'Commande',
                    'evenement' => self::LIBELLES_EVENT[$r->event] ?? $r->event,
                    'detail'    => $ligne
                        ? 'Quantité ' . ((int) ($s['quantity'] ?? 0)) . ' — ' . number_format((float) ($s['total_price'] ?? 0), 2, ',', ' ') . ' €'
                        : (self::LIBELLES_STATUT[(int) ($s['status'] ?? 0)] ?? '') . ' — ' . number_format((float) ($s['total'] ?? 0), 2, ',', ' ') . ' €'
                            . (! empty($s['deleted_at']) ? ' (supprimée)' : ''),
                ];
            })->all(),
        ];
    }

    /** Expression SQL de la « journée » d'une commande (jour comptable, sinon jour de création). */
    private function exprJour(): string
    {
        return 'COALESCE(orders.business_date, DATE(orders.created_at))';
    }

    private function requeteListe(string $date, string $vue, ?string $recherche)
    {
        $q = Order::withTrashed();

        if ($vue === 'en_cours') {
            // Une commande restée « en cours » depuis hier est EXACTEMENT ce que le patron veut voir : pas de filtre de date.
            $q->whereNull('orders.deleted_at')->whereIn('orders.status', self::EN_COURS);
        } else {
            $q->whereRaw($this->exprJour() . ' = ?', [$date]);
            if ($vue === 'annulees') {
                $q->where(function ($w) {
                    $w->whereIn('orders.status', self::ANNULEES)->orWhereNotNull('orders.deleted_at');
                });
            } elseif ($vue === 'terminees') {
                $q->whereNull('orders.deleted_at')->where('orders.status', OrderStatus::DELIVERED);
            }
        }

        $recherche = trim((string) $recherche);
        if ($recherche !== '') {
            $motif = '%' . addcslashes($recherche, '%_\\') . '%';
            $q->where(function ($w) use ($motif) {
                $w->where('orders.order_serial_no', 'like', $motif)
                    ->orWhere('orders.queue_number', 'like', $motif)
                    ->orWhere('orders.pos_customer_name', 'like', $motif);
            });
        }

        // Les plus récentes d'abord ; « en cours » : les plus anciennes d'abord (la plus en retard est en haut).
        return $vue === 'en_cours'
            ? $q->orderBy('orders.id')
            : $q->orderByDesc('orders.id');
    }

    /** Chiffres de la journée choisie, et ce qui est en cours MAINTENANT (toutes dates). */
    private function resume(string $date): array
    {
        $ligne = Order::withTrashed()
            ->whereRaw($this->exprJour() . ' = ?', [$date])
            ->selectRaw(
                'SUM(CASE WHEN orders.deleted_at IS NULL AND orders.status NOT IN (' . $this->liste(self::ANNULEES) . ') THEN 1 ELSE 0 END) AS nb_valides, '
                . 'SUM(CASE WHEN orders.deleted_at IS NULL AND orders.status NOT IN (' . $this->liste(self::ANNULEES) . ') THEN orders.total ELSE 0 END) AS total_valides, '
                . 'SUM(CASE WHEN orders.deleted_at IS NOT NULL OR orders.status IN (' . $this->liste(self::ANNULEES) . ') THEN 1 ELSE 0 END) AS nb_annulees, '
                . 'SUM(CASE WHEN orders.deleted_at IS NOT NULL OR orders.status IN (' . $this->liste(self::ANNULEES) . ') THEN orders.total ELSE 0 END) AS total_annulees'
            )
            ->first();

        $enCours = Order::query()
            ->whereIn('status', self::EN_COURS)
            ->selectRaw('COUNT(*) AS nb, COALESCE(SUM(total), 0) AS total')
            ->first();

        return [
            'valides' => ['nombre' => (int) ($ligne->nb_valides ?? 0), 'total' => $this->euros($ligne->total_valides ?? 0)],
            'annulees' => ['nombre' => (int) ($ligne->nb_annulees ?? 0), 'total' => $this->euros($ligne->total_annulees ?? 0)],
            'en_cours' => ['nombre' => (int) ($enCours->nb ?? 0), 'total' => $this->euros($enCours->total ?? 0)],
        ];
    }

    /** Jour par jour, sur les JOURS_HISTORIQUE derniers jours se terminant à la date choisie. */
    private function jours(Carbon $fin): array
    {
        $debut = $fin->copy()->subDays(self::JOURS_HISTORIQUE - 1);
        $expr = $this->exprJour();

        $lignes = Order::withTrashed()
            ->whereRaw($expr . ' BETWEEN ? AND ?', [$debut->toDateString(), $fin->toDateString()])
            ->selectRaw(
                $expr . ' AS jour, '
                . 'SUM(CASE WHEN orders.deleted_at IS NULL AND orders.status NOT IN (' . $this->liste(self::ANNULEES) . ') THEN 1 ELSE 0 END) AS nb_valides, '
                . 'SUM(CASE WHEN orders.deleted_at IS NULL AND orders.status NOT IN (' . $this->liste(self::ANNULEES) . ') THEN orders.total ELSE 0 END) AS total_valides, '
                . 'SUM(CASE WHEN orders.deleted_at IS NOT NULL OR orders.status IN (' . $this->liste(self::ANNULEES) . ') THEN 1 ELSE 0 END) AS nb_annulees, '
                . 'SUM(CASE WHEN orders.deleted_at IS NOT NULL OR orders.status IN (' . $this->liste(self::ANNULEES) . ') THEN orders.total ELSE 0 END) AS total_annulees'
            )
            ->groupByRaw($expr)
            ->get()
            ->keyBy(fn ($l) => (string) $l->jour);

        $out = [];
        for ($d = $fin->copy(); $d->gte($debut); $d->subDay()) {
            $l = $lignes->get($d->toDateString());
            $out[] = [
                'date'           => $d->toDateString(),
                'nb_valides'     => (int) ($l->nb_valides ?? 0),
                'total_valides'  => $this->euros($l->total_valides ?? 0),
                'nb_annulees'    => (int) ($l->nb_annulees ?? 0),
                'total_annulees' => $this->euros($l->total_annulees ?? 0),
            ];
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function presenter(LengthAwarePaginator $page): array
    {
        /** @var Collection<int,Order> $commandes */
        $commandes = collect($page->items());
        if ($commandes->isEmpty()) {
            return [];
        }

        $ids = $commandes->pluck('id')->all();

        // Lignes AVEC les supprimées : une commande supprimée à la caisse garde ses lignes visibles.
        $lignes = OrderItem::withTrashed()
            ->whereIn('order_id', $ids)
            ->with('orderItem')
            ->orderBy('id')
            ->get()
            ->groupBy('order_id');

        $annulations = $this->annulations($ids);

        return $commandes->map(function (Order $o) use ($lignes, $annulations): array {
            $statut = (int) $o->status;
            $supprimee = $o->deleted_at !== null;
            $annulee = $supprimee || in_array($statut, self::ANNULEES, true);

            return [
                'id'            => $o->id,
                'numero'        => (string) $o->order_serial_no,
                'file'          => $o->queue_number,
                'jour'          => $o->business_date?->toDateString() ?? $o->created_at?->toDateString(),
                'heure'         => $o->created_at?->copy()->timezone(config('app.timezone'))->format('H:i'),
                'origine'       => $this->origine($o),
                'type'          => self::LIBELLES_TYPE[(int) $o->order_type] ?? null,
                'client'        => $o->pos_customer_name ?: null,
                'statut'        => $supprimee ? 'Supprimée' : (self::LIBELLES_STATUT[$statut] ?? 'Statut ' . $statut),
                'statut_code'   => $statut,
                'groupe'        => $annulee ? 'annulee' : (in_array($statut, self::EN_COURS, true) ? 'en_cours' : 'terminee'),
                'paiement'      => self::LIBELLES_PAIEMENT[(int) $o->payment_status] ?? null,
                'total'         => $this->euros($o->total),
                'remise'        => $this->euros($o->discount),
                'annulation'    => $annulee ? ($annulations[$o->id] ?? null) : null,
                'supprimee_le'  => $supprimee ? $o->deleted_at->copy()->timezone(config('app.timezone'))->format('d/m/Y H:i') : null,
                'lignes'        => ($lignes->get($o->id) ?? collect())->map(fn (OrderItem $l): array => $this->ligne($l))->values()->all(),
            ];
        })->all();
    }

    /** @return array<string,mixed> */
    private function ligne(OrderItem $l): array
    {
        $compo = CompositionCompactor::forLine($l);

        return [
            'nom'         => $l->manual_label ?: ($l->orderItem?->name ?: 'Produit #' . $l->item_id . ' (retiré du catalogue)'),
            'quantite'    => (int) $l->quantity,
            'prix'        => $this->euros($l->price),
            'total'       => $this->euros($l->total_price),
            'options'     => $compo['options'] ?? [],
            'supplements' => $compo['extras'] ?? [],
            'formule'     => $compo['addons'] ?? [],
            'consigne'    => $l->instruction ?: null,
            'supprimee'   => $l->deleted_at !== null,
        ];
    }

    /**
     * Dernière annulation de chaque commande : qui, quand, pourquoi (journal `order_status_transitions`).
     *
     * @param  list<int>  $ids
     * @return array<int,array{raison:?string,par:?string,le:?string}>
     */
    private function annulations(array $ids): array
    {
        $rows = OrderStatusTransition::query()
            ->whereIn('order_id', $ids)
            ->whereIn('to_status', self::ANNULEES)
            ->where('order_type', 'like', '%Order%')
            ->orderBy('id')
            ->get();

        $noms = User::query()
            ->whereIn('id', $rows->pluck('actor_id')->filter()->unique()->all())
            ->pluck('name', 'id');

        $out = [];
        foreach ($rows as $t) {
            $raison = trim((string) $t->reason);
            $out[(int) $t->order_id] = [
                'raison' => $raison === '' ? null : (self::LIBELLES_RAISON[$raison] ?? $raison),
                'par'    => $t->actor_id ? ($noms[$t->actor_id] ?? null) : null,
                'le'     => $t->occurred_at?->copy()->timezone(config('app.timezone'))->format('d/m/Y H:i'),
            ];
        }

        return $out;
    }

    private function origine(Order $o): ?string
    {
        $surface = strtolower(trim((string) $o->source_surface));
        if ($surface !== '' && isset(self::LIBELLES_SURFACE[$surface])) {
            return self::LIBELLES_SURFACE[$surface];
        }

        return self::LIBELLES_TYPE[(int) $o->order_type] ?? null;
    }

    /** @param list<int> $codes */
    private function liste(array $codes): string
    {
        return implode(',', array_map('intval', $codes));
    }

    private function euros(mixed $v): float
    {
        return round((float) $v, 2);
    }
}
