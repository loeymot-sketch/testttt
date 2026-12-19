/**
 * [CAISSE COMPACTE 2026-11-24 · propriétaire « agrandir au maximum l'espace »]
 *
 * Le ruban de la caisse (Encaissement, Suivi, Cuisine, Tiroir, Caisse…) peut vivre à deux endroits :
 *   · DANS la barre du haut, entre le logo et le compte — il ne coûte alors aucune ligne à la caisse ;
 *   · dans la page, sur sa propre ligne — le repli quand la barre du haut n'a pas la largeur.
 *
 * La règle tient en une phrase : le ruban monte dans la barre du haut SEULEMENT s'il y tient en entier sur une
 * ligne. Un bouton n'est jamais coupé, masqué ni rangé dans un menu pour gagner de la place. Ces fonctions
 * sont pures (elles lisent des mesures, ne touchent à rien) pour que la règle soit éprouvée sans navigateur.
 */

/** Identifiant de l'emplacement réservé au ruban dans la barre du haut (BackendNavbarComponent). */
export const EMPLACEMENT_RUBAN = 'caisse-ruban-entete';

/** Largeur d'écran sous laquelle la barre du haut change de forme (tablette, téléphone) : le ruban reste dans la page. */
export const LARGEUR_MIN_RUBAN_ENTETE = 1024;

/**
 * L'écran est-il assez large pour TENTER de monter le ruban dans la barre du haut ?
 * `fenetre` : l'objet `window` (ou un double de test exposant `matchMedia`).
 */
export function ecranAccepteRubanEntete(fenetre) {
    if (!fenetre || typeof fenetre.matchMedia !== 'function') {
        return false;
    }
    try {
        return !!fenetre.matchMedia(`(min-width: ${LARGEUR_MIN_RUBAN_ENTETE}px)`).matches;
    } catch (e) {
        return false;
    }
}

/**
 * Le ruban déborde-t-il de son emplacement ? Un emplacement absent compte comme un débordement : sans
 * emplacement, le ruban n'a nulle part où monter. Tolérance d'un pixel (arrondis du zoom caisse 0,9).
 */
export function rubanDeborde(emplacement) {
    if (!emplacement) {
        return true;
    }
    const contenu = Number(emplacement.scrollWidth);
    const place = Number(emplacement.clientWidth);
    if (!Number.isFinite(contenu) || !Number.isFinite(place) || place <= 0) {
        return true;
    }
    return contenu > place + 1;
}
