<template>
    <!-- [GOAL UX 2026-07-25] Navigation cohérente entre les pages secondaires de la caisse
         (Encaissement · Suivi · Historique · Écran client) + Retour caisse. Le caissier
         circule d'une page à l'autre sans passer par la sidebar admin. Miroir du toolbar
         déjà présent sur le tracker de suivi. -->
    <!-- [ÉCRANS CAISSE COMPACTS 2026-11-24 · propriétaire « récupérer un maximum de place »] UNE seule ligne.
         Les dix accès passaient sur deux rangées et « Retour caisse » seul sur une troisième : 117 px mesurés
         à 1366 px, avant le premier ticket. Les accès tiennent maintenant sur une ligne qui défile sur le côté
         quand l'écran est étroit (doigt, molette, clavier) ; « Retour caisse » reste épinglé à droite, toujours
         visible. Aucun accès n'est retiré ni rangé dans un menu. -->
    <nav
        class="caisse-secondary-nav"
        :class="{ 'csn-deborde-debut': debordeDebut, 'csn-deborde-fin': debordeFin }"
        :aria-label="$t('menu.encaissement') + ' — navigation'"
        data-testid="caisse-secondary-nav"
    >
        <div class="csn-piste">
        <!-- Flèches : n'existent QUE s'il reste des accès hors champ de ce côté. Elles disent, sans ambiguïté,
             que la ligne continue — un fondu seul peut passer pour un simple effet. -->
        <button
            v-if="debordeDebut"
            type="button"
            class="csn-fleche csn-fleche--debut"
            aria-label="Voir les accès précédents"
            title="Voir les accès précédents"
            data-testid="csn-fleche-debut"
            @click="defilerDUnCran(-1)"
        ><span aria-hidden="true">‹</span></button>
        <button
            v-if="debordeFin"
            type="button"
            class="csn-fleche csn-fleche--fin"
            aria-label="Voir les accès suivants"
            title="Voir les accès suivants"
            data-testid="csn-fleche-fin"
            @click="defilerDUnCran(1)"
        ><span aria-hidden="true">›</span></button>
        <div ref="groupe" class="csn-group" data-testid="csn-group" @scroll.passive="mesurerDebordement" @wheel="defilerALaMolette">
            <router-link
                :to="{ name: 'admin.encaissement' }"
                class="csn-link"
                :class="{ active: current === 'encaissement' }"
                :aria-current="current === 'encaissement' ? 'page' : null"
                data-testid="csn-encaissement"
            >
                <span class="csn-ico" aria-hidden="true">💶</span>
                <span>{{ $t('menu.encaissement') }}</span>
            </router-link>
            <router-link
                :to="{ name: 'admin.pos-orders.tracker' }"
                class="csn-link"
                :class="{ active: current === 'suivi' }"
                :aria-current="current === 'suivi' ? 'page' : null"
                data-testid="csn-suivi"
            >
                <span class="csn-ico" aria-hidden="true">📋</span>
                <span>{{ $t('pos.tracker.title') }}</span>
            </router-link>
            <!-- [LIVRAISONS-PAGE 2026-10-23] Les commandes à livrer et la bascule nos livreurs ⇄ Uber, à un clic de chaque page caisse ;
                 l'écran livreur (page autonome pour téléphone) s'ouvre dans un nouvel onglet : on ne quitte pas la caisse. -->
            <router-link
                :to="{ name: 'admin.livraisons' }"
                class="csn-link"
                :class="{ active: current === 'livraisons' }"
                :aria-current="current === 'livraisons' ? 'page' : null"
                data-testid="csn-livraisons"
            >
                <span class="csn-ico" aria-hidden="true">🛵</span>
                <span>{{ $t('menu.livraisons') }}</span>
            </router-link>
            <a
                href="/livreur"
                target="_blank"
                rel="noopener"
                class="csn-link"
                data-testid="csn-livreur"
            >
                <span class="csn-ico" aria-hidden="true">📱</span>
                <span>{{ $t('menu.livreur_screen') }}</span>
            </a>
            <router-link
                :to="{ name: 'admin.historique.list' }"
                class="csn-link"
                :class="{ active: current === 'historique' }"
                :aria-current="current === 'historique' ? 'page' : null"
                data-testid="csn-historique"
            >
                <span class="csn-ico" aria-hidden="true">🗂️</span>
                <span>{{ $t('menu.historique') }}</span>
            </router-link>
            <!-- [FACTURE PRO 2026-11-14] Facture à montant libre pour un client professionnel (hors ticket de caisse). -->
            <router-link
                :to="{ name: 'admin.facture-pro' }"
                class="csn-link"
                :class="{ active: current === 'facture-pro' }"
                :aria-current="current === 'facture-pro' ? 'page' : null"
                data-testid="csn-facture-pro"
            >
                <span class="csn-ico" aria-hidden="true">🧾</span>
                <span>{{ $t('menu.facture_pro') }}</span>
            </router-link>
            <router-link
                :to="{ name: 'admin.order-status-screen' }"
                target="_blank"
                rel="noopener"
                class="csn-link"
                data-testid="csn-oss"
            >
                <span class="csn-ico" aria-hidden="true">🖥️</span>
                <span>{{ $t('pos.tracker.customer_screen') }}</span>
            </router-link>
            <!-- [2026-08-13 · propriétaire : « accès admin caisse »] Les cinq écrans de la roue
                 existaient et fonctionnaient, mais AUCUN lien n'y menait : il fallait taper les
                 URL de mémoire. Un écran de service qu'on ne peut pas trouver n'existe pas.

                 C'est un `<a>` et non un `router-link` : la roue est une page Blade autonome,
                 hors de l'application Vue. Un `router-link` chercherait une route qui n'existe
                 pas dans le routeur et resterait muet.

                 `target="_blank"` : le caissier ne doit JAMAIS perdre sa caisse de vue pour
                 aller valider un tour. Il revient d'un geste, sa commande en cours intacte.

                 [2026-08-13, second passage] Le libellé était écrit en clair : `fr.json` portait
                 alors des modifications non committées d'une autre session, et y ajouter une clé
                 m'aurait obligé à committer son travail inachevé. Ce fichier est maintenant
                 propre, la clé est posée, et le libellé passe par `$t(...)` comme ses voisins. -->
            <!-- [ESPACE ROUE 2026-11-19 · propriétaire] Trois accès SÉPARÉS depuis la caisse : l'espace
                 commerçant de la roue (tableau de bord, cadeaux, lots), les avis & réseaux (même espace,
                 rubrique dédiée), et l'hygiène. La passe signée évite de retaper le code de la maison. -->
            <a
                href="/admin/roue"
                target="_blank"
                rel="noopener"
                class="csn-link"
                data-testid="csn-roue"
                @click="ouvrirRoue($event, 'espace')"
            >
                <span class="csn-ico" aria-hidden="true">🎡</span>
                <span>{{ $t('menu.espace_roue') }}</span>
            </a>
            <a
                href="/admin/roue"
                target="_blank"
                rel="noopener"
                class="csn-link"
                data-testid="csn-avis"
                @click="ouvrirRoue($event, 'avis')"
            >
                <span class="csn-ico" aria-hidden="true">⭐</span>
                <span>{{ $t('menu.avis_reseaux') }}</span>
            </a>
            <router-link
                :to="{ name: 'admin.hygiene.home' }"
                class="csn-link"
                data-testid="csn-hygiene"
            >
                <span class="csn-ico" aria-hidden="true">🧼</span>
                <span>{{ $t('menu.hygiene') }}</span>
            </router-link>
        </div>
        </div>
        <router-link
            :to="{ name: 'admin.pos' }"
            class="csn-link csn-back"
            data-testid="csn-back-caisse"
        >
            <span class="csn-ico" aria-hidden="true">←</span>
            <span>{{ $t('pos.tracker.back_to_pos') }}</span>
        </router-link>
    </nav>
