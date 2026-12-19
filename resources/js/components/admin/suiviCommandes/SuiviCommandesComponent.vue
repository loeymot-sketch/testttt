<template>
    <div class="col-12">
        <div class="db-card sc">
            <!-- ═══════ ÉCRAN VERROUILLÉ : aucun chiffre, aucune commande dans la page ═══════ -->
            <div v-if="!jeton" class="sc-lock" data-testid="sc-lock">
                <div class="sc-lock-box">
                    <h3 class="db-card-title">Suivi des commandes</h3>
                    <p class="sc-muted">Espace protégé. Saisissez le code pour accéder aux commandes et aux chiffres.</p>
                    <p v-if="forbidden" class="sc-alert" role="alert" data-testid="sc-forbidden">
                        Le suivi des commandes est réservé au responsable (droit « Paramètres »).
                    </p>
                    <template v-else>
                        <div class="sc-dots" :class="{ 'sc-dots-err': !!pinErreur }" aria-live="polite" data-testid="sc-dots">
                            <span v-for="n in 8" :key="n" class="sc-dot" :class="{ 'sc-dot-on': n <= pin.length }"></span>
                        </div>
                        <p v-if="pinErreur" class="sc-pin-err" role="alert" data-testid="sc-pin-error">{{ pinErreur }}</p>
                        <p v-else class="sc-muted sc-pin-hint">{{ pin.length }} chiffre{{ pin.length > 1 ? "s" : "" }} saisi{{ pin.length > 1 ? "s" : "" }}</p>
                        <div class="sc-pad" role="group" aria-label="Clavier numérique">
                            <button v-for="k in ['1','2','3','4','5','6','7','8','9']" :key="k" type="button" class="sc-key" :data-testid="`sc-key-${k}`" :disabled="pinBusy || pinBloque" @click="taper(k)">{{ k }}</button>
                            <button type="button" class="sc-key sc-key-aux" aria-label="Effacer" data-testid="sc-key-del" :disabled="pinBusy || pinBloque" @click="effacer">⌫</button>
                            <button type="button" class="sc-key" data-testid="sc-key-0" :disabled="pinBusy || pinBloque" @click="taper('0')">0</button>
                            <button type="button" class="sc-key sc-key-ok" aria-label="Valider" data-testid="sc-key-ok" :disabled="pinBusy || pinBloque || pin.length < 4" @click="deverrouiller">OK</button>
                        </div>
                    </template>
                </div>
            </div>

            <!-- ═══════ ESPACE DÉVERROUILLÉ ═══════ -->
            <template v-else>
                <div class="db-card-header sc-head">
                    <div>
                        <h3 class="db-card-title">Suivi des commandes</h3>
                        <p class="sc-muted">
                            Espace du responsable : il ne s'affiche pas sur la caisse. Toutes les commandes y restent, même annulées ou supprimées — rien ici ne peut être modifié.
                        </p>
                    </div>
                    <div class="sc-date">
                        <template v-if="section === 'commandes'">
                            <button type="button" class="db-btn-outline" data-testid="sc-prev-day" :disabled="busy" @click="decaler(-1)">‹</button>
                            <input v-model="date" type="date" class="sc-input" data-testid="sc-date" :max="aujourdhui" @change="load(1)" />
                            <button type="button" class="db-btn-outline" data-testid="sc-next-day" :disabled="busy || date >= aujourdhui" @click="decaler(1)">›</button>
                        </template>
                        <button type="button" class="db-btn-outline" data-testid="sc-refresh" :disabled="busy" @click="section === 'journal' ? chargerJournal() : load(page)">Actualiser</button>
                        <button type="button" class="db-btn-outline sc-btn-lock" data-testid="sc-lock-btn" @click="verrouiller(true)">🔒 Verrouiller</button>
                    </div>
                </div>

                <div class="db-card-body">
                    <p v-if="loadError" class="sc-alert" role="alert" data-testid="sc-load-error">{{ loadError }}</p>
                    <p v-else-if="!loaded" class="sc-muted" role="status">Chargement…</p>

                    <div class="sc-sections" role="tablist">
                        <button type="button" role="tab" class="sc-tab" :class="{ 'sc-tab-on': section === 'commandes' }" data-testid="sc-section-commandes" @click="section = 'commandes'">Commandes et chiffres</button>
                        <button type="button" role="tab" class="sc-tab" :class="{ 'sc-tab-on': section === 'journal' }" data-testid="sc-section-journal" @click="ouvrirJournal">Journal de sécurité</button>
                    </div>

                    <!-- ───── Commandes et chiffres ───── -->
                    <template v-if="loaded && section === 'commandes'">
                        <div class="sc-kpis">
                            <div class="sc-kpi sc-kpi-ok" data-testid="sc-kpi-valides">
                                <span class="sc-kpi-label">CA du {{ jourLong(date) }}</span>
                                <b class="sc-kpi-value">{{ euro(resume.valides.total) }}</b>
                                <span class="sc-kpi-sub">{{ resume.valides.nombre }} {{ resume.valides.nombre > 1 ? "commandes" : "commande" }} (hors annulées)</span>
                            </div>
                            <div class="sc-kpi sc-kpi-ko" data-testid="sc-kpi-annulees">
                                <span class="sc-kpi-label">CA annulé / supprimé ce jour</span>
                                <b class="sc-kpi-value">{{ euro(resume.annulees.total) }}</b>
                                <span class="sc-kpi-sub">{{ resume.annulees.nombre }} {{ resume.annulees.nombre > 1 ? "commandes" : "commande" }} — valeur non encaissée</span>
                            </div>
                            <div class="sc-kpi sc-kpi-cours" data-testid="sc-kpi-en-cours">
                                <span class="sc-kpi-label">En cours maintenant</span>
                                <b class="sc-kpi-value">{{ resume.en_cours.nombre }}</b>
                                <span class="sc-kpi-sub">pour {{ euro(resume.en_cours.total) }}</span>
                            </div>
                        </div>

                        <h4 class="sc-h4 sc-h4-first">Chiffre d'affaires</h4>
                        <div class="sc-table-wrap">
                            <table class="sc-table" data-testid="sc-periodes">
                                <thead>
                                    <tr><th>Période</th><th class="r">CA (hors annulées)</th><th class="r">Commandes</th><th class="r">CA annulé</th><th class="r">Annulées</th><th class="r">Total saisi</th></tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(pr, cle) in periodes" :key="cle" class="sc-static" :data-testid="`sc-periode-${cle}`">
                                        <td>{{ pr.libelle }}<span class="sc-muted"> · {{ jourCourt(pr.du) }}<template v-if="pr.du !== pr.au"> → {{ jourCourt(pr.au) }}</template></span></td>
                                        <td class="r"><b>{{ euro(pr.ca) }}</b></td>
                                        <td class="r">{{ pr.nb_valides }}</td>
                                        <td class="r" :class="{ 'sc-ko': pr.annule > 0 }">{{ euro(pr.annule) }}</td>
                                        <td class="r">{{ pr.nb_annulees }}</td>
                                        <td class="r">{{ euro(pr.total) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p class="sc-muted">« Total saisi » = CA + commandes annulées : tout ce qui a été pris, encaissé ou non.</p>

                        <div class="sc-bar">
                            <div class="sc-tabs" role="tablist">
                                <button v-for="o in onglets" :key="o.code" type="button" role="tab" class="sc-tab"
                                    :class="{ 'sc-tab-on': vue === o.code }" :aria-selected="vue === o.code"
                                    :data-testid="`sc-tab-${o.code}`" @click="choisir(o.code)">
                                    {{ o.label }}
                                </button>
                            </div>
                            <input v-model="q" type="search" class="sc-input sc-search" placeholder="N° de commande ou nom du client"
                                data-testid="sc-search" @keyup.enter="load(1)" @search="load(1)" />
                        </div>
                        <p v-if="vue === 'en_cours'" class="sc-muted">Toutes les dates : une commande restée ouverte depuis hier apparaît ici.</p>

                        <p v-if="!commandes.length" class="sc-muted sc-empty" data-testid="sc-empty">{{ vide }}</p>

                        <ul v-else class="sc-list" data-testid="sc-list">
                            <li v-for="c in commandes" :key="c.id" class="sc-order" :class="`sc-g-${c.groupe}`" :data-testid="`sc-order-${c.id}`">
                                <div class="sc-order-head">
                                    <div class="sc-order-id">
                                        <b>N° {{ c.numero }}</b>
                                        <span v-if="c.file" class="sc-chip">File {{ c.file }}</span>
                                        <span class="sc-chip">{{ c.heure }} · {{ jourCourt(c.jour) }}</span>
                                        <span v-if="c.origine" class="sc-chip">{{ c.origine }}</span>
                                        <span v-if="c.type && c.type !== c.origine" class="sc-chip">{{ c.type }}</span>
                                        <span v-if="c.client" class="sc-chip">{{ c.client }}</span>
                                    </div>
                                    <div class="sc-order-right">
                                        <span class="sc-badge" :class="`sc-badge-${c.groupe}`" :data-testid="`sc-statut-${c.id}`">{{ c.statut }}</span>
                                        <b class="sc-total" :class="{ 'sc-total-ko': c.groupe === 'annulee' }">{{ euro(c.total) }}</b>
                                    </div>
                                </div>
                                <ul class="sc-lines">
                                    <li v-for="(l, i) in c.lignes" :key="i" class="sc-line" :class="{ 'sc-line-del': l.supprimee }">
                                        <div class="sc-line-main">
                                            <span><b>{{ l.quantite }} ×</b> {{ l.nom }}<em v-if="l.supprimee" class="sc-muted"> (ligne supprimée)</em></span>
                                            <span class="sc-line-price">{{ euro(l.total) }}</span>
                                        </div>
                                        <div v-if="l.options.length || l.supplements.length || l.formule.length" class="sc-chips">
                                            <span v-for="(o, k) in l.options" :key="`o${k}`" class="sc-tag">
                                                <template v-if="o.label">{{ o.label }} : </template>{{ o.value }}<template v-if="o.quantity"> × {{ o.quantity }}</template>
                                            </span>
                                            <span v-for="(sp, k) in l.supplements" :key="`s${k}`" class="sc-tag sc-tag-plus">+ {{ sp.name }}<template v-if="sp.quantity"> × {{ sp.quantity }}</template></span>
                                            <span v-for="(f, k) in l.formule" :key="`f${k}`" class="sc-tag sc-tag-plus">+ {{ f.name }}<template v-if="f.quantity"> × {{ f.quantity }}</template></span>
                                        </div>
                                        <p v-if="l.consigne" class="sc-note">Note : {{ l.consigne }}</p>
                                    </li>
                                    <li v-if="!c.lignes.length" class="sc-muted">Aucune ligne enregistrée.</li>
                                </ul>
                                <div class="sc-foot">
                                    <span v-if="c.paiement" class="sc-muted">Paiement : {{ c.paiement }}</span>
                                    <span v-if="c.remise" class="sc-muted">Remise : {{ euro(c.remise) }}</span>
                                </div>
                                <p v-if="c.groupe === 'annulee'" class="sc-cancel" :data-testid="`sc-cancel-${c.id}`">
                                    <b>{{ c.statut }}</b>
                                    <template v-if="c.annulation">
                                        <template v-if="c.annulation.le"> le {{ c.annulation.le }}</template>
                                        <template v-if="c.annulation.par"> par {{ c.annulation.par }}</template>
                                        <template v-if="c.annulation.raison"> — {{ c.annulation.raison }}</template>
                                    </template>
                                    <template v-if="c.supprimee_le"> le {{ c.supprimee_le }}</template>
                                    <template v-if="!c.annulation && !c.supprimee_le"> — aucune raison enregistrée</template>
                                    · valeur {{ euro(c.total) }}
                                </p>
                            </li>
                        </ul>

                        <div v-if="meta.last_page > 1" class="sc-pager">
                            <button type="button" class="db-btn-outline" :disabled="busy || meta.current_page <= 1" data-testid="sc-page-prev" @click="load(meta.current_page - 1)">Précédent</button>
                            <span class="sc-muted">Page {{ meta.current_page }} sur {{ meta.last_page }} — {{ meta.total }} commandes</span>
                            <button type="button" class="db-btn-outline" :disabled="busy || meta.current_page >= meta.last_page" data-testid="sc-page-next" @click="load(meta.current_page + 1)">Suivant</button>
                        </div>

                        <h4 class="sc-h4">Jour par jour ({{ jours.length }} derniers jours)</h4>
                        <div class="sc-table-wrap">
                            <table class="sc-table" data-testid="sc-jours">
                                <thead>
                                    <tr><th>Jour</th><th class="r">Commandes</th><th class="r">CA du jour</th><th class="r">Annulées</th><th class="r">CA annulé</th></tr>
                                </thead>
                                <tbody>
                                    <tr v-for="j in jours" :key="j.date" :class="{ 'sc-row-on': j.date === date }" :data-testid="`sc-jour-${j.date}`" @click="aller(j.date)">
                                        <td>{{ jourLong(j.date) }}</td>
                                        <td class="r">{{ j.nb_valides }}</td>
                                        <td class="r"><b>{{ euro(j.total_valides) }}</b></td>
                                        <td class="r">{{ j.nb_annulees }}</td>
                                        <td class="r" :class="{ 'sc-ko': j.total_annulees > 0 }">{{ euro(j.total_annulees) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>

                    <!-- ───── Journal de sécurité ───── -->
                    <template v-if="section === 'journal'">
                        <p v-if="!journal" class="sc-muted" role="status">Chargement du journal…</p>
                        <template v-else>
                            <div class="sc-jstate" :class="journal.sans_entree > 0 ? 'sc-jstate-ko' : 'sc-jstate-ok'" data-testid="sc-journal-etat">
                                <b>{{ journal.total }}</b> événement{{ journal.total > 1 ? "s" : "" }} enregistré{{ journal.total > 1 ? "s" : "" }}
                                <template v-if="journal.depuis"> depuis le {{ journal.depuis }}</template>
                                <template v-if="journal.derniere"> · dernier le {{ journal.derniere }}</template>.
                                <span v-if="journal.sans_entree > 0" class="sc-ko"> ⚠ {{ journal.sans_entree }} commande{{ journal.sans_entree > 1 ? "s" : "" }} sans entrée au journal : à vérifier.</span>
                                <span v-else> Aucune commande sans entrée.</span>
                            </div>
                            <p class="sc-muted">Le journal est rempli par la base de données elle-même à chaque création, modification ou effacement d'une commande. Personne ne peut le modifier ni l'effacer depuis l'application.</p>

                            <h4 class="sc-h4">Commandes effacées de la base</h4>
                            <p v-if="!journal.disparues.length" class="sc-muted" data-testid="sc-disparues-vide">Aucune commande n'a été effacée de la base.</p>
                            <ul v-else class="sc-list" data-testid="sc-disparues">
                                <li v-for="d in journal.disparues" :key="d.id" class="sc-order sc-g-annulee">
                                    <div class="sc-order-head">
                                        <div class="sc-order-id"><b>N° {{ d.numero || d.id }}</b><span v-if="d.jour" class="sc-chip">{{ jourCourt(d.jour) }}</span><span class="sc-chip">Dernier statut : {{ d.statut }}</span></div>
                                        <b class="sc-total sc-total-ko">{{ euro(d.total) }}</b>
                                    </div>
                                    <ul class="sc-lines">
                                        <li v-for="(l, i) in d.lignes" :key="i" class="sc-line">
                                            <div class="sc-line-main"><span><b>{{ l.quantite }} ×</b> {{ l.nom }}</span><span class="sc-line-price">{{ euro(l.total) }}</span></div>
                                            <div v-if="l.options.length || l.supplements.length" class="sc-chips">
                                                <span v-for="(o, k) in l.options" :key="`o${k}`" class="sc-tag"><template v-if="o.label">{{ o.label }} : </template>{{ o.value }}</span>
                                                <span v-for="(sp, k) in l.supplements" :key="`s${k}`" class="sc-tag sc-tag-plus">+ {{ sp.name }}</span>
                                            </div>
                                        </li>
                                    </ul>
                                    <p class="sc-cancel">Effacée de la base le {{ d.effacee_le }} · valeur {{ euro(d.total) }}</p>
                                </li>
                            </ul>

                            <h4 class="sc-h4">Derniers événements</h4>
                            <div class="sc-table-wrap">
                                <table class="sc-table" data-testid="sc-recents">
                                    <thead><tr><th>Quand</th><th>Commande</th><th>Objet</th><th>Événement</th><th>Détail</th></tr></thead>
                                    <tbody>
                                        <tr v-for="(e, i) in journal.recents" :key="i" class="sc-static">
                                            <td>{{ e.le }}</td><td>{{ e.numero || e.order_id }}</td><td>{{ e.objet }}</td>
                                            <td :class="{ 'sc-ko': e.evenement.startsWith('Effacée') }">{{ e.evenement }}</td><td>{{ e.detail }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </template>
                    </template>
                </div>
            </template>
        </div>
    </div>
</template>

<script>
/**
 * [SUIVI COMMANDES 2026-12-18] Espace du responsable : toutes les commandes, en lecture seule, DERRIÈRE UN CODE PIN.
 *
 * Le code est vérifié par le serveur (`POST admin/suivi-commandes/deverrouiller`) : cet écran ne le connaît pas et ne
 * décide de rien. Tant qu'aucun jeton n'a été obtenu, la page ne contient AUCUNE donnée ; le jeton ne vit qu'en mémoire
 * (jamais dans le stockage du navigateur) et disparaît au verrouillage, à l'inactivité (5 min) ou au rechargement.
 * Les noms de produits, de clients et les notes sont des DONNÉES : affichés en texte, jamais comme du HTML.
 */
import axios from "axios";

const VUE_ONGLETS = [
    { code: "toutes", label: "Toutes" },
    { code: "en_cours", label: "En cours" },
    { code: "annulees", label: "Annulées / supprimées" },
    { code: "terminees", label: "Terminées" },
];
const INACTIVITE_MS = 5 * 60 * 1000;
const ENTETE = "X-Suivi-Token";

function aujourdhuiParis() {
    // AAAA-MM-JJ à l'heure de Paris (le jour de travail du restaurant), pas celle du navigateur.
    return new Intl.DateTimeFormat("sv-SE", { timeZone: "Europe/Paris" }).format(new Date());
}

function vide() {
    return {
        resume: { valides: { nombre: 0, total: 0 }, annulees: { nombre: 0, total: 0 }, en_cours: { nombre: 0, total: 0 } },
        periodes: {}, jours: [], commandes: [], journal: null,
        meta: { current_page: 1, last_page: 1, per_page: 40, total: 0 },
    };
}

export default {
    name: "SuiviCommandesComponent",
    data() {
        const aujourdhui = aujourdhuiParis();
        return {
            aujourdhui,
            date: aujourdhui,
            vue: "toutes",
            section: "commandes",
            q: "",
            page: 1,
            onglets: VUE_ONGLETS,
            jeton: null, pin: "", pinErreur: "", pinBusy: false, pinBloque: false,
            loaded: false, loadError: "", forbidden: false, busy: false,
            ...vide(),
            minuteur: null, veille: null, dernierGeste: Date.now(),
        };
    },
    computed: {
        vide() {
            if (this.q.trim() !== "") return "Aucune commande ne correspond à cette recherche.";
            if (this.vue === "en_cours") return "Aucune commande en cours.";
            if (this.vue === "annulees") return "Aucune commande annulée ou supprimée ce jour-là.";
            return "Aucune commande ce jour-là.";
        },
    },
    mounted() {
        window.addEventListener("keydown", this.touche);
        window.addEventListener("pointerdown", this.geste);
        // Rafraîchit seul toutes les 30 s (sans compter comme une activité) ; verrouille après 5 min sans geste.
        this.minuteur = setInterval(() => {
            if (this.jeton && !this.busy && !document.hidden && this.section === "commandes") this.load(this.page, true);
        }, 30000);
        this.veille = setInterval(() => {
            if (this.jeton && Date.now() - this.dernierGeste > INACTIVITE_MS) this.verrouiller(false, "Verrouillé après 5 minutes d'inactivité.");
        }, 10000);
    },
    beforeUnmount() {
        window.removeEventListener("keydown", this.touche);
        window.removeEventListener("pointerdown", this.geste);
        if (this.minuteur) clearInterval(this.minuteur);
        if (this.veille) clearInterval(this.veille);
        this.jeton = null;
    },
    methods: {
        geste() { this.dernierGeste = Date.now(); },
        entete() { return { [ENTETE]: this.jeton }; },

        /* ───── code PIN ───── */
        taper(c) { if (this.pin.length < 8 && !this.pinBusy && !this.pinBloque) { this.pin += c; this.pinErreur = ""; } },
        effacer() { this.pin = this.pin.slice(0, -1); this.pinErreur = ""; },
        touche(e) {
            this.geste();
            if (this.jeton || this.forbidden) return;
            const t = e.target && e.target.tagName;
            if (t === "INPUT" || t === "TEXTAREA") return;
            if (/^\d$/.test(e.key)) this.taper(e.key);
            else if (e.key === "Backspace") this.effacer();
            else if (e.key === "Enter" && this.pin.length >= 4) this.deverrouiller();
        },
        async deverrouiller() {
            if (this.pin.length < 4 || this.pinBusy) return;
            this.pinBusy = true;
            try {
                const res = await axios.post("admin/suivi-commandes/deverrouiller", { pin: this.pin });
                this.jeton = res.data.jeton;
                this.pin = ""; this.pinErreur = ""; this.pinBloque = false;
                this.dernierGeste = Date.now();
                this.loaded = false;
                await this.load(1);
            } catch (e) {
                const r = e && e.response;
                this.pin = "";
                if (r && r.status === 403) this.forbidden = true;
                else if (r && r.status === 429) {
                    this.pinBloque = true;
                    this.pinErreur = (r.data && r.data.message) || "Trop d'essais. Réessayez dans quelques minutes.";
                } else this.pinErreur = (r && r.data && r.data.message) || "Vérification impossible. Vérifiez la connexion.";
            } finally {
                this.pinBusy = false;
            }
        },
        async verrouiller(prevenirServeur, message = "") {
            const jeton = this.jeton;
            // On vide TOUT d'abord : rien ne doit rester dans la page une fois verrouillée.
            this.jeton = null;
            Object.assign(this, vide(), { pin: "", pinErreur: message, pinBloque: false, loaded: false, loadError: "", section: "commandes" });
            if (prevenirServeur && jeton) {
                try { await axios.post("admin/suivi-commandes/verrouiller", {}, { headers: { [ENTETE]: jeton } }); } catch (_) { /* le jeton expire de toute façon */ }
            }
        },
        gererRefus(e) {
            const r = e && e.response;
            if (r && r.status === 423) { this.verrouiller(false, "Session expirée : saisissez de nouveau le code."); return true; }
            if (r && r.status === 403) { this.verrouiller(false); this.forbidden = true; return true; }
            return false;
        },

        /* ───── données ───── */
        async load(page, silencieux = false) {
            if (!this.jeton) return;
            this.busy = true;
            try {
                const params = { date: this.date, vue: this.vue, page };
                if (this.q.trim() !== "") params.q = this.q.trim();
                const res = await axios.get("admin/suivi-commandes", { params, headers: this.entete() });
                const b = (res && res.data) || {};
                this.resume = { ...this.resume, ...(b.resume || {}) };
                this.periodes = b.periodes || {};
                this.jours = Array.isArray(b.jours) ? b.jours : [];
                this.commandes = Array.isArray(b.commandes) ? b.commandes : [];
                this.meta = { ...this.meta, ...(b.meta || {}) };
                this.page = this.meta.current_page || 1;
                this.loaded = true;
                this.loadError = "";
            } catch (e) {
                if (this.gererRefus(e)) return;
                if (!silencieux || !this.loaded) this.loadError = "Le suivi des commandes est indisponible. Vérifiez la connexion puis actualisez la page.";
            } finally {
                this.busy = false;
            }
        },
        ouvrirJournal() { this.section = "journal"; this.chargerJournal(); },
        async chargerJournal() {
            if (!this.jeton) return;
            this.busy = true;
            try {
                const res = await axios.get("admin/suivi-commandes/journal", { headers: this.entete() });
                this.journal = res.data;
                this.loadError = "";
            } catch (e) {
                if (this.gererRefus(e)) return;
                this.loadError = "Le journal est indisponible. Vérifiez la connexion puis actualisez la page.";
            } finally {
                this.busy = false;
            }
        },
        choisir(code) { this.vue = code; this.load(1); },
        aller(d) { this.date = d; this.load(1); },
        decaler(n) {
            const d = new Date(this.date + "T12:00:00");
            d.setDate(d.getDate() + n);
            const s = d.toISOString().slice(0, 10);
            if (s > this.aujourdhui) return;
            this.date = s;
            this.load(1);
        },
        euro(v) {
            return new Intl.NumberFormat("fr-FR", { style: "currency", currency: "EUR" }).format(Number(v) || 0);
        },
        jourLong(d) {
            if (!d) return "";
            return new Intl.DateTimeFormat("fr-FR", { weekday: "short", day: "2-digit", month: "2-digit", timeZone: "UTC" }).format(new Date(d + "T12:00:00Z"));
        },
        jourCourt(d) {
            if (!d) return "";
            return new Intl.DateTimeFormat("fr-FR", { day: "2-digit", month: "2-digit", timeZone: "UTC" }).format(new Date(d + "T12:00:00Z"));
        },
    },
};
</script>

<style scoped>
.sc-head { display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; align-items: flex-start; }
.sc-muted { color: #6b7280; font-size: 14px; margin: 4px 0 0; }
.sc-alert { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; border-radius: 8px; padding: 12px 14px; }
.sc-date { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.sc-input { border: 1px solid #d1d5db; border-radius: 8px; padding: 8px 10px; font-size: 15px; background: #fff; }
.sc-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 12px; margin-bottom: 16px; }
.sc-kpi { border-radius: 12px; padding: 14px 16px; display: flex; flex-direction: column; gap: 2px; border: 1px solid #e5e7eb; background: #fff; }
.sc-kpi-label { font-size: 13px; color: #4b5563; }
.sc-kpi-value { font-size: 28px; line-height: 1.15; color: #1a1a1a; }
.sc-kpi-sub { font-size: 13px; color: #6b7280; }
.sc-kpi-ok { border-left: 5px solid #16a34a; }
.sc-kpi-ko { border-left: 5px solid #dc2626; }
.sc-kpi-ko .sc-kpi-value { color: #b91c1c; }
.sc-kpi-cours { border-left: 5px solid #F4501E; }
.sc-bar { display: flex; flex-wrap: wrap; gap: 10px; justify-content: space-between; align-items: center; margin-bottom: 8px; }
.sc-tabs { display: flex; flex-wrap: wrap; gap: 6px; }
.sc-tab { border: 1px solid #d1d5db; background: #fff; border-radius: 999px; padding: 8px 16px; font-size: 14px; cursor: pointer; min-height: 40px; }
.sc-tab-on { background: #F4501E; border-color: #F4501E; color: #fff; font-weight: 600; }
.sc-search { min-width: 260px; }
.sc-empty { padding: 24px 0; text-align: center; }
.sc-list { list-style: none; margin: 12px 0 0; padding: 0; display: grid; gap: 12px; }
.sc-order { border: 1px solid #e5e7eb; border-left-width: 5px; border-radius: 10px; padding: 12px 14px; background: #fff; }
.sc-g-en_cours { border-left-color: #F4501E; }
.sc-g-terminee { border-left-color: #16a34a; }
.sc-g-annulee { border-left-color: #dc2626; background: #fffafa; }
.sc-order-head { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; align-items: center; }
.sc-order-id { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.sc-order-right { display: flex; gap: 10px; align-items: center; }
.sc-chip { background: #f3f4f6; border-radius: 999px; padding: 2px 10px; font-size: 12.5px; color: #374151; }
.sc-badge { border-radius: 999px; padding: 3px 12px; font-size: 13px; font-weight: 600; }
.sc-badge-en_cours { background: #fff1ec; color: #c2410c; }
.sc-badge-terminee { background: #dcfce7; color: #166534; }
.sc-badge-annulee { background: #fee2e2; color: #991b1b; }
.sc-total { font-size: 18px; }
.sc-total-ko { color: #b91c1c; }
.sc-lines { list-style: none; margin: 10px 0 0; padding: 0; display: grid; gap: 8px; }
.sc-line { border-top: 1px dashed #e5e7eb; padding-top: 8px; }
.sc-line:first-child { border-top: 0; padding-top: 0; }
.sc-line-del { opacity: .75; }
.sc-line-main { display: flex; justify-content: space-between; gap: 12px; }
.sc-line-price { white-space: nowrap; }
.sc-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; }
.sc-tag { background: #eef2ff; color: #3730a3; border-radius: 6px; padding: 2px 8px; font-size: 13px; }
.sc-tag-plus { background: #fef3c7; color: #92400e; }
.sc-note { margin: 4px 0 0; font-size: 13px; color: #4b5563; font-style: italic; overflow-wrap: anywhere; }
.sc-foot { display: flex; gap: 16px; margin-top: 8px; }
.sc-cancel { margin: 8px 0 0; background: #fee2e2; color: #7f1d1d; border-radius: 8px; padding: 8px 10px; font-size: 14px; overflow-wrap: anywhere; }
.sc-pager { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 16px; }
.sc-h4 { margin: 28px 0 8px; font-size: 17px; }
.sc-table-wrap { overflow-x: auto; }
.sc-table { width: 100%; border-collapse: collapse; font-size: 14.5px; }
.sc-table th, .sc-table td { padding: 8px 10px; border-bottom: 1px solid #e5e7eb; text-align: left; }
.sc-table .r { text-align: right; }
.sc-table tbody tr { cursor: pointer; }
.sc-table tbody tr:hover { background: #fafafa; }
.sc-row-on { background: #fff7ed; }
.sc-ko { color: #b91c1c; font-weight: 600; }

.sc-sections { display: flex; gap: 8px; margin-bottom: 14px; flex-wrap: wrap; }
.sc-btn-lock { font-weight: 600; }
.sc-lock { display: flex; justify-content: center; padding: 40px 16px 56px; }
.sc-lock-box { width: 100%; max-width: 340px; text-align: center; }
.sc-dots { display: flex; justify-content: center; gap: 10px; margin: 22px 0 8px; }
.sc-dot { width: 14px; height: 14px; border-radius: 50%; border: 2px solid #d1d5db; background: #fff; }
.sc-dot-on { background: #F4501E; border-color: #F4501E; }
.sc-dots-err .sc-dot { border-color: #dc2626; }
.sc-pin-err { color: #b91c1c; font-weight: 600; margin: 4px 0 0; min-height: 22px; }
.sc-pin-hint { min-height: 22px; }
.sc-pad { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-top: 14px; }
.sc-key { height: 64px; border-radius: 14px; border: 1px solid #d1d5db; background: #fff; font-size: 24px; font-weight: 600; cursor: pointer; }
.sc-key:active:not(:disabled) { background: #fff1ec; }
.sc-key:disabled { opacity: .5; cursor: not-allowed; }
.sc-key-aux { font-size: 22px; color: #4b5563; }
.sc-key-ok { background: #F4501E; border-color: #F4501E; color: #fff; }
.sc-jstate { border-radius: 10px; padding: 12px 14px; margin-bottom: 8px; }
.sc-jstate-ok { background: #f0fdf4; border: 1px solid #bbf7d0; }
.sc-jstate-ko { background: #fef2f2; border: 1px solid #fecaca; }
.sc-h4-first { margin-top: 4px; }
.sc-table tbody tr.sc-static { cursor: default; }
.sc-table tbody tr.sc-static:hover { background: transparent; }
</style>
