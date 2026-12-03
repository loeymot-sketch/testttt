/**
 * [KITCHEN-SYMBOLS 2026-06-28] Owner spec — symbolic composition for the kitchen.
 *
 * The kitchen screen (KDS) AND the printed kitchen ticket must read FAST. Instead
 * of "Viande : Poulet mariné / Sauce : Samouraï / Salade, Tomate, Oignon" the cook
 * gets ONE line of short codes:
 *
 *   Line 1 : [Support] | [Produit] | [Taille] | [Viande(s)] | [Crudités] | [Sauce(s)]
 *            e.g.  G | SANDWICH | P | STO | SAM
 *   Line 2 : paid supplements, full name, "+ Cheddar" (NO sauce — sauces live on Line 1)
 *   Line 3 : "MENU" (formule) or "F" (frites), nothing otherwise
 *
 * [MEGA-BORNE 2026-07-22 owner]
 *   - Sauce(s): the product's 1st (included) sauce AND its extra sauce(s) are written
 *     TOGETHER in the Line-1 Sauce(s) slot ("FRO MAY"); the extra sauce is NO LONGER a
 *     "+ Sauce supplémentaire" line. The menu/frites sauce stays on Line 2.
 *   - Tacos: the [Taille] slot is DROPPED (kitchen shows the meats instead — "K P").
 *
 * Empty slots are omitted. Tacos have no bread question but the cook still sees the
 * support first, defaulting to Galette (G) — a tacos is always a galette.
 *
 * The PHP twin (App\Services\Hardware\KitchenTicketSymbolicFormatter) MUST stay in
 * lockstep with this table so the printed ticket and the screen match exactly.
 */

import { categorize, extractFormuleDrinkLines, isDrinkName, kdsVariationGroupValue, sanitizeKdsInstruction } from './kdsCustomization.js';
import { kdsInstructionVisualClass } from './kdsLineSemantics.js';
// `claimedFormuleBadge` vit dans kdsBundledAddons.js (module sans import) pour
// rester atteignable AUSSI depuis kdsCustomization.js sans cycle d'import.
// Ré-exporté ici : c'est le module que les surfaces cuisine importent déjà.
import { claimedFormuleBadge } from './kdsBundledAddons.js';

export { claimedFormuleBadge };

