/**
 * Note d'une ligne du panier de la borne, SANS ce que la ligne des options dit déjà.
 *
 * [BORNE COMPACTE 2026-11-24] Mesuré sur le panier : sous « Poulet mariné, Ketchup, Pain · Salade,
 * Tomate… » la borne réécrivait « Pain : Pain. Viandes : Poulet mariné ×1 ». Cette note est faite
 * pour la CUISINE (c'est elle que lit le ticket) ; pour le client c'est la même chose écrite deux
 * fois. Ici on ne décide QUE de ce qui s'affiche dans le panier : la note enregistrée sur la
 * ligne, envoyée à la commande et imprimée en cuisine, n'est jamais modifiée.
 *
 * Une partie « Libellé : valeurs » n'est retirée que si :
 *   - son libellé fait partie de ceux passés en `repeatLabels` (le pain, les viandes) ;
 *   - CHAQUE valeur figure déjà, à l'identique, parmi les options affichées ;
 *   - aucune quantité ne dépasse 1 (« ×2 » est une information que les options ne portent pas).
 * Au moindre doute la partie est gardée : l'échec de cette fonction, c'est une redite, jamais une
 * information perdue. La formule, la sauce des frites, les viandes ou sauces « en plus » et la
 * note libre du client ne sont jamais retirées.
 *
 * @param {string|null|undefined} instruction  note de la ligne (déjà nettoyée pour l'affichage)
 * @param {string[]} optionNames               noms des options affichées sur la ligne
 * @param {string[]} repeatLabels              libellés dont les valeurs répètent les options
 * @returns {string} ce qu'il reste à afficher ('' = rien de plus que les options)
 */
export function kioskCartNoteSansRedite(instruction, optionNames, repeatLabels) {
    const note = String(instruction || '').trim();
    if (!note) return '';

    const connus = new Set((optionNames || []).map(normaliser).filter(Boolean));
    const libelles = new Set((repeatLabels || []).map(normaliser).filter(Boolean));
    if (connus.size === 0 || libelles.size === 0) return note;

    const parties = note.split('. ');
    const gardees = parties.filter((partie) => !estUneRedite(partie, connus, libelles));
    // Rien de retiré : on rend la note d'origine, au caractère près.
    if (gardees.length === parties.length) return note;
    return gardees.join('. ').trim();
}

function normaliser(texte) {
    return String(texte || '').normalize('NFC').toLowerCase().replace(/\s+/g, ' ').trim();
}

function estUneRedite(partie, connus, libelles) {
    const m = /^\s*([^:]+?)\s*:\s*(.+?)\.?\s*$/.exec(partie);
    if (!m || !libelles.has(normaliser(m[1]))) return false;

    const valeurs = m[2].split(',').map((v) => v.trim()).filter(Boolean);
    if (valeurs.length === 0) return false;

    return valeurs.every((valeur) => {
        // « Poulet mariné ×1 » : la quantité 1 ne dit rien de plus que le nom.
        const q = /^(.*?)\s+[×x]\s*(\d+)$/i.exec(valeur);
        if (q && Number(q[2]) !== 1) return false;
        return connus.has(normaliser(q ? q[1] : valeur));
    });
}