</template>

<script>
export default {
    name: 'CaisseSecondaryNav',
    props: {
        // 'encaissement' | 'suivi' | 'historique' — met en surbrillance la page courante.
        current: { type: String, default: '' },
    },
    data() {
        return {
            // Reste-t-il des accès hors champ à gauche / à droite ? Pilote le fondu de bord : sans lui, une
            // ligne qui défile ressemble à une ligne complète et les derniers accès passent pour absents.
            debordeDebut: false,
            debordeFin: false,
        };
    },
    mounted() {
        this.$nextTick(() => {
            this.montrerLaPageCourante();
            this.mesurerDebordement();
        });
        this._csnSurRedimension = () => this.mesurerDebordement();
        window.addEventListener('resize', this._csnSurRedimension);
    },
    beforeUnmount() {
        if (this._csnSurRedimension) {
            window.removeEventListener('resize', this._csnSurRedimension);
            this._csnSurRedimension = null;
        }
    },
    methods: {
        /** Met à jour les deux fondus de bord d'après la position de défilement réelle. */
        mesurerDebordement() {
            const g = this.$refs.groupe;
            if (!g) return;
            const reste = g.scrollWidth - g.clientWidth;
            this.debordeDebut = reste > 1 && g.scrollLeft > 1;
            this.debordeFin = reste > 1 && g.scrollLeft < reste - 1;
        },
        /**
         * La page courante doit être VISIBLE à l'arrivée, même si son accès est au-delà du bord (Facture pro
         * à 1366 px). On règle `scrollLeft` à la main plutôt que `scrollIntoView` : celui-ci fait aussi défiler
         * la page entière, et ferait sauter l'écran à chaque ouverture.
         */
        montrerLaPageCourante() {
            const g = this.$refs.groupe;
            if (!g || typeof g.querySelector !== 'function') return;
            const actif = g.querySelector('.csn-link.active');
            if (!actif) return;
            // Position mesurée DANS la ligne : `offsetLeft` serait relatif à un ancêtre positionné, pas au groupe.
            const cadre = g.getBoundingClientRect();
            const boite = actif.getBoundingClientRect();
            const debut = boite.left - cadre.left + g.scrollLeft;
            const fin = debut + boite.width;
            // 44 px de garde : l'accès courant doit sortir du fondu de bord ET de sous la flèche (28 px).
            if (fin > g.scrollLeft + g.clientWidth - 44) {
                g.scrollLeft = fin - g.clientWidth + 44;
            } else if (debut < g.scrollLeft + 44) {
                g.scrollLeft = Math.max(0, debut - 44);
            }
        },
        /** Avance (sens = 1) ou recule (sens = -1) la ligne d'environ deux tiers de sa largeur visible. */
        defilerDUnCran(sens) {
            const g = this.$refs.groupe;
            if (!g) return;
            const pas = sens * Math.max(160, Math.round(g.clientWidth * 0.66));
            if (typeof g.scrollBy === 'function') {
                g.scrollBy({ left: pas, behavior: 'smooth' });
            } else {
                g.scrollLeft += pas;
            }
            // Défilement instantané (pas d'animation, donc parfois pas d'événement `scroll`) : on remesure.
            this.$nextTick(() => this.mesurerDebordement());
        },
        /**
         * Souris sans molette horizontale : la molette verticale fait défiler la ligne — mais SEULEMENT si la
         * ligne déborde et peut encore avancer dans ce sens. Sinon l'événement est laissé à la page, qui doit
         * continuer de défiler normalement quand le pointeur survole la navigation.
         */
        defilerALaMolette(evenement) {
            const g = this.$refs.groupe;
            if (!g || !evenement) return;
            const reste = g.scrollWidth - g.clientWidth;
            if (reste <= 1) return;
            if (Math.abs(evenement.deltaX) > Math.abs(evenement.deltaY)) return; // geste déjà horizontal
            const pas = evenement.deltaY;
            if (!pas) return;
            const peutAvancer = pas > 0 ? g.scrollLeft < reste - 1 : g.scrollLeft > 1;
            if (!peutAvancer) return;
            evenement.preventDefault();
            g.scrollLeft += pas;
        },
        /**
         * OUVRIR LA ROUE SANS RETAPER LE CODE DE LA MAISON.
         *
         * Le `href` du lien reste `/admin/roue` et ce n'est pas un détail : si JavaScript échoue,
         * si la méthode n'est pas montée, si un clic-milieu contourne le gestionnaire, le lien
         * mène quand même quelque part d'utile — la porte à code, qui marche toujours. On ne
         * remplace pas un chemin, on en ajoute un plus court.
         *
         * L'ONGLET EST OUVERT AVANT LE MOINDRE `await`. Un `window.open` appelé après une
         * promesse n'est plus rattaché au clic de l'utilisateur : le navigateur le bloque comme
         * une fenêtre surgissante. C'est le piège classique de ce motif, et il ne se voit qu'en
         * conditions réelles — jamais dans un test qui appelle la méthode directement.
         *
         * Pas de `noopener` dans l'appel : avec cette option, `window.open` rend `null` et il
         * devient impossible de poser l'adresse ensuite. On coupe donc le lien d'ouverture
         * APRÈS coup, ce qui donne la même protection.
         */
        async ouvrirRoue(evenement, ecran = 'espace') {
            evenement.preventDefault();

            const onglet = window.open('about:blank', '_blank');
            if (!onglet) {
                // Fenêtre bloquée : on n'insiste pas, on navigue dans l'onglet courant plutôt que
                // de ne rien faire — un bouton qui ne fait rien est vécu comme une panne.
                window.location.href = '/admin/roue';
                return;
            }

            try {
                const { data } = await axios.post('/admin/wheel/screen-pass', { ecran });
                onglet.location = (data && data.url) ? data.url : '/admin/roue';
            } catch (e) {
                // Compte sans droit caisse, réseau coupé, route absente : dans tous les cas la
                // porte à code reste ouverte. Jamais d'impasse.
                onglet.location = '/admin/roue';
            } finally {
                try { onglet.opener = null; } catch (e) { /* déjà navigué : sans conséquence */ }
            }
        },
    },
};
</script>

