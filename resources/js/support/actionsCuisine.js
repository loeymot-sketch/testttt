/**
 * [CAISSE GÈRE TOUT 2026-11-22 · propriétaire] « Une commande, je l'ai sortie moi-même, ils ont oublié de la mettre prête. »
 *
 * La caisse marque une commande PRÊTE par la MÊME route que l'écran cuisine (`admin/kds-order/change-status`) : mêmes contrôles
 * (`expected_status`, machine à états), mêmes effets (écran client, suivi, notification « prête »). Une commande encore « acceptée »
 * passe d'abord « en préparation » — la machine à états n'autorise pas le saut direct, et la cuisine fait ces deux pas elle aussi.
 */
import orderStatusEnum from '../enums/modules/orderStatusEnum';
import { buildIdempotencyHeaders } from '../helpers/idempotencyHeaders';

async function passer(http, id, de, vers) {
    const payload = { id, status: vers, expected_status: de };
    await http.post(`admin/kds-order/change-status/${id}`, payload, { headers: buildIdempotencyHeaders(payload) });
}

/**
 * @param {{ post: Function }} http  axios (injecté : testable sans réseau)
 * @param {{ id: number, status: number|string }} commande
 * @returns {Promise<number>} le statut final (PREPARED), ou lève l'erreur HTTP telle quelle.
 */
export async function marquerPreteEnCuisine(http, commande) {
    const id = commande?.id;
    let statut = parseInt(commande?.status, 10);
    if (!id) throw new Error('Commande inconnue.');
    if (statut === orderStatusEnum.PREPARED) return statut;
    if (statut === orderStatusEnum.ACCEPT) {
        await passer(http, id, orderStatusEnum.ACCEPT, orderStatusEnum.PREPARING);
        statut = orderStatusEnum.PREPARING;
    }
    if (statut !== orderStatusEnum.PREPARING) {
        throw new Error('Cette commande n\'est pas en cuisine : rien à marquer prêt.');
    }
    await passer(http, id, orderStatusEnum.PREPARING, orderStatusEnum.PREPARED);
    return orderStatusEnum.PREPARED;
}
