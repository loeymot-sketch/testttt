/**
 * [MUR COMPACT 2026-11-24 · propriétaire « agrandir au maximum l'espace »]
 *
 * Combien de numéros un panneau de l'écran de statut (télé tournée vers la salle) affiche-t-il SANS défiler ?
 * Avant, le défilement automatique démarrait au 9ᵉ numéro quel que soit l'écran : sur une télé 1920×1080, où une
 * trentaine de numéros tiennent désormais (plusieurs colonnes), les clients auraient vu la liste défiler alors que
 * tout tenait à l'écran. La capacité se CALCULE donc à partir de la zone réelle. Fonction pure : éprouvée sans
 * navigateur, et la même règle sert aux deux panneaux.
 */

/** Largeur minimale d'une colonne de numéros : « N°A0043 » en 56 px gras (même valeur que la grille CSS). */
export const LARGEUR_NUMERO = 270;
/** Écart entre deux colonnes (même valeur que la grille CSS). */
export const ECART_COLONNES = 12;
/** Hauteur d'une rangée : numéro de 56 px (interligne 1,1) + marge basse de 32 px. */
export const HAUTEUR_RANGEE = 94;
/** Marge intérieure de la zone (12 px de chaque côté). */
export const MARGE_ZONE = 24;
/** Marge basse d'un numéro (`mb-8`) : la DERNIÈRE rangée n'en a pas besoin pour être entièrement visible. */
export const MARGE_BASSE_NUMERO = 32;
/** Seuil historique, gardé tant que la zone n'est pas mesurable : jamais moins bien qu'avant. */
export const CAPACITE_PAR_DEFAUT = 8;

/**
 * @param {number} largeur  largeur intérieure de la zone des numéros (clientWidth), en px
 * @param {number} hauteur  hauteur intérieure de la zone (clientHeight), en px
 * @returns {number} nombre de numéros affichables sans défilement (au moins 1)
 */
export function capaciteMur(largeur, hauteur) {
    const l = Number(largeur);
    const h = Number(hauteur);
    if (!Number.isFinite(l) || !Number.isFinite(h) || l <= 0 || h <= 0) {
        return CAPACITE_PAR_DEFAUT;
    }
    const colonnes = Math.max(1, Math.floor((l - MARGE_ZONE + ECART_COLONNES) / (LARGEUR_NUMERO + ECART_COLONNES)));
    const rangees = Math.max(1, Math.floor((h - MARGE_ZONE + MARGE_BASSE_NUMERO) / HAUTEUR_RANGEE));
    return colonnes * rangees;
}