<style scoped>
/* [ÉCRANS CAISSE COMPACTS 2026-11-24] Une seule ligne : les accès défilent, « Retour caisse » reste à droite.
   Avant : `flex-wrap: wrap` sur la barre ET sur le groupe → 3 rangées (117 px) à 1366 px. */
.caisse-secondary-nav {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: nowrap;
    min-width: 0;
    margin-bottom: 10px;
}
/* La piste : la zone où la ligne défile. Elle porte les deux flèches, posées PAR-DESSUS les bords (aucun
   décalage de la ligne quand une flèche apparaît ou disparaît). */
.csn-piste {
    position: relative;
    flex: 1 1 auto;
    min-width: 0;
}
.csn-fleche {
    position: absolute;
    top: 50%;
    z-index: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    margin-top: -14px;
    padding: 0 0 2px;
    border-radius: 999px;
    border: 1.5px solid #E5E5EF;
    background: #FFFFFF;
    color: #1B1B3A;
    font-size: 18px;
    font-weight: 700;
    line-height: 1;
    cursor: pointer;
    box-shadow: 0 1px 4px rgba(27, 27, 58, 0.18);
}
.csn-fleche:hover { border-color: #F4501E; color: #F4501E; }
.csn-fleche--debut { left: 0; }
.csn-fleche--fin { right: 0; }
.csn-group {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: nowrap;
    min-width: 0;
    overflow-x: auto;
    overflow-y: hidden;
    overscroll-behavior-x: contain;
    -webkit-overflow-scrolling: touch;
    scrollbar-width: none;
    /* Réserve pour l'ombre de l'accès actif et l'anneau de focus clavier, que `overflow` rognerait. */
    padding: 3px 2px;
}
.csn-group::-webkit-scrollbar { display: none; }
/* Fondu de bord : dit « il y en a encore de ce côté ». Posé seulement quand c'est vrai (cf. mesurerDebordement). */
.csn-deborde-fin .csn-group {
    -webkit-mask-image: linear-gradient(to right, #000 calc(100% - 36px), transparent);
    mask-image: linear-gradient(to right, #000 calc(100% - 36px), transparent);
}
.csn-deborde-debut .csn-group {
    -webkit-mask-image: linear-gradient(to left, #000 calc(100% - 36px), transparent);
    mask-image: linear-gradient(to left, #000 calc(100% - 36px), transparent);
}
.csn-deborde-debut.csn-deborde-fin .csn-group {
    -webkit-mask-image: linear-gradient(to right, transparent, #000 36px, #000 calc(100% - 36px), transparent);
    mask-image: linear-gradient(to right, transparent, #000 36px, #000 calc(100% - 36px), transparent);
}
.csn-link {
    display: inline-flex;
    align-items: center;
    flex: 0 0 auto;
    gap: 6px;
    min-height: 36px;
    padding: 0 12px;
    border-radius: 999px;
    border: 1.5px solid #E5E5EF;
    background: #FFFFFF;
    color: #1B1B3A;
    font-weight: 700;
    font-size: 13px;
    line-height: 1;
    text-decoration: none;
    transition: border-color 0.15s ease, background 0.15s ease, color 0.15s ease, transform 0.08s ease;
    white-space: nowrap;
}
.csn-link:hover { border-color: #F4501E; color: #F4501E; }
.csn-link:active { transform: scale(0.97); }
.csn-link.active {
    background: #F4501E;
    border-color: #F4501E;
    color: #FFFFFF;
    box-shadow: 0 2px 6px rgba(244, 80, 30, 0.22);
}
.csn-link.csn-back {
    margin-left: auto;
    color: #6B6B85;
    border-style: dashed;
}
.csn-link.csn-back:hover { color: #F4501E; }
.csn-ico { font-size: 15px; }
</style>
