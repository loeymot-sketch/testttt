<template>
    <div class="col-12">
        <div class="db-card cf">
            <div class="db-card-header">
                <h3 class="db-card-title">Remarques des clients</h3>
                <p v-if="loaded" class="cf-muted" data-testid="cf-total">
                    {{ meta.total }} {{ meta.total > 1 ? "remarques reçues" : "remarque reçue" }} depuis le site.
                </p>
            </div>
            <div class="db-card-body">
                <p v-if="forbidden" class="cf-alert" role="alert" data-testid="cf-forbidden">
                    Les remarques des clients sont réservées au responsable (droit « Paramètres »).
                </p>
                <p v-else-if="loadError" class="cf-alert" role="alert" data-testid="cf-load-error">{{ loadError }}</p>
                <p v-else-if="!loaded" class="cf-muted" role="status">Chargement…</p>
                <p v-else-if="!items.length" class="cf-muted" data-testid="cf-empty">
                    Aucune remarque pour le moment. Elles apparaîtront ici dès qu'un client écrira depuis le site.
                </p>

                <ul v-if="loaded && items.length" class="cf-list" data-testid="cf-list">
                    <li v-for="f in items" :key="f.id" class="cf-item" :data-testid="`cf-item-${f.id}`">
                        <p class="cf-meta">
                            <b>{{ when(f.created_at) }}</b>
                            <span v-if="f.order_id"> · commande n° {{ f.order_id }}</span>
                            <span v-if="f.page"> · page « {{ f.page }} »</span>
                            <span v-if="f.has_account"> · client avec compte</span>
                        </p>
                        <!-- Texte du client : interpolation de TEXTE uniquement, jamais rendu comme du HTML. -->
                        <p class="cf-message">{{ f.message }}</p>
                        <p v-if="f.contact" class="cf-contact">Pour répondre : {{ f.contact }}</p>
                    </li>
                </ul>

                <div v-if="loaded && meta.last_page > 1" class="cf-pager">
                    <button type="button" class="db-btn-outline" :disabled="busy || meta.current_page <= 1" data-testid="cf-prev" @click="load(meta.current_page - 1)">Plus récentes</button>
                    <span class="cf-muted">Page {{ meta.current_page }} sur {{ meta.last_page }}</span>
                    <button type="button" class="db-btn-outline" :disabled="busy || meta.current_page >= meta.last_page" data-testid="cf-next" @click="load(meta.current_page + 1)">Plus anciennes</button>
                </div>
            </div>
        </div>
    </div>
</template>

<script>
/**
 * [REMARQUES CLIENTS 2026-11-22] Lecture seule des remarques laissées sur le site (« un problème, une suggestion »).
 * Le serveur décide de tout (droit `settings`, isolation par branche). Le texte d'un client est une DONNÉE : affiché
 * en texte, jamais injecté comme du HTML.
 */
import axios from "axios";

export default {
    name: "CustomerFeedbackComponent",
    data() {
        return {
            loaded: false, loadError: "", forbidden: false, busy: false,
            items: [],
            meta: { current_page: 1, last_page: 1, per_page: 30, total: 0 },
        };
    },
    mounted() { this.load(1); },
    methods: {
        async load(page) {
            this.busy = true;
            try {
                const res = await axios.get("admin/customer-feedback", { params: { page } });
                const body = (res && res.data) || {};
                this.items = Array.isArray(body.data) ? body.data : [];
                this.meta = { ...this.meta, ...(body.meta || {}) };
                this.loaded = true;
                this.loadError = "";
            } catch (e) {
                if (e && e.response && e.response.status === 403) this.forbidden = true;
                else this.loadError = "Les remarques sont indisponibles. Vérifiez la connexion puis rechargez la page.";
            } finally {
                this.busy = false;
            }
        },
        when(iso) {
            if (!iso) return "";
            try {
                return new Intl.DateTimeFormat("fr-FR", { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit", timeZone: "Europe/Paris" }).format(new Date(iso));
            } catch (_) { return ""; }
        },
    },
};
</script>

<style scoped>
.cf-muted { color: #6b7280; font-size: 14px; margin: 4px 0 0; }
.cf-alert { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; border-radius: 8px; padding: 12px 14px; }
.cf-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 12px; }
.cf-item { border: 1px solid #e5e7eb; border-radius: 10px; padding: 12px 14px; background: #fff; }
.cf-meta { font-size: 13px; color: #4b5563; margin: 0 0 6px; }
.cf-meta span { margin-left: 4px; }
.cf-message { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; color: #1a1a1a; font-size: 15px; line-height: 1.45; }
.cf-contact { margin: 8px 0 0; font-size: 14px; color: #1a1a1a; overflow-wrap: anywhere; }
.cf-pager { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 16px; }
</style>
