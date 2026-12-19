/**
 * [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] Ce que l'écran d'accueil de la caisse range où.
 *
 * « Si le caissier principal est absent, l'autre ne connaît rien : il regarde la caisse et doit pouvoir encaisser — les commandes
 * de la borne À PART, les commandes par téléphone à part. » Et une livraison partie avec le livreur doit se voir comme telle, pas
 * rester « prête » des heures.
 *
 * Fonctions PURES (aucun appel réseau) : `tests/js/filesCaisse.spec.js` les verrouille.
 */
import orderTypeEnum from '../enums/modules/orderTypeEnum';
import orderStatusEnum from '../enums/modules/orderStatusEnum';

function entier(v) {
    const n = parseInt(v, 10);
    return Number.isFinite(n) ? n : null;
}

/**
 * Commande venue de la BORNE. Même règle que le serveur (`CounterCollectQueue`) : source « kiosk », ou donnée héritée sans
 * source portant un type borne / à emporter. Tout le reste (téléphone, comptoir différé, site accepté) n'est PAS la borne.
 */
export function estBorne(commande) {
    const source = String(commande?.source_surface ?? '').trim().toLowerCase();
    if (source === 'kiosk') return true;
    if (source !== '') return false;
    const type = entier(commande?.order_type);
    return type === orderTypeEnum.KIOSK || type === orderTypeEnum.TAKEAWAY;
}

/** La file « à encaisser » coupée en deux : borne / téléphone & comptoir. L'ordre d'arrivée est conservé. */
export function partagerAEncaisser(commandes) {
    const borne = [];
    const autres = [];
    for (const c of Array.isArray(commandes) ? commandes : []) {
        if (!c) continue;
        (estBorne(c) ? borne : autres).push(c);
    }
    return { borne, autres };
}

const EN_CUISINE = [orderStatusEnum.PENDING, orderStatusEnum.ACCEPT, orderStatusEnum.PREPARING];

/**
 * Les arrêts de livraison NON terminés, en trois étapes, d'après la planche `pos-delivery/board` :
 * - `cuisine`  : la cuisine ne l'a pas encore marquée prête ;
 * - `aPartir`  : prête, le livreur n'est pas parti ;
 * - `enRoute`  : partie, pas encore remise.
 * Une commande annulée n'apparaît nulle part (rien à faire) ; un arrêt confié à Uber garde son étape mais porte `uber: true`
 * (la caisse n'agit pas à la place du coursier Uber).
 */
export function etapesLivraison(tournees) {
    const etapes = { cuisine: [], aPartir: [], enRoute: [] };
    for (const t of Array.isArray(tournees) ? tournees : []) {
        for (const s of Array.isArray(t?.stops) ? t.stops : []) {
            if (!s || s.delivered_at || s.cancelled) continue;
            const arret = {
                ...s,
                wave_at: t.wave_at,
                time: t.time,
                day_label: t.day_label ?? null,
                is_today: t.is_today ?? true,
                uber: s.dispatch === 'uber',
            };
            if (s.left_at) etapes.enRoute.push(arret);
            else if (entier(s.order_status) === orderStatusEnum.PREPARED) etapes.aPartir.push(arret);
            else if (EN_CUISINE.includes(entier(s.order_status))) etapes.cuisine.push(arret);
            else if (entier(s.order_status) === orderStatusEnum.OUT_FOR_DELIVERY) etapes.enRoute.push(arret);
        }
    }
    const parHeure = (a, b) => String(a.wave_at).localeCompare(String(b.wave_at));
    etapes.cuisine.sort(parHeure);
    etapes.aPartir.sort(parHeure);
    etapes.enRoute.sort(parHeure);
    return etapes;
}

/** Identifiants des commandes suivies par le panneau Livraisons : elles quittent « Prêt à livrer » (une seule place à l'écran). */
export function commandesSuiviesEnLivraison(tournees) {
    const ids = new Set();
    for (const t of Array.isArray(tournees) ? tournees : []) {
        for (const s of Array.isArray(t?.stops) ? t.stops : []) {
            if (s && !s.delivered_at && s.dispatch !== 'uber' && entier(s.order_id)) ids.add(entier(s.order_id));
        }
    }
    return ids;
}

/** Libellé de ce qu'il reste à encaisser à la porte (« 27,50 € espèces à encaisser » / « Déjà payée »). */
export function libelleEncaissement(arret, formatPrix = (n) => `${Number(n).toFixed(2).replace('.', ',')} €`) {
    const du = Number(arret?.amount_due ?? 0);
    if (!(du > 0)) return 'Déjà payée';
    const mode = {
        cash: 'espèces',
        card: 'carte',
        meal_voucher: 'titre-restaurant',
    }[String(arret?.collect_method ?? '')] || 'à la porte';
    return `${formatPrix(du)} ${mode} à encaisser`;
}