/** lowercase, strip diacritics, collapse spaces — for keyword matching. */
function normalize(s) {
    return String(s || '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        // [TICKET-WIDTHSAFE 2026-07-01] Parité PHP : NFD ne décompose pas les ligatures →
        // « Œuf » → « oeuf » (symbole « OEU »), jamais « ŒUF »/« UF ».
        .replace(/œ/g, 'oe')
        .replace(/æ/g, 'ae')
        .trim();
}

// ── Symbol tables (owner) ────────────────────────────────────────────────────

const MEAT_TABLE = [
    [/hach|steak|b[oe]uf/, 'K'],
    [/poulet/, 'P'],
    [/tender/, 'Tender'],
    [/nugget/, 'Nug'],
    [/mexic/, 'Mex'],
    [/fricadelle/, 'Frec'],
    [/cordon/, 'Cordon'],
];

const SAUCE_TABLE = [
    [/mayo/, 'MAY'],
    [/samou/, 'SAM'],
    [/hannibal/, 'HAN'],
    [/curry/, 'CURY'],
    [/andalouse/, 'AND'],
    [/blanche/, 'BL'],
    [/ketchup/, 'KTP'],
    [/burger/, 'Burg'],
    [/algerien/, 'ALG'],
    [/barbecue|bbq/, 'BBQ'],
    // Harissa = HH so it cannot be confused with Hannibal (HAN).
    [/harissa/, 'HH'],
    [/fromage/, 'FRO'],
    [/spicy/, 'SPI'],
];

const CRUDITE_TABLE = [
    [/salade/, 'S'],
    [/tomate/, 'T'],
    // [OWNER8 2026-07-06] Oignons CUITS → O̲ (O + U+0332 combining low line) —
    // AVANT /oignon/ (sinon le cru matcherait d'abord). Écran : rendu natif dans
    // {{ line.label }}. Ticket : EscPosCommandBuilder::encodeForPrinter traduit
    // X+U+0332 en soulignement matériel ESC - 1 X ESC - 0 (CP858 sans combining).
    // Jumeau STRICT : KitchenTicketSymbolicFormatter::CRUDITE_TABLE (même string).
    [/oignon.*cuit|cuit.*oignon/, 'O̲'],
    [/oignon/, 'O'],
];
/** Canonical print order of crudités → "STOO̲". */
const CRUDITE_ORDER = ['S', 'T', 'O', 'O̲'];

export function meatSymbol(name) {
    const n = normalize(name);
    // [OWNER 2026-07-31] Viande « mixte » dont le NOM contient plusieurs viandes (ex.
    // « Mixte (hachée + poulet) ») → affiche TOUTES ses lettres, pas seulement la 1ère (« K »).
    // Poulet (P) en tête si présent → « P K ». Contrat inchangé : 0 match = '', 1 viande = 1 lettre.
    // Jumeau STRICT : app/Services/Hardware/KitchenTicketSymbolicFormatter::meatSymbol (PHP).
    let syms = [];
    for (const [re, sym] of MEAT_TABLE) {
        if (re.test(n) && !syms.includes(sym)) syms.push(sym);
    }
    if (syms.length > 1 && syms.includes('P')) {
        syms = ['P', ...syms.filter(s => s !== 'P')];
    }
    return syms.join(' ');
}

export function sauceSymbol(name) {
    const n = normalize(name);
    if (/^(sans|pas\s+d[eu']|no|without)\s+sauces?\b/.test(n)) return 'X';
    for (const [re, sym] of SAUCE_TABLE) {
        if (re.test(n)) return sym;
    }
    // Unlisted sauce → 3-letter uppercase code (strip a leading "sauce ").
    return n.replace(/^sauce\s+/, '').slice(0, 3).toUpperCase();
}

export function cruditeSymbol(name) {
    const n = normalize(name);
    // [RETRAIT 2026-08-12] Jumeau STRICT de KitchenTicketSymbolicFormatter::cruditeSymbol.
    // « Sans oignons » n'est pas une garniture d'oignons : sans cette garde la table trouvait
    // « oignon » dans le refus et le repliait en « O », donc la cuisine en mettait. La négation
    // n'est reconnue qu'en TÊTE — « Sauce sans gluten » reste un ajout.
    if (/^(sans|pas\s+d[eu'])\b/.test(n) || /^(no|without|w\/o)\b/.test(n)) return '';
    for (const [re, sym] of CRUDITE_TABLE) {
        if (re.test(n)) return sym;
    }
    return '';
}

export function supportSymbol(name) {
    const n = normalize(name);
    if (/galette/.test(n)) return 'G';
    if (/pain/.test(n)) return 'S';
    return '';
}

/**
 * [MEGA-BORNE 2026-07-22 owner] Un TACOS n'affiche PAS de taille en cuisine : le nombre de
 * viandes (« K P ») porte l'info. Jumeau STRICT du PHP KitchenTicketSymbolicFormatter::isTacos()
 * (même regex sur le nom normalisé — parité écran↔ticket).
 */
function isTacos(name) {
    return /\btacos?\b/.test(normalize(name));
}

/**
 * Un item ADDON « Menu (Frites + Boisson) » / « Formule … » → affiché juste « MENU ».
 * [SYNC-BORNE 2026-07-01] Parité PHP : on NE matche QUE l'addon (menu + parenthèse, ou
 * « formule ») — surtout PAS un vrai produit "Menu Enfant Burger"/"Nuggets" qui DOIT
 * garder son identité sur l'écran cuisine.
 */
export function isMenuItem(name) {
    return /\bmenu\s*\(|\bformule\b/.test(normalize(name));
}

/**
 * [FRITES-SAUCE 2026-08-10] L'article vendu EST-IL une portion de frites ? (« Grande Frites »,
 * « Frites Seules »). Un conteneur de menu n'en est PAS un : il a son propre badge.
 * Jumeau PHP : OrderReceiptEscPosRenderer::isFriesProduct().
 */
export function estProduitFrites(name) {
    return /\bfrites?\b/.test(normalize(name)) && !isMenuItem(name);
}

/**
 * Sauce(s) frites du menu (depuis l'instruction) → SYMBOLE(s) court(s) (Andalouse → AND).
 *
 * [MULTIFRITES 2026-07-18] owner : « si le client a plusieurs sortes pour les frites, on
 * pourra lui mettre ça ». La sauce frites est un canal GRATUIT (dip frites, aucun extra/
 * prix) — quand le client en choisit plusieurs, le wizard écrit « Sauce frites : Ketchup,
 * Mayonnaise » et l'écran KDS + le ticket cuisine doivent les montrer TOUTES (« KTP MAY »),
 * pas seulement la 1ère. On mappe CHAQUE sauce du segment (split virgule, ordre de
 * sélection préservé) — 1 seule sauce reste un symbole unique (rétro-compatible). Jumeau
 * PHP : KitchenTicketSymbolicFormatter::fritesSauceSymbol().
 */
export function fritesSauceSymbol(instruction) {
    return fritesSauceNames(instruction).map((n) => sauceSymbol(n)).filter(Boolean).join(' ');
}

/**
 * [OWNER 2026-08-10] NOMS des sauces choisies POUR LES FRITES, dans l'ordre de sélection : la 1ʳᵉ
 * est offerte, les suivantes sont les suppléments facturés. Extrait de fritesSauceSymbol() pour
 * que le DÉCOMPTE des sauces payées s'appuie sur la même lecture que l'AFFICHAGE — deux lectures
 * séparées finiraient par diverger, et l'une des deux mentirait.
 * Jumeau STRICT : KitchenTicketSymbolicFormatter::fritesSauceNames().
 */
export function fritesSauceNames(instruction) {
    if (typeof instruction !== 'string' || instruction === '') return [];
    const m = instruction.match(/sauce\s*frites\s*:\s*([^\n]+)/i);
    return m ? splitSauceList(m[1]) : [];
}

/**
 * [MULTISAUCE 2026-07-18] Recover the NAME(s) of the extra sauce(s) that the FROZEN
 * wizards emit as a GENERIC, nameless "Sauce supplémentaire" item_extra. The identity
 * survives only in the free-text instruction:
 *   - caisse (pos-wizard.js:3805) : "… Sauce : <1ère>, <en plus…>" (1ère gratuite incluse)
 *   - borne/web (KioskWizardComponent.vue:2147) : "Sauces en plus : <en plus…>" (extras seuls)
 * "Sauce frites :" (dip frites gratuit, autre canal) n'est JAMAIS capté. Empty when
 * unparsable → callers render the generic label as before (retro-compatible). Price-
 * neutral display recovery. PHP twin: KitchenTicketSymbolicFormatter::extraSauceNames.
 */
export function extraSauceNames(instruction) {
    if (typeof instruction !== 'string' || instruction.trim() === '') return [];
    // Borne/web write ONLY the extras.
    let m = instruction.match(/sauces?\s+en\s+plus\s*:\s*([^\n.]+)/i)
        || instruction.match(/extra\s+sauces?\s*:\s*([^\n.]+)/i)
        // [GOAL #4 2026-10-02] libellé arabe de ar.json (kiosk.wizard.instruction.sauces_extra)
        || instruction.match(/صلصات\s+إضافية\s*:\s*([^\n.]+)/u);
    if (m) return splitSauceList(m[1]);
    // Caisse writes ALL sauces (1st = free variation, rest = paid extras). "Sauce frites :"
    // never matches ("Sauce" is not immediately followed by ":"). Alternation avoids a
    // lookbehind (portability of the browser bundle).
    m = instruction.match(/(?:^|[^\p{L}])sauces?\s*:\s*([^\n]+)/iu);
    if (m) return splitSauceList(m[1]).slice(1);
    return [];
}

/**
 * [MULTIVIANDE 2026-07-24] Recover the NAME(s) of the extra meat(s) the FROZEN wizards emit
 * as a GENERIC, nameless "Viande supplémentaire" item_extra (@2,50) — otherwise the cook reads
 * "⭐ Viande supplémentaire ×N" and does NOT know WHICH meat. Strict MIRROR of extraSauceNames():
 * the identity survives only in the free-text instruction, on a DEDICATED extra-meat line the
 * wizards write like the sauce one ("Sauces en plus : …") : "Viandes en plus : <noms>" — the
 * EXTRAS ONLY (the base meats already live in the snapshot lines → Line 1, never re-listed here).
 * Tolerant to the "Viande(s) supplémentaire(s) : …" wording, accents (é/e) and case. The bare
 * "Viandes : X, Y" composition line is NEVER parsed. Empty when unparsable → callers keep the
 * generic label. Price-neutral. PHP twin: KitchenTicketSymbolicFormatter::extraViandeNames.
 */
export function extraViandeNames(instruction) {
    if (typeof instruction !== 'string' || instruction.trim() === '') return [];
    const m = instruction.match(/viandes?\s+en\s+plus\s*:\s*([^\n.]+)/i)
        || instruction.match(/viandes?\s+suppl[ée]mentaires?\s*:\s*([^\n.]+)/i);
    if (m) return splitViandeList(m[1]);
    return [];
}

/**
 * [MULTISAUCE 2026-07-18] Display label naming the generic "Sauce supplémentaire" with
 * the recovered sauce name(s). [MULTIVIANDE 2026-07-24] Same mirror for the generic "Viande
 * supplémentaire" (@2,50) → "Viande supplémentaire : Poulet, Merguez". Any already-named
 * extra is unchanged. PHP twin: KitchenTicketSymbolicFormatter::extraDisplayName.
 */
export function extraDisplayName(name, instruction) {
    const label = String(name || '');
    if (/sauce\s*suppl/i.test(label)) {
        const names = extraSauceNames(instruction);
        return names.length ? `${label} : ${names.join(', ')}` : label;
    }
    // [2026-11-15] « Viande en plus » (Cayenne, Suprême en production) = même extra que « Viande supplémentaire ».
    if (/viande\s*(?:suppl|en\s+plus)/i.test(label)) {
        const names = extraViandeNames(instruction);
        return names.length ? `${label} : ${names.join(', ')}` : label;
    }
    return label;
}

/** Split a "A, B, C" sauce list → trimmed, non-empty names. */
function splitSauceList(raw) {
    // [INCIDENT TICKET CUISINE 2026-09-05] Jumeau strict de
    // KitchenTicketSymbolicFormatter::splitSauceList (PHP). Une instruction enchaîne les
    // rubriques sur UNE seule ligne — « Sauce : Mayonnaise, Supplément : Œuf (+0,90 €) ».
    // Découper naïvement sur la virgule coupait aussi celle du PRIX : « 90 € » devenait
    // un faux nom de sauce, imprimé en tête du ticket cuisine (commande 929 : « MAY 90 »),
    // et son jeton parasite masquait la vraie ligne « + Sauce supplémentaire ».
    //  1. on retire les montants entre parenthèses — leur virgule ne sépare rien ;
    //  2. on s'arrête à la première rubrique suivante : un segment portant un « : » est un
    //     nouveau libellé, plus une sauce. Aucun nom de sauce de la carte n'en contient.
    const sansMontants = String(raw).replace(/\([^)]*\)/gu, '');
    const out = [];
    for (const piece of sansMontants.split(',')) {
        const name = piece.trim();
        if (!name) continue;
        if (name.includes(':')) {
            // [GOAL #4 2026-10-02] CAUSE RACINE du « sauce supplémentaire sans nom » : la caisse colle
            // la rubrique suivante à la dernière sauce par une ESPACE — « …, Harissa Supplément :
            // Cheddar ». Jeter tout le morceau faisait disparaître la dernière sauce dès qu'un
            // supplément suivait. On garde ce qui PRÉCÈDE la rubrique.
            const m = name.match(RUBRIQUE_COLLEE);
            if (m && m[1].trim()) out.push(m[1].trim());
            break;
        }
        out.push(name);
    }
    return out;
}

/**
 * Rubriques écrites APRÈS la liste de sauces sur la même ligne. Jumeau strict de
 * KitchenTicketSymbolicFormatter::RUBRIQUE_COLLEE (PHP) — à faire bouger ensemble.
 */
const RUBRIQUE_COLLEE = /^(.+?)\s+(?:suppl[ée]ments?|viandes?(?:\s+en\s+plus)?|formule|sauce\s+frites|sauces?\s+en\s+plus|extra\s+sauces?|pain|boissons?|crudit[ée]s?|garnitures?|accompagnements?|menu|avec|sans|note)\s*:/iu;

/**
 * [MULTIVIANDE 2026-07-24] Split a "A, B, C" meat list → trimmed, "+"-stripped (legacy caisse
 * prefixes an extra with "+"), non-empty, DEDUPED (order-preserving). PHP twin:
 * KitchenTicketSymbolicFormatter::splitViandeList.
 */
function splitViandeList(raw) {
    const out = [];
    for (const token of String(raw).split(',')) {
        const name = token.trim().replace(/^\+\s*/, '').trim();
        if (name && !out.includes(name)) out.push(name);
    }
    return out;
}

// ── Composition decomposition ────────────────────────────────────────────────

export function readVariations(orderItem) {
    const snap = orderItem?.composition_snapshot;
    if (snap && Array.isArray(snap.lines) && snap.lines.length > 0) return snap.lines;
    return Array.isArray(orderItem?.item_variations) ? orderItem.item_variations : [];
}

export function readExtras(orderItem) {
    const snap = orderItem?.composition_snapshot;
    if (snap && Array.isArray(snap.extras) && snap.extras.length > 0) return snap.extras;
    return Array.isArray(orderItem?.item_extras) ? orderItem.item_extras : [];
}

export function readAddons(orderItem) {
    const snap = orderItem?.composition_snapshot;
    if (snap && Array.isArray(snap.addons) && snap.addons.length > 0) return snap.addons;
    return Array.isArray(orderItem?.item_addons) ? orderItem.item_addons : [];
}

/**
 * [FIX-1 2026-08-25 · P0 cuisine] Repli d'un extra dont l'entrée ne porte AUCUN champ de nom.
 * Même mot que le gabarit KDS hérité (`kdsExtraDisplayName`, corrigé le 2026-08-24) pour que
 * les deux écrans nomment la même chose de la même façon.
 * Jumeau STRICT : KitchenTicketSymbolicFormatter::EXTRA_SANS_NOM.
 */
export const EXTRA_SANS_NOM = 'Supplément';

export function extraName(e) {
    return e?.extra_name || e?.name || '';
}

export function addonName(a) {
    return a?.addon_name || a?.name || '';
}

/** Classify a Line-1 slot from its GROUP (with value-based fallback). */
export function classifyVariation(group, value) {
    const g = normalize(group);
    if (/viande|meat/.test(g)) return 'meat';
    if (/sauce/.test(g)) return 'sauce';
    if (/pain|galette|support|bread/.test(g)) return 'support';
    if (/taille|size|portion/.test(g)) return 'size';
    if (meatSymbol(value)) return 'meat';
    return 'other';
}

/**
 * [T3-CUISINE 2026-07-05] Code produit 3 lettres (Cayenne→CAY, Terminator→TER). 3 lettres du
 * DERNIER mot significatif → distingue « Menu Enfant Burger » (BUR) de « ... Nuggets » (NUG).
 * PARITÉ STRICTE avec le PHP KitchenTicketSymbolicFormatter::produitCode() (ticket == écran).
 */
const CODE_GENERIC_WORDS = ['menu', 'enfant', 'formule', 'grande', 'grand', 'petite', 'petit', 'mini', 'maxi', 'moyenne', 'moyen', 'box'];
// [F-KITCHEN-BOL-BASE 2026-07-15] Mots-catégorie dont la BASE distinctive suit (Bol Frites/Bol Riz).
// [OWNER 2026-08-10] « galette » ajouté pour la MÊME raison que « bol » : trois produits actifs
// (Galette Cayenne / Normale / pommes de terre) rendaient TOUS « GAL » et rien ne les distinguait.
const CODE_BASE_WORDS = ['bol', 'galette'];

/**
 * [OWNER 2026-08-10] Produits écrits EN TOUTES LETTRES sur l'écran et le ticket — jamais en code
 * 3 lettres. Jumeau STRICT : KitchenTicketSymbolicFormatter::CODE_ECRIT_EN_ENTIER (même liste,
 * même ordre, même comparaison sur le nom normalisé).
 */
// [OWNER 2026-11-12 · « pour les cinq tenders, écris-le en complet, là ça s'écrit que TEN »] « 5 Tenders » : le « 5 »
// était sauté comme une quantité et il ne restait que « TEN ». Écrit en entier : « 5 TENDERS ».
// [OWNER 2026-11-22] « frite », « sandwich », « hamburger » écrits en entier — voir le jumeau PHP pour la
// démonstration (les six frites sortaient toutes « FRI », « Sandwich 2 Viandes » sortait « SAN »).
const CODE_ECRIT_EN_ENTIER = ['cheese', 'chicken', 'menu enfant', 'tenders', 'frite', 'sandwich', 'hamburger'];

/**
 * [OWNER SANDWICH-CLASSIQUE 2026-08-12] « Sandwich Classique » / « Galette Classique » ne portent
 * AUCUN nom produit en cuisine (owner : « il y aura pas de Cayenne, y aura rien, juste la viande
 * dedans »). Jumeau STRICT : KitchenTicketSymbolicFormatter::CODE_SANS_MENTION.
 */
const CODE_SANS_MENTION = ['sandwich classique', 'galette classique'];

function produitCode(produit) {
    const n = normalize(produit).replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim();
    if (!n) return '';

    if (CODE_SANS_MENTION.includes(n)) return '';

    // [GOAL REMARQUES 2026-10-03 · R-070] Une SAUCE VENDUE SEULE (« Sauce Ketchup ») s'écrit EN ENTIER :
    // réduite à son premier mot, chacune des 13 sortait « SAU » — le cuisinier ne savait pas laquelle
    // servir. Seul un nom qui COMMENCE par « sauce ». Jumeau STRICT : KitchenTicketSymbolicFormatter::produitCode().
    if (n.startsWith('sauce ')) return n.toUpperCase();

    // [OWNER 2026-08-10 · « la cuisine se trompe entre CHEESE et CHICKEN »] Familles écrites EN
    // TOUTES LETTRES. Le code court ne vaut que s'il DÉSIGNE : « Cheese Burger » et « Cheddar »
    // rendaient tous deux CHE, « Chicken Burger » rendait CHI — une lettre d'écart, lues à deux
    // mètres en coup de feu. « Menu Enfant Chicken Burger » ne se distinguait d'un poulet seul
    // que par un « ENF » discret, alors que portion et accompagnement diffèrent.
    // Jumeau STRICT : KitchenTicketSymbolicFormatter::CODE_ECRIT_EN_ENTIER.
    if (CODE_ECRIT_EN_ENTIER.some((motif) => n.includes(motif))) {
        return n.toUpperCase();
    }

    const words = n.split(' ').filter(Boolean);
    // Premier mot SIGNIFICATIF : saute prefixes generiques + tailles/volumes (parite PHP).
    const significant = words.filter((w) => !CODE_GENERIC_WORDS.includes(w) && !/^\d+(cl|ml|l|g|kg)?$/.test(w));
    const base = significant[0] || words[0] || n;
    let code = base.slice(0, 3).toUpperCase();
    // [F-KITCHEN-BOL-BASE 2026-07-15 / P1] « Bol Frites »/« Bol Riz » → « BOL » ambigu pour le
    // cuisinier. Mot-base (bol) + 2e mot significatif → « BOL FRI »/« BOL RIZ » (parite PHP stricte).
    if (CODE_BASE_WORDS.includes(base) && significant[1]) {
        code += ' ' + significant[1].slice(0, 3).toUpperCase();
    }
    // [F-01 AUDIT CUISINIER 2026-08-01 · P0] « Chicken Burger » et « Menu Enfant Chicken Burger »
    // réduisaient tous deux à la MÊME ligne : le mot « enfant » était strippé comme générique, donc
    // la portion enfant (plus petite, frites + boisson incluses) devenait invisible sur l'écran ET
    // sur le ticket imprimé → mauvaise préparation garantie quand les deux sont dans la commande.
    // On garde le code distinctif (BUR/NUG, raison d'être du strip) et on REMET le marqueur enfant.
    // Parité stricte avec le PHP KitchenTicketSymbolicFormatter::produitCode().
    if (words.includes('enfant')) {
        code = 'ENF ' + code;
    }
    return code;
}

/** Split "Tacos M" → { produit: "TAC", taille: "M" }. Only M/L/XL trailing tokens. */
function produitAndSize(itemName) {
    const raw = String(itemName || '').trim();
    const m = raw.match(/\s+(XL|L|M)\s*$/i);
    if (m) {
        // [MEGA-BORNE 2026-07-22 owner] Tacos : on retire le token taille du NOM pour le code
        // produit (TAC) mais on NE renvoie PAS la taille (la cuisine l'ignore — jumeau PHP).
        const taille = isTacos(raw) ? '' : m[1].toUpperCase();
        return { produit: produitCode(raw.slice(0, m.index).trim()), taille };
    }
    return { produit: produitCode(raw), taille: '' };
}

function structuredSauceNames(orderItem, destination) {
    const snapshot = orderItem?.composition_snapshot;
    const values = snapshot?.sauce_destinations?.[destination];
    if (!Array.isArray(values)) return [];
    return values.map((value) => String(value || '').trim()).filter(Boolean);
}

export function productSauceNames(orderItem) {
    const structured = structuredSauceNames(orderItem, 'product');
    // [GOAL #4 2026-10-02] `sauce_destinations` est scellé (immuable) et a pu être écrit TRONQUÉ par
    // l'ancien découpage : la relecture de l'instruction l'emporte quand elle est plus complète.
    const reread = extraSauceNames(orderItem?.instruction);
    return structured.length && reread.length <= structured.length ? structured : (reread.length ? reread : structured);
}

export function friesSauceNamesForOrder(orderItem) {
    const structured = structuredSauceNames(orderItem, 'fries');
    return structured.length ? structured : fritesSauceNames(orderItem?.instruction);
}

/**
 * [GOAL REMARQUES 2026-10-03 · R-069] Lignes « sauce en plus » d'une vue qui n'a PAS de ligne produit
 * symbolique (tiroir Historique) : chaque sauce payée nommée À SA DESTINATION — produit (« Sauce
 * supplémentaire : Samouraï ») ou frites (« Sauce frites en plus : Ketchup », la 1ʳᵉ sauce frites étant
 * offerte). Ce que l'instruction n'explique pas garde le libellé générique : une sauce facturée ne
 * disparaît jamais. Même budget que buildSymbolic() (plateau) et que le ticket.
 *
 * @param {object} orderItem
 * @param {number} quantite  unités « Sauce supplémentaire » facturées sur la ligne
 * @returns {string[]} libellés sans « + »
 */
export function saucesEnPlusParDestination(orderItem, quantite) {
    const produit = productSauceNames(orderItem);
    const frites = friesSauceNamesForOrder(orderItem).slice(1);
    const out = [];
    if (produit.length) out.push(`Sauce supplémentaire : ${produit.join(', ')}`);
    if (frites.length) out.push(`Sauce frites en plus : ${frites.join(', ')}`);
    const reste = Math.max(0, (Number(quantite) || 1) - produit.length - frites.length);
    if (reste > 0) out.push(`Sauce supplémentaire${reste > 1 ? ` ×${reste}` : ''}`);
    return out;
}

/**
 * Decompose an order item into the symbolic slots.
 * @returns {{category, support, produit, taille, viandes:string[], crudites:string, sauces:string[], supplements:string[], menu:string}}
 */
export function buildSymbolic(orderItem) {
    const category = categorize(orderItem);
    let { produit, taille: nameSize } = produitAndSize(orderItem?.item_name);
    // [GOAL REMARQUES 2026-10-03 · R-075] Ligne Uber non reconnue : son TITRE en entier au lieu du code
    // « ART » de l'article technique. Jumeau STRICT : KitchenTicketSymbolicFormatter::mainLine().
    const titreUber = titreUberNonMappe(orderItem?.instruction);
    if (titreUber) {
        // [revue F4] Titre sans lettre latine (arabe, emoji) : la normalisation ASCII le viderait — on
        // garde alors le titre brut plutôt qu'une ligne sans produit.
        produit = normalize(titreUber).replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim().toUpperCase()
            || titreUber.trim();
        nameSize = '';
    }
    // [MEGA-BORNE 2026-07-22 owner] Tacos : aucune taille (produitAndSize l'a déjà retirée du
    // NOM) — on neutralise aussi une éventuelle taille portée par une VARIATION (garde plus bas).
    const isTacosItem = isTacos(orderItem?.item_name);

    let support = '';
    let taille = nameSize;
    const viandes = [];
    const sauces = [];
    const crud = new Set();
    const supplements = [];

    for (const v of readVariations(orderItem)) {
        const gv = kdsVariationGroupValue(v);
        let value = gv.value;
        // Defensive: a snapshot line with attribute_name=null falls into the legacy
        // branch (value=name=undefined). Recover the value from variation_name so a
        // meat/sauce never silently vanishes from the kitchen line (food safety).
        if (!value && (v?.name === undefined || v?.name === null || v?.name === '') && v?.variation_name) {
            value = String(v.variation_name);
        }
        if (!value) continue;
        switch (classifyVariation(gv.group, value)) {
            case 'meat':
                viandes.push(meatSymbol(value) || normalize(value).slice(0, 3).toUpperCase());
                break;
            case 'sauce':
                sauces.push(sauceSymbol(value));
                break;
            case 'support':
                support = supportSymbol(value) || support;
                break;
            case 'size':
                // Tacos : taille ignorée en cuisine (le nombre de viandes porte l'info).
                if (!isTacosItem) taille = taille || String(value).toUpperCase();
                break;
            default:
                break;
        }
    }

    // [MEGA-BORNE 2026-07-22 owner] La/les sauce(s) EN PLUS du produit (extras génériques dont le
    // nom ne survit que dans l'instruction) remontent dans le slot Sauce(s) de la ligne 1, À CÔTÉ
    // de la 1ère incluse (« FRO MAY »). La sauce FRITES du menu reste en ligne 2. Jumeau PHP mainLine.
    for (const extraSauce of productSauceNames(orderItem)) {
        const sym = sauceSymbol(extraSauce);
        if (sym) sauces.push(sym);
    }

    // [MEGA-BORNE 2026-07-22 owner] La sauce EN PLUS remonte en ligne 1 (slot Sauce) DÈS QUE son nom
    // est récupérable (extraSauceNames non vide) → plus de ligne « + Sauce supplémentaire ». Sinon
    // (legacy non parsable) on GARDE le libellé générique (ne pas perdre une sauce payée). Jumeau PHP.
    // [OWNER 2026-08-10 · « les sauces au bon endroit, frites ou sandwich »] Une sauce payée
    // apparaît UNE FOIS, à sa place. Les wizards frozen facturent un extra GÉNÉRIQUE et sans nom ;
    // l'identité vit dans le texte libre, sur DEUX canaux : « Sauces en plus : … » (produit →
    // repliées en ligne 1) et « Sauce frites : A, B » (frites → la 1ʳᵉ offerte, les suivantes
    // payantes, déjà affichées sur le badge). Seul le premier était compté : sur une commande
    // réelle (#5835), une 4ᵉ sauce FANTÔME et anonyme s'ajoutait aux trois vraies.
    // On masque autant d'unités que les deux canaux en expliquent, et on garde le reste VISIBLE :
    // une sauce facturée que rien n'explique ne doit jamais disparaître en silence.
    // Jumeau STRICT : KitchenTicketSymbolicFormatter::supplementLines().
    let budgetSaucesExpliquees = productSauceNames(orderItem).length
        + Math.max(0, friesSauceNamesForOrder(orderItem).length - 1);

    for (const e of readExtras(orderItem)) {
        // [FIX-1 2026-08-25 · P0 cuisine] Un extra SANS AUCUN champ de nom ne disparaît PLUS.
        // Le code lisait `extraName(e)` puis `if (!name) continue;` : l'entrée était sautée —
        // aucune ligne, aucun marqueur, du blanc à sa place. Le gabarit hérité, lui, rendait
        // « Supplément » (corrigé le 2026-08-24) : l'écran de PRODUCTION affichait donc STRICTEMENT
        // MOINS que l'ancien. Un cuisinier qui ne voit pas un supplément sert un produit faux ;
        // annoncer un supplément sans savoir le nommer reste infiniment moins grave que de
        // l'escamoter. La forme brute existe en base (`item_extras` = [{"id":269,"quantity":1}]) et
        // elle est servie dès que l'instantané NF525 ne porte pas d'extras.
        // Jumeau STRICT : KitchenTicketSymbolicFormatter::supplementLines().
        const name = extraName(e) || EXTRA_SANS_NOM;
        const cs = cruditeSymbol(name);
        const price = Number(e?.unit_price ?? e?.line_total ?? 0) || 0;
        // Only FREE garnitures (price 0) fold into the crudités slot; a paid extra
        // that happens to match (e.g. "Oignons frits" 0,90) is a supplement.
        // [GOAL REMARQUES 2026-10-03 · R-072] Un extra OFFERT est scellé à 0 € mais reste un supplément
        // À PRÉPARER : jamais replié parmi les crudités gratuites. Le jumeau PHP le faisait depuis le
        // 02/10 (`empty($e['offered'])`), l'écran non : le ticket et l'écran se contredisaient.
        if (cs && price <= 0 && !e?.offered) {
            crud.add(cs);
        } else if (/sauce\s*suppl/i.test(name)) {
            const q = Math.max(1, parseInt(e?.quantity, 10) || 1);
            const restant = Math.max(0, q - budgetSaucesExpliquees);
            budgetSaucesExpliquees = Math.max(0, budgetSaucesExpliquees - q);
            if (restant > 0) supplements.push(`+ ${name}${restant > 1 ? ` ×${restant}` : ''}`);
        } else {
            const q = parseInt(e?.quantity, 10);
            // [MULTIVIANDE 2026-07-24] Name the generic "Viande supplémentaire" with the
            // recovered meat name(s) so the KDS supplement line tells the cook WHICH meat
            // (mirror of the client ticket + the PHP supplementLines). Others unchanged.
            // [OWNER 2026-08-03 « puis ×2 »] Noms résolus = unités déjà énumérées → ×N
            // redondant, gardé SEULEMENT sur le générique non résolu (parité PHP :272).
            const display = extraDisplayName(name, orderItem?.instruction);
            const suffix = (Number.isFinite(q) && q > 1 && display === name) ? ` ×${q}` : '';
            // [GOAL REMARQUES 2026-10-03 · revue F2] Option héritée d'une formule repliée : elle va sur
            // les FRITES (« Frites : Cheddar Fondu »), jamais confondue avec un extra du sandwich.
            // Jumeau STRICT : KitchenTicketSymbolicFormatter::supplementLines().
            supplements.push(`+ ${e?.from_formule ? 'Frites : ' : ''}${display}${suffix}`);
        }
    }

    // A taco is named directly. "G"/galette is redundant and causes service errors.
    if (category === 'taco') {
        support = '';
    } else if (!support && /galette/.test(normalize(orderItem?.item_name))) {
        support = 'G';
    }
    // [OWNER SANDWICH-CLASSIQUE 2026-08-12] « Sandwich Classique » : pas de step pain actif (comme
    // le Cayenne) → aucune ligne snapshot ne porte le support, et le nom ne s'affiche pas
    // (CODE_SANS_MENTION) : le S vient donc du nom, comme le G ci-dessus pour la galette. Jumeau
    // STRICT : KitchenTicketSymbolicFormatter::mainLine().
    if (!support && normalize(orderItem?.item_name) === 'sandwich classique') {
        support = 'S';
    }

    // Line 3: a full formule → "MENU"; a PARTIAL formule → "FRITES"/"BOISSON" (a lone
    // frites-only or boisson-only is NOT a full menu — the kitchen must not serve the
    // whole formule = revenue leak); frites+boisson together = the full menu = "MENU";
    // a lone frites add-on → "F"; else nothing.
    const addons = readAddons(orderItem);
    let menu = '';
    let hasFull = false, hasFrites = false, hasBoisson = false;
    for (const a of addons) {
        const role = String(a?.role || '').toLowerCase();
        if (!role.startsWith('menu_')) continue;
        if (role === 'menu_frites') hasFrites = true;
        else if (role === 'menu_boisson') hasBoisson = true;
        else hasFull = true; // menu_full / menu_formule / future menu_*
    }
    if (hasFull || (hasFrites && hasBoisson)) {
        menu = 'MENU';
    } else if (hasFrites) {
        menu = 'FRITES';
    } else if (hasBoisson) {
        menu = 'BOISSON';
    } else if (addons.some((a) => /frite/.test(normalize(addonName(a))))) {
        menu = 'F';
    } else {
        // Aucun addon scellé : la formule est revendiquée par l'instruction du parent
        // (seul lien parent→formule qui existe côté caisse). Voir claimedFormuleBadge().
        menu = claimedFormuleBadge(orderItem?.instruction);
    }

    const crudites = CRUDITE_ORDER.filter((c) => crud.has(c)).join('');

    return {
        category,
        support,
        produit: category === 'taco' ? 'Tacos' : produit,
        taille,
        viandes,
        crudites,
        sauces,
        supplements,
        menu,
    };
}

/** Build the single Line-1 string ("G | SANDWICH | P | STO | SAM"). */
export function symbolicMainLine(orderItem) {
    const s = buildSymbolic(orderItem);
    return [
        s.support,
        s.produit,
        s.taille,
        s.viandes.join(' '),
        s.crudites,
        s.sauces.join(' '),
    ]
        .filter((x) => x && x.length > 0)
        .join(' | ');
}

/**
 * [W3-FIX-C 2026-07-06] Addon boisson (role 'drink' / 'menu_boisson' / *boisson*) —
 * le cuisinier PRÉPARE les boissons : elles doivent être visibles écran + ticket.
 * Jumeau STRICT du PHP KitchenTicketSymbolicFormatter::drinkLines().
 */
function isDrinkAddonRole(role) {
    const r = String(role || '').toLowerCase();
    return r === 'drink' || r === 'menu_boisson' || r.includes('boisson');
}

/** [SAUCES FRITES UBER 2026-11-20] Dessert d'une commande Uber PHOTOGRAPHIÉE (jumeau PHP drinkLines). */
export function isUberPhotoDessertAddon(orderItem, a) {
    return String(a?.role || '').toLowerCase() === 'dessert'
        && orderItem?.composition_snapshot?.source === 'uber_eats_photo';
}

/** Lignes boisson d'un item ("1× Coca-Cola 33cl") depuis ses addons. */
export function drinkAddonLabels(orderItem) {
    const out = [];
    for (const a of readAddons(orderItem)) {
        const dessertUber = isUberPhotoDessertAddon(orderItem, a);
        if (!dessertUber && !isDrinkAddonRole(a?.role)) continue;
        const name = addonName(a);
        if (!name) continue;
        // [SAUCES FRITES UBER 2026-11-20] Un DESSERT pris avec le produit (ticket Uber photographié,
        // role 'dessert') se voit à l'écran comme une boisson : il ne passe pas la garde des noms
        // de boisson (« Tiramisu » n'en est pas une), mais il ne doit jamais disparaître de l'écran.
        if (dessertUber) {
            const qd = parseInt(a?.quantity, 10);
            out.push(`${Number.isFinite(qd) && qd > 0 ? qd : 1}× ${name}`);
            continue;
        }
        // [CLUSTER-6 2026-07-11] Ne PAS émettre le conteneur de formule : role
        // 'menu_boisson' porte parfois le nom du conteneur (« Menu (Frites + Boisson) »),
        // qui n'est PAS une boisson. La garde isDrinkName rejette « menu/formule », la
        // vraie boisson (« Coca 33cl ») passe. Jumeau PHP drinkLines (isDrinkItem).
        if (!isDrinkName(name)) continue;
        const q = parseInt(a?.quantity, 10);
        const qty = Number.isFinite(q) && q > 0 ? q : 1;
        out.push(`${qty}× ${name}`);
    }
    return out;
}

/**
 * [W3-FIX-A 2026-07-06] Note client sanitisée → ligne type:'instruction' (rendue par
 * KdsOrderLine.vue). sanitizeKdsInstruction garde les notes libres (« oignons cuits »,
 * « BOISSON: Coca-Cola 33cl » du wizard caisse) et strip l'écho compo du wizard.
 */
/**
 * [GOAL REMARQUES 2026-10-03 · R-075] Titre d'une ligne Uber NON RECONNUE (`[UBER NON MAPPÉ: <titre>]`,
 * écrit par les mappers Uber). Vide sinon. Jumeau STRICT : KitchenTicketSymbolicFormatter::titreUberNonMappe().
 */
export function titreUberNonMappe(instruction) {
    const m = String(instruction || '').match(/\[UBER NON MAPP[ÉE]\s*:\s*([^\]]+)\]/u);
    return m ? m[1].trim() : '';
}

/** [R-075] Retire le marqueur technique d'une note (le titre est déjà la ligne produit). */
function sansMarqueurUber(note) {
    return String(note || '').replace(/\[UBER NON MAPP[ÉE]\s*:[^\]]*\]\s*/gu, '').trim();
}

function instructionLine(orderItem, supplements = []) {
    // [D-1 GOAL-8AXES 2026-08-05] Les boissons du canal ADDON (menu_child) sont
    // transmises au sanitiseur pour qu'il ne ré-émette pas la même boisson via
    // la ligne « Formule : … (X) » de l'instruction. Jumeau PHP : Renderer:336.
    const note = sansMarqueurUber(sansOptionsDejaAffichees(sanitizeKdsInstruction(
        orderItem?.instruction,
        orderItem?.item_name,
        drinkAddonLabels(orderItem),
    ), supplements));
    if (note.length === 0) return null;
    return { type: 'instruction', label: note, visualClass: kdsInstructionVisualClass(note) };
}

const cleOption = (value) => String(value || '')
    .replace(/^[+↳⭐\s]+/u, '')
    .replace(/^frites\s*:\s*/iu, '')
    .replace(/\s*×\d+\s*$/u, '')
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .trim();

/**
 * [GOAL REMARQUES 2026-10-03 · R-049/R-072] Une option de formule écrite par la caisse en note
 * (« ↳ Grande Portion (+1.00€) ») est AUSSI un extra facturé depuis le 02/10 : elle s'affichait deux
 * fois — cadre noir « Grande Portion » puis note « ↳ Grande Portion ». La note « ↳ X » est retirée
 * quand X est déjà affiché en supplément ; toute autre ligne reste.
 * Jumeau STRICT : KitchenTicketSymbolicFormatter::sansOptionsDejaAffichees().
 */
export function sansOptionsDejaAffichees(note, supplements) {
    const deja = new Set((Array.isArray(supplements) ? supplements : []).map(cleOption).filter(Boolean));
    if (deja.size === 0 || !note) return note;
    return String(note)
        .split('\n')
        .filter((ligne) => !(/^\s*↳/u.test(ligne) && deja.has(cleOption(ligne))))
        .join('\n')
        .trim();
}

/**
 * Render an order item into the typed line list consumed by <KdsOrderLine>.
 * Mirrors the shape of kdsCustomization.renderItem() but uses the symbolic format.
 */
export function renderItemSymbolic(orderItem) {
    const s = buildSymbolic(orderItem);
    const lines = [];

    const allergenCodes = Array.isArray(orderItem?.allergens_snapshot)
        ? orderItem.allergens_snapshot
            .map((c) => (c === null || c === undefined ? '' : String(c)))
            .filter((c) => c.length > 0)
        : [];
    const hasAllergen = allergenCodes.length > 0;
    const fritesSym = friesSauceNamesForOrder(orderItem).map((name) => sauceSymbol(name)).filter(Boolean).join(' ');

    // [AUDIT AVAL 2026-09-29 · P0] SUPPLÉMENT LIBRE : libellé COMPLET, jamais le moteur
    // symbolique. `produitCode()` réduit un nom à ses 3 premières lettres significatives ;
    // or tout supplément libre commence par « Supplément — … » (PricingService) → la carte
    // affichait « SUP » pour « Supplément — Sauce blanche maison » comme pour
    // « Supplément — Viande hachée en plus » (deux lignes indiscernables), et « Supplément
    // — Tacos en plus » devenait « Tacos » (branche isTacos) : le cuisinier préparait un
    // taco entier. Jumeau STRICT : OrderReceiptEscPosRenderer::renderKitchenTicket.
    if (orderItem?.line_type === 'manual_supplement') {
        lines.push({
            type: 'symbolic-main',
            qty: orderItem?.quantity ?? 1,
            label: String(orderItem?.manual_label || orderItem?.item_name || 'Supplément'),
            category: s.category,
            hasAllergen,
        });
        const suppNote = instructionLine(orderItem);
        if (suppNote) lines.push(suppNote);
        if (hasAllergen) lines.push({ type: 'allergen', codes: allergenCodes });
        return { category: s.category, hasAllergen, lines };
    }

    // [KITCHEN-MENU 2026-06-30] Un item Menu/Formule → juste « MENU » (+ sauce frites
    // en symbole), AUCUN prix ni « Frites + Boisson » : c'est frites + boisson, rien à
    // préparer de plus côté cuisine.
    if (isMenuItem(orderItem?.item_name)) {
        lines.push({
            type: 'symbolic-main',
            qty: orderItem?.quantity ?? 1,
            label: fritesSym ? `MENU : ${fritesSym}` : 'MENU',
            category: s.category,
            hasAllergen,
        });
        // [FIX-1 2026-08-25 · P0 cuisine, constat E-002] Les SUPPLÉMENTS d'une ligne « conteneur
        // de menu » atteignent enfin la cuisine. Cette branche retournait tôt avec la boisson et
        // la note mais SANS aucun supplément : un cheddar facturé sur une ligne « Menu (Frites +
        // Boisson) » n'était affiché nulle part. La règle owner [KITCHEN-MENU 2026-06-30] visait
        // le DÉTAIL de la formule (« Frites + Boisson ») et le prix — jamais un extra payé, qui
        // est du travail à faire en plus. Le badge MENU reste inchangé.
        for (const sup of s.supplements) {
            lines.push({ type: 'supplement', label: String(sup).replace(/^\+\s*/, '⭐ ') });
        }
        // [W3-FIX-C] Boisson de la formule visible sous le badge MENU.
        for (const d of drinkAddonLabels(orderItem)) {
            lines.push({ type: 'menu_child', label: d });
        }
        // [W3-FIX-A] Note client visible aussi sur un item Menu/Formule.
        const menuNote = instructionLine(orderItem, s.supplements);
        if (menuNote) {
            lines.push(menuNote);
        }
        if (hasAllergen) {
            lines.push({ type: 'allergen', codes: allergenCodes });
        }
        flagSupplementOnMain(lines, s.supplements, orderItem);
        return { category: s.category, hasAllergen, lines };
    }

    lines.push({
        type: 'symbolic-main',
        qty: orderItem?.quantity ?? 1,
        // [W3-FIX-C 2026-07-06] Item BOISSON (Coca standalone #5456) → nom COMPLET :
        // « COC » cryptique ne dit pas au cuisinier QUELLE boisson préparer.
        // Jumeau PHP : OrderReceiptEscPosRenderer::renderKitchenTicket (isDrinkItem).
        label: s.category === 'drink'
            ? String(orderItem?.item_name || '').trim()
            : symbolicMainLine(orderItem),
        category: s.category,
        hasAllergen,
    });

    // [KITCHEN-MENU 2026-06-30] Ordre owner (identique au ticket imprimé) :
    // ligne 2 = MENU (: sauce frites symbole) PUIS les suppléments.
    if (s.menu) {
        // [CLUSTER-2 2026-07-11] MENU et FRITES portent une sauce frites → l'annoter en
        // symbole (« MENU : ALG », « FRITES : ALG »). BOISSON n'a pas de sauce frites.
        const menuLabel = (s.menu === 'MENU' || s.menu === 'FRITES') && fritesSym
            ? `${s.menu} : ${fritesSym}`
            : s.menu;
        lines.push({ type: 'symbolic-menu', label: menuLabel });
    } else if (fritesSym) {
        // [FRITES-SAUCE 2026-08-10 · 2ᵉ passe owner] Aucun badge, mais une sauce a bien été
        // CHOISIE pour des frites → on l'affiche quand même. Règle volontairement large — « une
        // sauce choisie ne disparaît jamais » — car les frites arrivent par des chemins que le
        // badge ne couvre pas tous : frites vendues comme PRODUIT (aucun menu), et MENU ENFANT
        // dont les frites viennent de la RECETTE (le bandeau de cuisson les compte, mais rien
        // n'affichait leur sauce). Le nettoyeur d'instruction retire la ligne « Sauce frites : … »
        // puisqu'elle est censée être rendue ICI. Jumeau PHP : menuBadge().
        lines.push({ type: 'symbolic-menu', label: `FRITES : ${fritesSym}` });
    }

    for (const sup of s.supplements) {
        // [K2-KDS 2026-07-05] Supplément payant signalé par une ÉTOILE ⭐ (écran → emoji OK)
        // + affiché en gras jaune (CSS) → repérage immédiat par le cuisinier.
        lines.push({ type: 'supplement', label: String(sup).replace(/^\+\s*/, '⭐ ') });
    }

    // [W3-FIX-C 2026-07-06] Addons boisson (role drink / menu_boisson) → lignes visibles
    // « 1× Boisson Seule » (type menu_child, déjà rendu par KdsOrderLine.vue).
    for (const d of drinkAddonLabels(orderItem)) {
        lines.push({ type: 'menu_child', label: d });
    }

    // [W3-FIX-A 2026-07-06] Note client (« oignons cuits », « BOISSON: X » du POS) après
    // les suppléments — le ticket imprimé l'avait (** note), l'écran V2 la perdait.
    const note = instructionLine(orderItem, s.supplements);
    if (note) {
        lines.push(note);
    }

    if (hasAllergen) {
        lines.push({ type: 'allergen', codes: allergenCodes });
    }

    flagSupplementOnMain(lines, s.supplements, orderItem);
    return { category: s.category, hasAllergen, lines };
}

/**
 * [GOAL CAISSE/CUISINE #7 2026-10-02] La ligne produit qui porte au moins un supplément est
 * marquée : l'écran la fait commencer par un « # » gras (jumeau du ticket imprimé, où la ligne
 * produit commence par « # »). Pur affichage — aucune donnée de commande n'est modifiée.
 */
function flagSupplementOnMain(lines, supplements, orderItem) {
    const parLigne = Array.isArray(supplements) && supplements.length > 0;
    if (!parLigne && !porteUnSupplement(orderItem)) return;
    const main = lines.find((l) => l.type === 'symbolic-main');
    if (main) main.hasSupplement = true;
}

/**
 * [GOAL REMARQUES 2026-10-03 · R-072] Le produit porte-t-il un supplément ? Oui dès qu'un extra est
 * PAYANT ou OFFERT — même quand son nom est déjà replié ailleurs : la sauce en plus dans la ligne
 * produit (« … | ALG SAM »), la 2ᵉ sauce frites sur le badge (« MENU : MAY KTP »). Sans cela, ces
 * produits n'avaient aucune ligne supplément, donc aucun « # », alors que le client a payé un
 * supplément. Seules les garnitures gratuites n'en sont pas.
 * Jumeau STRICT : KitchenTicketSymbolicFormatter::porteUnSupplement().
 */
export function porteUnSupplement(orderItem) {
    return readExtras(orderItem).some((e) => {
        if (e?.offered) return true;
        return (Number(e?.unit_price ?? e?.line_total ?? 0) || 0) > 0;
    });
}

/* ────────────────────────────────────────────────────────────────────────────
 * [CUISSON 2026-08-06 owner] BANDEAU DE CUISSON — agrégation des viandes d'une commande.
 *
 * JUMEAU STRICT de app/Services/Kitchen/MeatPortionCalculator.php. Toute évolution d'un côté
 * DOIT être répercutée de l'autre : l'écran cuisine et le ticket imprimé doivent annoncer la
 * même chose au même cuisinier, et les mêmes portions alimentent la consommation de stock.
 *
 * Règle owner — « portion complète » = 2 pièces :
 *   · 1 emplacement « Viande N »  → 2 pièces         (Cayenne hachée = 2K)
 *   · N emplacements              → 1 pièce chacun   (Méga hachée+poulet = 1K 1P)
 *   · supplément viande           → portion complète, nommée depuis l'instruction
 * ──────────────────────────────────────────────────────────────────────────── */

/**
 * Valeur d'une PORTION COMPLÈTE, par viande — miroir de MeatPortionCalculator.
 * L'unité diffère selon la viande :
 *   · VIANDE HACHÉE (K) : la portion se compte en STEAKS et vaut 2 steaks (2 × 75 g) ;
 *   · POULET (P)        : la portion se compte en PIÈCES et vaut 2 pièces (2 × 100 g).
 * Les autres viandes restent en pièces (2 par portion) jusqu'à instruction owner.
 *
 * [OWNER 2026-08-19] Le poulet valait 1 (une portion de 200 g) : c'était la seule viande de la
 * table à valoir 1 quand toutes les autres valent 2, si bien qu'un emplacement partagé lui
 * donnait « 0,5P » là où la hachée affichait « 1K ». Le propriétaire a demandé de le doubler ;
 * compté en demi-portions il se lit comme les autres et le bandeau n'a plus de virgule. La
 * quantité SERVIE ne bouge pas : le poids d'une unité comptée suit (200 g -> 100 g, cf.
 * MeatMaterialResolver::MATIERES_A_CREER) et la consommation de stock reste identique.
 */
export const PORTION_COMPLETE = 2;

// K = 2 steaks · P = 2 pièces de 100 g · Nug = 4 nuggets · Tender = 3 tenders ·
// les autres (cordon, mexicanos, fricadelle) = 2 pièces.
const PORTION_PAR_VIANDE = { K: 2, P: 2, Nug: 4, Tender: 3 };

/**
 * Seul le poulet, vendu au poids, accepte une demi-portion à la virgule. Les autres viandes
 * sont des pièces entières : « 1,5Tender » enverrait le cuisinier couper un tender en deux.
 * Depuis le doublage, une décimale ne peut plus naître que d'un emplacement DÉJÀ partagé sur
 * un BOL — l'arrondir ferait disparaître de la viande du stock en silence.
 */
const VIANDES_FRACTIONNABLES = ['P'];

/**
 * BOLS — [OWNER 2026-08-19] « les portions de poulet et les cordons bleus SUR LES BOLS, on
 * mettra qu'une seule ». Un bol est un fond (frites ou riz) surmonté d'une viande : il en
 * reçoit une DEMI-portion, là où un sandwich en reçoit une entière (bol cordon = 1Cordon,
 * bol poulet = 1P). Ce n'est pas une contradiction avec « un Tacos L 2 viandes au cordon bleu
 * affiche 2Cordon » (owner 2026-08-06) : « sur les bols » en est un qualificatif de lieu.
 * Cherché en TOKEN, jamais en sous-chaîne, pour ne pas attraper un jour « Bolognaise ».
 * Jumeau STRICT : MeatPortionCalculator::MOTIF_BOL / estBol().
 */
const EST_BOL = /\b(bols?|bowls?)\b/i;

/** Valeur d'une portion complète pour cette viande. */
function portion(symbole) {
    return PORTION_PAR_VIANDE[symbole] ?? PORTION_COMPLETE;
}

/**
 * RECETTES FIXES — miroir de MeatPortionCalculator::RECETTES_FIXES.
 * Données owner 2026-08-06, confirmées contre la description produit en base.
 * ⚠️ L'ORDRE COMPTE : « Menu Enfant Chicken Burger » avant « Chicken Burger », « Double
 * Cheese » avant « Cheese Burger ». Jambon et cheddar absents : ils ne passent pas à la plancha.
 */
const RECETTES_FIXES = [
    [/menu\s*enfant.*nugget|nugget.*menu\s*enfant/i, { Nug: 6, F: 1 }],
    [/menu\s*enfant/i, { Chick: 1, F: 1 }],
    [/double\s*cheese/i, { K: 2 }],
    [/big\s*burger/i, { K: 3 }],
    [/grill\s*burger/i, { K: 2 }],
    [/fish\s*burger|burger.*poisson/i, { Poi: 1 }],
    [/chicken\s*burger/i, { Chick: 1 }],
    [/cheese\s*burger/i, { K: 1 }],
    [/supr[êe]me/i, { K: 1, Cordon: 1 }],
];

/** Recette fixe encore non documentée : signalée « ? », jamais devinée. */
const RECETTE_INCONNUE = [/burger/i, /supr[êe]me/i, /menu\s*enfant/i];

/** Une GRANDE frite compte double (owner). */
const EST_GRANDE = /\bgrande?\b|\bgrosse\b|\bxl\b|\blarge\b|\bmax[ii]?\b/i;

/**
 * L'article vendu EST-IL le conteneur d'un menu qui comprend des frites ?
 * Même grammaire de conteneur que isMenuItem() (« Menu ( … ) » / « Formule … ») pour qu'un vrai
 * produit nommé « Menu Enfant Nuggets » ne soit jamais confondu avec lui ; on exige EN PLUS que
 * le nom nomme les frites (« Boisson Seule » est aussi une part de menu et ne se plonge pas).
 * Jumeau STRICT : MeatPortionCalculator::estConteneurMenuAvecFrites().
 */
const EST_CONTENEUR_MENU = (itemName) =>
    /\bmenu\s*\(|\bformule\b/i.test(itemName) && /\bfrites?\b/i.test(itemName);

/**
 * Formule déclarée dans le TEXTE LIBRE (« Formule : Avec frites »), dernier canal — celui des
 * profils composés qui n'écrivent ni addon ni ligne dédiée. On lit le SEGMENT de la formule et
 * lui seul : « Sauce frites : … » suit très souvent et ne prouve aucune frite.
 * Jumeau STRICT : MeatPortionCalculator::portionsFritesDepuisInstruction().
 */
function portionsFritesDepuisInstruction(instruction) {
    const txt = String(instruction || '');
    if (!txt.trim()) return 0;
    const m = txt.match(/\bformules?\s*:\s*([^\n.|]+)/i);
    if (!m) return 0;
    const segment = m[1];
    if (!/\bfrites?\b/i.test(segment)) return 0;
    return EST_GRANDE.test(segment) ? 2 : 1;
}

/**
 * Portions de frites d'UN exemplaire (owner : « le nombre de menu tu mets 5F ; une grande
 * frite c'est automatiquement 2F »). Les menus ENFANTS sont exclus : leur frite est déjà
 * dans RECETTES_FIXES, la compter deux fois enverrait le cuisinier au bain pour rien.
 *
 * [OWNER 2026-08-10] Le menu n'arrive pas par le même canal selon la surface : ADDON à la borne,
 * LIGNE DE COMMANDE DÉDIÉE à la caisse (« Menu (Frites + Boisson) »), TEXTE LIBRE sur les profils
 * composés. Seul le premier était lu → un menu pris à la caisse ne montrait AUCUNE frite au
 * bandeau de cuisson. L'ordre (A)…(D) rend le double comptage impossible — voir le jumeau PHP
 * MeatPortionCalculator::portionsFrites() pour la démonstration canal par canal.
 */
function portionsFrites(itemName, snap, instruction, addons) {
    if (/menu\s*enfant/i.test(itemName)) return 0;

    // (A) L'article EST le conteneur de menu (caisse) — testé AVANT (B), dont la garde
    //     anti-menu l'écartait justement.
    if (EST_CONTENEUR_MENU(itemName)) return EST_GRANDE.test(itemName) ? 2 : 1;

    // (B) Frite vendue seule.
    if (/\bfrites?\b/i.test(itemName) && !/\bmenu\b|\bformule\b/i.test(itemName)) {
        const tailles = (snap?.lines || snap?.variations || [])
            .map((l) => String(l?.variation_name || l?.name || l?.value || '')).join(' ');
        // [OWNER 2026-11-22] Un BOL de frites consomme DEUX portions, comme une grande — jumeau PHP.
        return (EST_BOL.test(itemName) || EST_GRANDE.test(`${itemName} ${tailles}`)) ? 2 : 1;
    }

    // (C) Canal ADDON (borne, web). La liste est celle que readAddons() a déjà résolue : le
    //     tableau de bord « articles » du KDS (KDSOrderItemsResource) n'expose PAS le
    //     composition_snapshot mais bien `item_addons` — lire `snap.addons` seul y rendait
    //     TOUJOURS zéro frite.
    let portions = 0;
    for (const a of (Array.isArray(addons) && addons.length ? addons : (snap?.addons || []))) {
        const role = String(a?.role || '').toLowerCase();
        if (role !== 'menu_frites' && role !== 'menu_full' && role !== 'menu_formule') continue;
        const nom = String(a?.addon_name || a?.name || '');
        portions += (EST_GRANDE.test(nom) ? 2 : 1) * Math.max(1, Number(a?.quantity) || 1);
    }

    // (D) Repli texte libre — uniquement si aucun addon n'a porté la formule.
    if (portions === 0) portions = portionsFritesDepuisInstruction(instruction);

    return portions;
}

/** Un nom de viande → { symbole: part de l'emplacement }. « Mixte » partage son emplacement. */
function meatShares(name) {
    const rendu = String(meatSymbol(name) || '').trim();
    if (!rendu) {
        const court = normalize(name).replace(/[^a-z]/g, '').slice(0, 3);
        return { [court ? court.charAt(0).toUpperCase() + court.slice(1) : '?']: 1 };
    }
    const syms = rendu.split(/\s+/);
    const part = 1 / Math.max(1, syms.length);
    const out = {};
    for (const s of syms) out[s] = (out[s] || 0) + part;
    return out;
}

/**
 * Accumule en conservant les DEMI-portions : arrondir à l'entier ferait disparaître le « 0,5P »
 * d'un sandwich mixte, et trois mixtes ne vaudraient plus 1,5 portion mais 3.
 */
function addPiece(acc, sym, n) {
    const total = (acc[sym] || 0) + n;
    acc[sym] = VIANDES_FRACTIONNABLES.includes(sym) ? Math.round(total * 100) / 100 : Math.round(total);
}

/** « 2 » et non « 2,0 » ; « 2,5 » à la française (locale FR, ADR-007). */
function formatNombre(n) {
    return String(Math.round(n * 100) / 100).replace('.', ',');
}

/**
 * Pièces de viande à cuire pour UN article.
 * @returns {{pieces: Object<string, number>, inconnu: boolean}}
 */
export function meatPortionsForItem(orderItem) {
    const qty = Math.max(1, Number(orderItem?.quantity) || 1);
    const instruction = orderItem?.instruction || '';
    const pieces = {};
    // Lu AVANT la boucle des viandes : la règle des bols en dépend. Jumeau PHP : forLine()
    // reçoit déjà $itemName en premier paramètre.
    const nomItem = String(orderItem?.item_name || orderItem?.name || '');

    const viandes = [];
    for (const v of readVariations(orderItem)) {
        const groupe = String(v?.attribute_name || v?.group || '');
        if (!/viande/i.test(groupe)) continue;
        const nom = String(v?.variation_name || v?.name || v?.value || '').trim();
        if (nom) viandes.push(nom);
    }

    if (viandes.length) {
        // 1 emplacement → portion COMPLÈTE ; N emplacements → une DEMI-portion chacun.
        // La valeur d'une portion dépend ensuite de la viande (2 steaks / 2 pièces de poulet).
        // [OWNER 2026-08-19] Un BOL reçoit une demi-portion (cf. EST_BOL). La réduction porte
        // sur la PART D'EMPLACEMENT, pas sur le total : elle se compose donc d'elle-même avec
        // un bol à deux viandes, si l'owner en crée un un jour.
        let partEmplacement = viandes.length === 1 ? 1 : 0.5;
        if (EST_BOL.test(nomItem)) partEmplacement *= 0.5;
        for (const nom of viandes) {
            const shares = meatShares(nom);
            for (const sym of Object.keys(shares)) addPiece(pieces, sym, portion(sym) * partEmplacement * shares[sym] * qty);
        }
    }

    // Supplément viande : portion complète. Les wizards sont frozen et facturent un extra
    // générique et sans nom — l'identité ne survit que dans l'instruction.
    const noms = extraViandeNames(instruction);
    let iSupp = 0;
    for (const e of readExtras(orderItem)) {
        if (!/viande\s*(?:suppl|en\s+plus)/i.test(extraName(e))) continue;
        const n = Math.max(1, Number(e?.quantity) || 1);
        for (let k = 0; k < n; k++) {
            let nom = noms[iSupp];
            iSupp++;
            if (!nom) {
                // Jamais escamoté : le cuisinier doit voir qu'il y a une viande de plus à cuire,
                // même quand le ticket ne dit pas laquelle.
                addPiece(pieces, '?', PORTION_COMPLETE * qty);
                continue;
            }
            let mult = 1;
            const m = String(nom).trim().match(/^(\d+)\s*[x×]\s*(.+)$/i);
            if (m) { mult = Math.max(1, parseInt(m[1], 10)); nom = m[2].trim(); }
            const shares = meatShares(nom);
            for (const sym of Object.keys(shares)) addPiece(pieces, sym, portion(sym) * shares[sym] * mult * qty);
        }
    }

    // Recette FIXE : composition immuable, ne dépendant d'aucun choix client.
    let recetteConnue = false;
    if (!viandes.length) {
        for (const [re, recette] of RECETTES_FIXES) {
            if (!re.test(nomItem)) continue;
            for (const sym of Object.keys(recette)) addPiece(pieces, sym, recette[sym] * qty);
            recetteConnue = true;
            break;
        }
    }

    // Frites : elles vont au bain de friture, donc elles font partie de ce qu'il faut CUIRE.
    const frites = portionsFrites(nomItem, orderItem?.composition_snapshot || {}, instruction, readAddons(orderItem)) * qty;
    if (frites > 0) addPiece(pieces, 'F', frites);

    const inconnu = !viandes.length && !recetteConnue && RECETTE_INCONNUE.some((re) => re.test(nomItem));

    return { pieces, inconnu };
}

/**
 * Rend la ligne lue par le cuisinier : « 9K 3P 2Cordon ».
 * K vient en tête : c'est la viande la plus longue à cuire, donc la première sur la plancha.
 */
export function renderCuisson(pieces, inconnus = 0) {
    const syms = Object.keys(pieces || {});
    if (!syms.length && !inconnus) return '';

    // Viandes d'abord (K en tête : la plus longue à cuire), puis les frites, puis l'inconnu.
    const rang = (s) => (s === 'K' ? 0 : s === 'P' ? 1 : s === 'F' ? 3 : s === '?' ? 4 : 2);
    syms.sort((a, b) => rang(a) - rang(b) || a.localeCompare(b));

    const parts = syms.map((s) => `${formatNombre(pieces[s])}${s}`);
    if (inconnus > 0) parts.push(`${inconnus}×?`);
    return parts.join(' ');
}

/**
 * Agrège TOUTE la commande en une seule ligne de cuisson — le cœur de la demande owner :
 * « on va tous les assembler et dire une seule fois qu'il y en a neuf ».
 * @returns {{pieces: Object<string, number>, inconnus: number, texte: string}}
 */
export function cuissonForOrder(orderItems) {
    const total = {};
    let inconnus = 0;

    for (const oi of Array.isArray(orderItems) ? orderItems : []) {
        const r = meatPortionsForItem(oi);
        for (const sym of Object.keys(r.pieces)) addPiece(total, sym, r.pieces[sym]);
        if (r.inconnu) inconnus += Math.max(1, Number(oi?.quantity) || 1);
    }

    return { pieces: total, inconnus, texte: renderCuisson(total, inconnus) };
}

// ── [BOISSONS EN BAS 2026-12-02 · propriétaire] « Comme sur Uber : boissons et desserts tout en bas, aussi pour le site et le
// téléphone. » Jumeau STRICT du PHP : KitchenTicketSymbolicFormatter::boissonsEtDessertsDeLaLigne() + le ticket cuisine.
export const LIGNE_BOISSON_RE = /^\s*(?:↳\s*)?(?:boissons?(?:\s+menu)?|desserts?(?:\s+menu)?)\s*:\s*(.+?)\s*\.?\s*$/iu;
const DESSERT_RE = /dessert|cr[eê]pe|g[aâ]teau|\bglaces?\b|tiramisu|\btartes?\b|daim|cookie|brownie|muffin|donut|beignet|fondant|mousse au chocolat|panna cotta|sundae|milk ?shake/u;

export function estDessertSeul(nom) {
    const n = String(nom || '').toLowerCase().trim();
    return n !== '' && !/menu|formule/.test(n) && DESSERT_RE.test(n);
}

/** Ce qui fait d'une ligne une consigne et non une canette. Jumeau PHP CONSIGNE_BOISSON_RE. */
const CONSIGNE_BOISSON_RE = /allerg|intol|c(?:é|oe|œ)liaq|gluten|\bsans\b|\bpas\b|\bnote\b|\.\s+\S/iu;

/** Nom de la boisson / du dessert d'une ligne qui ne dit QUE cela, sinon null (jumeau PHP boissonEcriteSeule : jamais une consigne). */
export function boissonEcriteSeule(ligne) {
    const m = LIGNE_BOISSON_RE.exec(String(ligne || ''));
    if (!m) return null;
    const nom = m[1].replace(/^[\s.]+|[\s.]+$/g, '');
    if (CONSIGNE_BOISSON_RE.test(nom) || !(isDrinkName(nom) || estDessertSeul(nom))) return null;
    return nom;
}

/** Boissons et desserts pris AVEC une ligne, par exemplaire : [{ nom, q }]. Dans une voie on ADDITIONNE ; entre voies, le maximum. */
export function boissonsEtDessertsDeLaLigne(orderItem) {
    const voies = [new Map(), new Map(), new Map()];
    const noms = new Map();
    const ajouter = (voie, brut, q) => {
        const nom = String(brut || '').replace(/^[\s.]+|[\s.]+$/g, '');
        if (!nom || isMenuItem(nom)) return;
        const cle = nom.toLowerCase().replace(/\s+/g, ' ');
        if (!noms.has(cle)) noms.set(cle, nom);
        voies[voie].set(cle, (voies[voie].get(cle) || 0) + q);
    };
    for (const l of drinkAddonLabels(orderItem)) {
        const m = /^(\d+)×\s*(.+)$/u.exec(l);
        if (m) ajouter(0, m[2], parseInt(m[1], 10));
    }
    const photoUber = orderItem?.composition_snapshot?.source === 'uber_eats_photo';
    for (const a of readAddons(orderItem)) {
        if (!photoUber && String(a?.role || '').toLowerCase() === 'dessert') ajouter(0, addonName(a), parseInt(a?.quantity, 10) || 1);
    }
    const instruction = String(orderItem?.instruction || '');
    for (const ln of instruction.split(/\r?\n/)) {
        const nom = boissonEcriteSeule(ln);
        if (nom) ajouter(1, nom, 1);
    }
    for (const l of extractFormuleDrinkLines(instruction)) ajouter(2, l.replace(/^BOISSON:\s*/u, ''), 1);

    return [...noms].map(([cle, nom]) => ({ nom, q: Math.max(...voies.map((v) => v.get(cle) || 0)) }));
}

/**
 * Range une commande pour la cuisine : les produits (sans leurs boissons), puis en bas les boissons et desserts cumulés,
 * puis les boissons / desserts commandés seuls, écrits en entier.
 * @returns {{ produits: Array<{item, lines}>, totaux: string[], seuls: Array<{item, lines}> }}
 */
export function organiserCuisine(items) {
    const produits = [];
    const seuls = [];
    const totaux = new Map();
    for (const item of items || []) {
        const rendu = renderItemSymbolic(item);
        const nom = String(item?.item_name || item?.name || '');
        const libre = item?.line_type === 'manual_supplement';
        if (!libre && !isMenuItem(nom) && (isDrinkName(nom) || estDessertSeul(nom))) {
            // Un dessert à choix (parfum…) garde son choix à côté de son nom.
            const choix = isDrinkName(nom) ? [] : (item?.composition_snapshot?.lines || []).map((l) => String(l?.variation_name || '').trim()).filter(Boolean);
            const titre = choix.length ? `${nom.trim()} (${choix.join(', ')})` : nom.trim();
            const lines = rendu.lines.map((l) => (l.type === 'symbolic-main' ? { ...l, label: titre } : l));
            seuls.push({ item, lines });
            continue;
        }
        const qte = Math.max(1, parseInt(item?.quantity, 10) || 1);
        for (const { nom: boisson, q } of boissonsEtDessertsDeLaLigne(item)) {
            const cle = boisson.toLowerCase();
            const deja = totaux.get(cle);
            totaux.set(cle, { nom: deja ? deja.nom : boisson, q: (deja ? deja.q : 0) + q * qte });
        }
        const lines = [];
        for (const l of rendu.lines) {
            if (l.type === 'menu_child') continue;
            if (l.type === 'instruction') {
                const reste = String(l.label || '').split('\n').filter((x) => boissonEcriteSeule(x) === null).join('\n').trim();
                if (reste) lines.push({ ...l, label: reste, visualClass: kdsInstructionVisualClass(reste) });
                continue;
            }
            lines.push(l);
        }
        produits.push({ item, lines });
    }

    return { produits, totaux: [...totaux.values()].map((t) => `${t.q}× ${t.nom}`), seuls };
}
