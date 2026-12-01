<?php

namespace App\Providers;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
            $this->mapWebRoutes();
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        // [AUDIT-P1] req/min per user (authenticated) or per IP (guest/kiosk) — config(app.api_throttle_per_minute).
        // Per-route stricter limits (order creation, login-lockout, etc.) still apply.
        // [GOAL-OPS-SWAP W3 2026-08-12] Budget PAR APPAREIL, plus par compte.
        //
        // DÉFAUT CORRIGÉ : la clé était `$request->user()?->id` seul, donc la
        // caisse, l'écran cuisine et l'écran client connectés sous le MÊME login
        // se partageaient UN SEUL budget. Mesuré : ouvrir la caisse coûte 29
        // requêtes ; au 4ᵉ écran le compte franchissait 120/min et le caissier
        // voyait « Trop de requêtes » — sans qu'aucun écran n'ait rien fait de mal.
        //
        // L'identité d'appareil est déjà de première classe ici : `X-Device-Id`
        // part sur CHAQUE requête (`resources/js/shared/axios-setup.js:90`) et
        // `DeviceTokenService::resolveDeviceId()` la valide déjà par liste blanche
        // stricte, avec repli déterministe pour les clients anciens.
        //
        // DEUX LIMITES, et la seconde n'est pas décorative : sans plafond global,
        // faire tourner l'en-tête `X-Device-Id` donnerait un débit ILLIMITÉ. La
        // limite par compte (tous appareils confondus) ferme ce vecteur tout en
        // laissant respirer les écrans légitimes.
        //
        // Anonymes : comportement INCHANGÉ, clé par IP. Un client sans compte ne
        // doit jamais pouvoir s'offrir un budget en inventant un identifiant.
        //
        // Banc : tests/Feature/Security/ApiRateLimitPerDeviceTest.php
        RateLimiter::for('api', function (Request $request) {
            $perMinute = max(1, (int) config('app.api_throttle_per_minute', 120));

            $user = $request->user();
            if (! $user) {
                return Limit::perMinute($perMinute)->by($request->ip());
            }

            $deviceId = app(\App\Services\Auth\DeviceTokenService::class)->resolveDeviceId($request);

            // Défaut = 5× le budget d'un écran : de quoi couvrir les écrans
            // simultanés d'un même exploitant, sans offrir un débit libre.
            $ceiling = max(
                $perMinute,
                (int) config('app.api_throttle_user_ceiling_per_minute', $perMinute * 5)
            );

            return [
                Limit::perMinute($perMinute)->by('u'.$user->id.'|d'.$deviceId),
                Limit::perMinute($ceiling)->by('u'.$user->id),
            ];
        });

        // [GOAL RUPTURE-CARNET 2026-07-15 / W6 heal P2] Anti-bruteforce PIN du
        // Carnet : couche par-IP (5/min) + plafond GLOBAL (15/min toutes IP
        // confondues) — le throttle IP seul est contournable en spoofant
        // X-Forwarded-For (TrustProxies '*'), le plafond global ferme ce vecteur
        // sur un PIN à 10^4-10^6 combinaisons.
        // Miroir de daily-book-pin. Le code de la roue ouvre des écrans qui DISTRIBUENT des lots :
        // même couche par-IP + même plafond global (qui ferme le vecteur X-Forwarded-For).
        RateLimiter::for('wheel-pin', function (Request $request) {
            return [
                Limit::perMinute(5)->by('wp-ip:'.$request->ip()),
                Limit::perMinute(15)->by('wp-global'),
            ];
        });

        RateLimiter::for('daily-book-pin', function (Request $request) {
            return [
                Limit::perMinute(5)->by('dbp-ip:'.$request->ip()),
                Limit::perMinute(15)->by('dbp-global'),
            ];
        });

        // [GOAL MEGA W-MOBILE 2026-07-22] Anti-bruteforce PIN du Stock mobile (/m).
        // Miroir de daily-book-pin : couche par-IP (5/min) + plafond GLOBAL (15/min
        // toutes IP confondues) — le PIN 4 chiffres exposé sur Internet est faible,
        // le plafond global ferme le vecteur X-Forwarded-For (TrustProxies '*').
        RateLimiter::for('mobile-stock-pin', function (Request $request) {
            return [
                Limit::perMinute(5)->by('msp-ip:'.$request->ip()),
                Limit::perMinute(15)->by('msp-global'),
            ];
        });

        // [SEC MISSION-31 2026-07-31] Anti-flood OTP/inscription. Le throttle par-IP (5/1) est contournable
        // via X-Forwarded-For (TrustProxies='*') → un attaquant envoie des SMS/e-mails OTP illimités (coût
        // Brevo + harcèlement d'une victime en fixant son phone/email). On GARDE le 5/min PAR-IDENTIFIANT
        // (phone|email, = ancien comportement) ET on AJOUTE un plafond GLOBAL (20/min toutes IP), miroir des
        // limiteurs PIN — c'est le plafond global qui FERME le vecteur de spoofing (le vrai correctif).
        RateLimiter::for('otp-send', function (Request $request) {
            $raw = $request->input('phone') ?: $request->input('email') ?: 'anon';
            $id = Str::lower(is_string($raw) ? $raw : 'anon');

            // [AUDIT ABUSIF 2026-11-06 · W3-P1-3] UN client vidait le seau global (105 requêtes en 2,3 s) : plus personne ne
            // recevait de code de connexion (429 pour tous). Un seau PAR ADRESSE IP l'arrête avant le global — l'adresse n'est
            // plus usurpable depuis W7-D (TrustProxies ne croit que nginx local) ; 30/min reste large pour une adresse
            // partagée (opérateur mobile). Le plafond global, relevé à 300/min, ne sert plus qu'à freiner une attaque répartie.
            // [AUDIT ABUSIF tour 2] IPv6 : un abonné dispose d'un /64 entier ; 11 adresses du même /64 vidaient le global en
            // 1,2 s. Le seau « par adresse » compte donc l'IPv6 par /64 (l'IPv4 telle quelle). Le global, relevé à 1200/min,
            // n'est plus qu'une alarme contre une attaque très répartie (le seau par e-mail empêche déjà le harcèlement).
            $ip = (string) $request->ip();
            $cleIp = str_contains($ip, ':') && ($bin = @inet_pton($ip)) !== false
                ? bin2hex(substr($bin, 0, 8)).'::/64'
                : $ip;
            $limits = [
                Limit::perMinute(5)->by('otp-id:'.$id),
                Limit::perMinute(30)->by('otp-ip:'.$cleIp),
                Limit::perMinute(1200)->by('otp-send-global'),
            ];

            // [P1-2 SÉCU 2026-08-04] Plafond DÉDIÉ PAR EMAIL. Le seau par-identifiant ci-dessus
            // retombe TOUJOURS sur le téléphone (phone ?: email, les deux requis) → un attaquant
            // qui FIXE l'email d'une victime et FAIT TOURNER le numéro spammait sa boîte (chaque
            // numéro = nouveau seau, ~1200/h sous le global). On plafonne l'EMAIL cible à 5/min
            // indépendamment du numéro → le bombing par rotation est fermé.
            $email = $request->input('email');
            if (is_string($email) && $email !== '') {
                $limits[] = Limit::perMinute(5)->by('otp-email:'.Str::lower($email));
            }

            return $limits;
        });

        // [AUDIT SÉCURITÉ 2026-09-29 · P1] `forgot-password` était en `throttle:3,60` nu
        // (clé domaine|IP, rotatable). Or chaque appel SUPPRIME le code de réinitialisation
        // en attente : en boucle sur l'adresse du propriétaire, un anonyme (a) inonde sa
        // boîte et (b) l'empêche définitivement de terminer une réinitialisation — le seul
        // chemin de récupération, pendant le service. Seau par ADRESSE (la primitive
        // « effacer le code de la victime » disparaît) + couche globale sans clé IP.
        RateLimiter::for('forgot-password', function (Request $request) {
            $email = $request->input('email');
            $id = is_string($email) && $email !== '' ? Str::lower(trim($email)) : 'anon';
            $tropDeTentatives = function () {
                return response()->json([
                    'message' => 'Trop de demandes. Patiente une heure avant de redemander un code.',
                    'retry_after' => 3600,
                ], 429);
            };

            return [
                Limit::perMinutes(60, 3)->by('pwreset-email:'.$id)->response($tropDeTentatives),
                Limit::perMinute(10)->by('pwreset-global')->response($tropDeTentatives),
            ];
        });

        RateLimiter::for('kiosk-orders', function (Request $request) {
            $userKey = $request->user()?->id ?? 'guest';

            return Limit::perMinute(
                (int) config('kiosk.order_rate_limit', 5)
            )->by(sprintf('kiosk:%s|%s', $userKey, $request->ip()))->response(function () {
                return response()->json([
                    'message' => 'Trop de commandes. Veuillez patienter.',
                    'retry_after' => 60,
                ], 429);
            });
        });

        // [RATE-FIX 2026-07-10] /frontend/order/quote a SON PROPRE bucket. Avant, il partageait
        // celui de /frontend/order (kiosk-orders) : composer une commande déclenche plusieurs
        // quotes (aperçu tarif / gate panier) qui vidaient le budget de commandes → 2 commandes
        // d'affilée = « Trop de requêtes » (429). Le quote est un calcul de prix en lecture seule,
        // donc limite généreuse (défaut 120/min).
        RateLimiter::for('kiosk-quote', function (Request $request) {
            $userKey = $request->user()?->id ?? 'guest';

            return Limit::perMinute(
                (int) config('kiosk.quote_rate_limit', 120)
            )->by(sprintf('kioskq:%s|%s', $userKey, $request->ip()));
        });

        // [LIVRAISON · supervision E2E 2026-10-21] Routes publiques de livraison : un seau PAR ROUTE et par IP.
        // Avec `throttle:20,1` nu, Laravel signe la requête par (domaine|IP) SANS la route : tous les `throttle:N,M`
        // invités d'une même IP partagent UN compteur. Constaté : 21 appels à /status (limite 60) faisaient répondre
        // 429 au devis (limite 20) sans aucun devis demandé. Un limiteur nommé préfixe sa clé par son nom.
        // [ANTI-429 2026-10-28] plafonds par IP relevés (IP partagée : Wi-Fi du restaurant, CGNAT 5G) — jamais un client bloqué.
        foreach (['status' => 1200, 'suggest' => 600, 'quote' => 300, 'waves' => 1200] as $route => $parMinute) {
            RateLimiter::for('delivery-' . $route, function (Request $request) use ($parMinute) {
                return Limit::perMinute($parMinute)->by((string) $request->ip());
            });
        }

        // Même défaut côté caisse (F-ADV-4) : `throttle:30,1` nus partagent UN compteur par utilisateur. 30 suggestions
        // d'adresse suffisaient à faire répondre 429 à « adresse » et « bascule » sans qu'elles aient été appelées.
        // Un seau par route et par utilisateur (repli IP si la session est perdue), mêmes plafonds qu'avant.
        foreach (['toggle' => 30, 'suggest' => 600, 'quote' => 300, 'address' => 30, 'uber-quote' => 60, 'uber-act' => 30, 'cash' => 240, 'cash-act' => 60, 'access' => 30] as $route => $parMinute) {
            RateLimiter::for('pos-delivery-' . $route, function (Request $request) use ($parMinute) {
                return Limit::perMinute($parMinute)->by((string) ($request->user()?->id ?? $request->ip()));
            });
        }

        // [UBER-DIRECT 2026-10-22] Webhook public : un seau à lui, par IP (Uber appelle depuis quelques adresses).
        RateLimiter::for('uber-direct-webhook', fn (Request $request) => Limit::perMinute(120)->by('uber-direct-webhook|'.$request->ip()));

        RateLimiter::for('kiosk-menu', function (Request $request) {
            // [ANTI-429 2026-10-28] 300 → 1200/min par appareil : catalogue en lecture seule.
            return Limit::perMinute(1200)->by($this->throttleKeyParAppareil($request));
        });

        // Assistant téléphonique : le gateway HMAC a son propre seau anonyme,
        // tandis que le polling caisse est isolé par appareil authentifié.
        RateLimiter::for('voice-order-gateway', function (Request $request) {
            $gateway = trim((string) $request->header('X-Voice-Gateway-Id', 'unknown'));

            return [
                Limit::perMinute(300)->by('voice-gateway:'.$gateway.'|'.$request->ip()),
                Limit::perMinute(600)->by('voice-gateway-global'),
            ];
        });

        RateLimiter::for('voice-order-admin', function (Request $request) {
            return Limit::perMinute(180)->by('voice-admin:'.$this->throttleKeyParAppareil($request));
        });

        // [Wave Y RATE-LIMIT 2026-05-21] env-configurable admin-mutation ceiling.
        // Default 60/min (doubled from prior hardcoded 30/min) — still tight
        // enough for brute-force protection against admin-CRUD abuse but
        // generous enough that owner manual-test bursts (rapid Livré clicks
        // on online-order list, Cancel chains, etc.) don't burn the bucket.
        // Local dev raises via ADMIN_MUTATION_RATE_LIMIT=1000 in `.env` for
        // parity with POS/KDS knobs. NF525 chain unaffected — controllers
        // own the audit chain insert inside their own DB transaction.
        //
        // [GOAL Phase F.1 2026-05-23] Config lookup MOVED INSIDE the closure
        // so test-suite Config::set overrides take effect (Wave Y captured the
        // value at boot via `use ($adminMutationCap)`, freezing the limiter to
        // whatever ADMIN_MUTATION_RATE_LIMIT was set when the provider booted —
        // making test_admin_mutation_rate_limit_returns_429 silently break
        // once .env raised the local-dev ceiling). Per-request config() is the
        // canonical Laravel pattern for env-driven limiters.
        RateLimiter::for('admin-mutation', function (Request $request) {
            $adminMutationCap = max(1, (int) config('app.admin_mutation_rate_limit', 60));
            if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
                // [ANTI-429 2026-10-28] lectures : 300 → 1200/min par appareil (un écran qui change de page enchaîne
                //   plusieurs dizaines de lectures ; aucune n'écrit, rien à protéger à ce prix).
                return Limit::perMinute(1200)->by($this->throttleKeyParAppareil($request));
            }

            // POS = high-frequency cashier ops (SSOT preview / encaissement / payment / split / tip).
            // Admin-mutation 30/min CRUD bucket caused 429 "Too Many Attempts" on entire POS payment
            // flow when applied via nested route group. Whole pos/* namespace lifted to 120/min.
            // iter15-BUG-RATE-LIMIT 2026-05-10
            //
            // [Wave P R2 POS 2026-05-20] Pattern `api/admin/pos/*` only matches
            // paths WITH a trailing segment (e.g. `/pos/quote`). The bare
            // POST `/api/admin/pos` (PosController@store — the order create
            // endpoint) was falling through to the 30/min CRUD ceiling,
            // triggering "Trop de requêtes" on legitimate single-click confirms
            // during back-to-back cashier flows. Add `api/admin/pos` to the
            // lift so the endpoint itself benefits from the 120/min ceiling
            // (its own throttle:pos-order-create is the SSOT — env-knob 120/min
            // default, raised to 1000/min in local dev via O5). The stacked
            // admin-mutation ceiling here is the safety net against accidental
            // burst, not the primary cap.

            /*
             * [AUDIT-SUPERVISEUR 2026-08-25 - ronde 3] UN FILET PLUS SERRE QUE CE QU'IL PROTEGE
             * N'EST PAS UN FILET : C'EST LE PLAFOND.
             *
             * Les trois branches ci-dessous se decrivent elles-memes comme « the safety net
             * against accidental burst, not the primary cap ». Elles rendaient pourtant un 120
             * ECRIT EN DUR, insensible a toute configuration — pendant que les plafonds
             * primaires qu'elles sont censees doubler (`pos-order-create`, `pos-order-update`,
             * `kds-bump`) sont, eux, reglables et montes a 1000/min sur ce poste.
             *
             * Resultat : l'exploitant regle `ADMIN_MUTATION_RATE_LIMIT=1000`, croit avoir
             * desserre la caisse, et la caisse reste a 120/min par appareil. C'est ce qui a
             * produit les deux 429 mesures sur l'afficheur client pendant les captures — et
             * c'est de la meme famille que la plainte de production du 2026-08-13
             * (« beaucoup d'erreur trop de request »).
             *
             * 120/min par appareil est atteignable en coup de feu : un article par seconde
             * emet deja le calcul du prix ET la poussee vers l'afficheur, soit 120/min a deux
             * requetes, avant meme les sondages d'impression (24/min) et le suivi (12/min).
             *
             * On garde 120 comme PLANCHER — la valeur livree, donc aucun changement de
             * comportement par defaut — et on laisse le filet remonter avec le reglage qu'il
             * double. Il reste un plafond dans tous les cas.
             */
            if ($request->is('api/admin/pos/*') || $request->is('api/admin/pos')) {
                return Limit::perMinute(max(120, $adminMutationCap))->by($this->throttleKeyParAppareil($request));
            }

            // [Wave R-1 P-OWNER 2026-05-20] KDS chef bump CTA hits
            // `/api/admin/kds-order/change-status/{order}` rapidly when multiple
            // orders sit in the queue (chef chains 3-4 orders in parallel per
            // owner's fast-food multi-chef workflow). Default 30/min CRUD
            // ceiling triggered "Trop de demandes, réessayer dans 30s" after
            // a handful of clicks. Lift KDS change-status namespace to
            // env-configurable 120/min (matches POS lift ceiling). The
            // dedicated `kds-bump` limiter below is the primary cap;
            // admin-mutation here is the safety net against accidental burst.
            if ($request->is('api/admin/kds-order/change-status/*')) {
                return Limit::perMinute(max(120, $adminMutationCap))->by($this->throttleKeyParAppareil($request));
            }

            // [Wave Y RATE-LIMIT 2026-05-21] Owner-facing rapid CTA family —
            // `online-order/change-status` (Livré on online orders list) and
            // `table-order/change-status` (table service status flips) are
            // owner-tested at burst rates (2-3 clicks/sec). The dedicated
            // `idempotency` middleware on these routes prevents duplicate
            // state transitions; throttle here is the safety net against
            // accidental burst, not the primary cap. Lifted to 120/min
            // (matches POS/KDS lift ceiling). NF525 chain unaffected (audit
            // chain insert is inside controller TX, not in the throttle).
            if ($request->is('api/admin/online-order/change-status/*')
                || $request->is('api/admin/table-order/change-status/*')) {
                return Limit::perMinute(max(120, $adminMutationCap))->by($this->throttleKeyParAppareil($request));
            }

            return Limit::perMinute($adminMutationCap)->by($this->throttleKeyParAppareil($request));
        });

        // [Wave O O-5 P-OWNER-5 2026-05-20] env-configurable ceilings
        // (config/pos.php → POS_RATE_LIMIT_*). Defaults match the prior
        // hard-coded values so production behaviour is unchanged; local
        // dev raises the ceiling in `.env` to absorb owner manual-test
        // bursts (repeated TPE retries while wiring simulation fixes
        // burned the 60/min order-create bucket → blanket 429).
        RateLimiter::for('pos-quote', function (Request $request) {
            $perMinute = max(1, (int) config('pos.rate_limit.quote', 120));
            return Limit::perMinute($perMinute)->by($this->throttleKeyParAppareil($request));
        });

        RateLimiter::for('pos-order-create', function (Request $request) {
            $perMinute = max(1, (int) config('pos.rate_limit.order_create', 60));
            return Limit::perMinute($perMinute)->by($this->throttleKeyParAppareil($request));
        });

        RateLimiter::for('pos-order-update', function (Request $request) {
            $perMinute = max(1, (int) config('pos.rate_limit.order_update', 120));
            return Limit::perMinute($perMinute)->by($this->throttleKeyParAppareil($request));
        });

        // [2026-08-10] Recherche d'un client au comptoir : la route dit si un numéro possède un
        // compte, c'est donc un ORACLE d'énumération. Le personnel authentifié en a besoin plusieurs
        // fois par service (un client se trompe de numéro, un autre hésite entre deux), mais pas
        // trente fois par minute — au-delà, ce n'est plus un comptoir, c'est un balayage. Compté par
        // caissier, pas par adresse : plusieurs postes derrière la même connexion ne doivent pas se
        // bloquer entre eux.
        /*
         * [429 EN SERVICE 2026-08-13 · owner « beaucoup d'erreur trop de request »] Le sondage
         * des files d'impression.
         *
         * CE QUI SE PASSAIT
         * -----------------
         * Deux files d'impression (ticket promo et ticket cuisine) demandent leur travail toutes
         * les 5 s, soit 12 POST/min CHACUNE, et elles tournent sur TOUS les écrans d'administration
         * ouverts — le PC caisse en garde souvent plusieurs. Ces POST tombaient dans le seau
         * `admin-mutation`, plafonné à 60/min et dimensionné pour du CRUD administrateur.
         *
         * Deux onglets ouverts = 48 POST/min de sondage PUR ; trois = 72/min. Le plafond était donc
         * vidé AVANT qu'un caissier ne fasse quoi que ce soit, et le 429 tombait sur la requête
         * suivante — en pratique sur le ticket promo, le plus fréquent. Mesuré en production :
         * 1130 refus sur `promo-flyer/pending`. L'exploitant l'a vécu comme « trop de requêtes,
         * réessayez plus tard » pendant le service.
         *
         * POURQUOI UN SEAU À PART PLUTÔT QU'UN PLAFOND PLUS HAUT
         * ------------------------------------------------------
         * Monter `admin-mutation` aurait desserré la protection anti-force-brute de TOUT le CRUD
         * administrateur pour un problème qui ne vient pas de lui. Ces routes ne sont pas des
         * mutations : ce sont des demandes de travail idempotentes, faites par du personnel
         * authentifié et autorisé, dont le rythme est FIXE et connu (une toutes les 5 s par
         * écran). Elles méritent leur propre mesure, calée sur ce rythme.
         *
         * 240/min = 20 écrans d'administration ouverts simultanément sur le même compte. Très
         * au-delà de tout usage réel, et toujours un plafond : une boucle emballée reste bornée.
         */
        RateLimiter::for('print-queue-poll', function (Request $request) {
            $perMinute = max(1, (int) config('pos.rate_limit.print_queue_poll', 240));

            return Limit::perMinute($perMinute)->by($this->throttleKeyParAppareil($request));
        });

        /*
         * [AUDIT-SUPERVISEUR 2026-08-25 · ronde 3] L'AFFICHEUR CLIENT, MEME CAUSE QUE CI-DESSUS.
         *
         * CE QUI A ETE MESURE
         * -------------------
         * Sur la campagne de captures de la caisse : 2 reponses 429 sur
         * `POST /api/admin/pos/customer-display`, seules requetes en echec de tout le jeu.
         *
         * POURQUOI
         * --------
         * Cette route tombait dans le seau `api/admin/pos/*` (120/min), PARTAGE avec toutes
         * les mutations de la caisse. Or chaque changement de panier emet DEUX requetes : le
         * calcul du prix cote serveur, et cette poussee vers l'afficheur. A un article par
         * seconde — un coup de feu ordinaire — les deux ensemble atteignent le plafond.
         *
         * POURQUOI CA COMPTE MALGRE LE « best-effort »
         * --------------------------------------------
         * L'echec est avale en silence par `.catch(() => {})`, donc le caissier ne voit rien
         * et la trace fiscale est intacte. Mais l'afficheur, LUI, reste sur le montant
         * precedent : le client lit un total qui n'est pas le sien. Si c'est la DERNIERE
         * poussee de la vente qui est refusee, l'ecart tient jusqu'au prochain changement de
         * panier — c'est-a-dire pendant le paiement.
         *
         * POURQUOI UN SEAU A PART PLUTOT QU'UN PLAFOND PLUS HAUT
         * ------------------------------------------------------
         * Le meme raisonnement qu'au 2026-08-13, et pour les memes raisons : ce n'est pas une
         * mutation. Aucune ecriture en base, rien de fiscal, idempotente (le dernier gagne),
         * a cadence FIXE et connue — l'emission est freinee a 350 ms cote caisse, soit 171/min
         * au grand maximum theorique pour un ecran. Monter `api/admin/pos/*` desserrerait la
         * protection de l'encaissement et du paiement pour un probleme qui ne vient pas d'eux.
         *
         * 240/min couvre le maximum theorique d'un ecran avec de la marge, et reste un
         * plafond : une boucle emballee demeure bornee.
         */
        RateLimiter::for('customer-display', function (Request $request) {
            $perMinute = max(1, (int) config('pos.rate_limit.customer_display', 240));

            return Limit::perMinute($perMinute)->by($this->throttleKeyParAppareil($request));
        });

        RateLimiter::for('pos-loyalty-lookup', function (Request $request) {
            $perMinute = max(1, (int) config('pos.rate_limit.loyalty_lookup', 30));

            return Limit::perMinute($perMinute)->by($this->throttleKeyParAppareil($request));
        });

        // [GOAL Phase F.1 2026-05-23] Menu availability toggle dedicated limiter.
        // The original hardcoded `throttle:60,1` at routes/api.php:256 tripped
        // empirically at call #60 with retry_after=25s when a manager bulk-86'd
        // items from StockRuptureDashboard during morning rush (9 POSTs in 1.4s
        // already known to trigger 429 per A-005/A-006/A-013 comment 2026-05-21).
        // Owner pain verbatim: "Trop de requêtes — patientez 30s/60s" after
        // validating N orders. Sibling-group structure (not nested) preserved
        // to avoid stacking; bucket name now matches a named limiter so the
        // ceiling is env-configurable. Prod default 60/min (matches prior
        // hardcoded ceiling for backwards compatibility); local dev raises via
        // MENU_AVAILABILITY_RATE_LIMIT=1000 in .env.
        RateLimiter::for('menu-availability', function (Request $request) {
            $perMinute = max(1, (int) config('app.menu_availability_rate_limit', 60));
            return Limit::perMinute($perMinute)->by($this->throttleKeyParAppareil($request));
        });

        // [Wave R-1 P-OWNER 2026-05-20] KDS chef bump CTA dedicated limiter.
        // Owner mandate: in a fast-food kitchen multiple chefs bump 3-4 orders
        // chained back-to-back. Default admin-mutation 30/min triggered 429
        // toast persistently after rapid clicks. Env-configurable ceiling so
        // local dev can absorb owner manual-test bursts (raise via
        // KDS_RATE_LIMIT_BUMP=1000 in `.env`). Prod default 120/min — generous
        // for any realistic fast-food kitchen pace while still capping abuse.
        RateLimiter::for('kds-bump', function (Request $request) {
            $perMinute = max(1, (int) config('kds.rate_limit_bump', 120));
            return Limit::perMinute($perMinute)->by($this->throttleKeyParAppareil($request));
        });

        // [iter15-mega-fix D-001 2026-05-10] Kiosk-machine login uses a dedicated
        // limiter instead of the human-oriented `login-lockout` (10 attempts /
        // 10 min). KioskLoginComponent.vue retries up to 10× with backoff on
        // failure → a single misconfigured credential or a back-to-back test
        // run was burning the human-budget and triggering 429 "Too Many
        // Attempts" on the legitimate borne. The kiosk username is a hardware
        // credential, not a brute-force target; keying by `kiosk:<username>|<ip>`
        // and allowing 30/min preserves anti-abuse guardrails (still blocks
        // password-spray) while absorbing legitimate machine-retry behaviour
        // and CI test rerun cadence. Uses `username` field (not `email`).
        RateLimiter::for('kiosk-login', function (Request $request) {
            $username = $request->input('username');
            $rawIdentifier = is_string($username) && $username !== '' ? $username : 'anon';
            $identifier = Str::lower(trim($rawIdentifier));
            $key = 'kiosk:'.$identifier.'|'.$request->ip();
            $maxAttempts = max(1, (int) config('kiosk.login_rate_limit', 30));
            $tropDeTentatives = function () {
                return response()->json([
                    'message' => 'Too many kiosk login attempts. Please try again shortly.',
                    'retry_after' => 60,
                ], 429);
            };

            // [AUDIT SÉCURITÉ 2026-09-29 · P1] Seul limiteur d'identifiants du fichier SANS
            // couche globale. Avec TrustProxies `$proxies = '*'`, `$request->ip()` est fourni
            // par l'attaquant (X-Forwarded-For) : un seau NEUF à chaque requête, les 30/min
            // ne se déclenchent jamais → force brute non bornée sur le mot de passe machine
            // (défaut connu `kiosk123`), et chaque essai coûte un bcrypt-12 à la caisse.
            // Même remède que login-lockout / otp-send / wheel-pin : une couche sans clé IP.
            return [
                Limit::perMinute($maxAttempts)->by($key)->response($tropDeTentatives),
                Limit::perMinute(60)->by('kiosk-login-global')->response($tropDeTentatives),
            ];
        });

        // [Sprint H5-B Z4-P2-05 2026-05-17] Public OSS endpoints
        // (/api/frontend/oss-order, /api/frontend/oss-order/popular-items)
        // are unauthenticated by design — they feed the customer-wall TV
        // in the restaurant lobby and must work without a session.
        //
        // Because they accept `?branch_id=N`, an attacker can probe the
        // existence of branches AND measure throughput / catalog size by
        // sweeping branch_ids. We mitigate by IP-keying a hard ceiling
        // (60 req/min/IP across BOTH endpoints — a single TV polls every
        // ~5-10s, ~12 req/min, so a fleet of 5 walls behind one NAT still
        // fits with headroom). Anything beyond is either a misconfigured
        // poll or an enumeration sweep.
        //
        // Logging of >10 distinct branch_id values from the same IP within
        // 5 min is deferred to V1.0.2 (see plans/v1-0-2 backlog).
        RateLimiter::for('oss-public', function (Request $request) {
            return Limit::perMinute(1200)->by($request->ip())->response(function () {
                return response()->json([
                    'message' => 'OSS rate limit exceeded.',
                    'retry_after' => 60,
                ], 429);
            });
        });

        RateLimiter::for('login-lockout', function (Request $request) {
            // [W8.B REM B3] Fuzz protection : si client malveillant envoie email[]=foo,
            // is_string() empêche TypeError sur cast (string) array.
            $email    = $request->input('email');
            $username = $request->input('username');
            $rawIdentifier = is_string($email) && $email !== ''
                ? $email
                : (is_string($username) && $username !== '' ? $username : 'anon');
            $identifier = Str::lower($rawIdentifier);
            $key = $identifier.'|'.$request->ip();
            $maxAttempts = max(1, (int) config('auth.login_lockout.max_attempts', 10));
            $decayMinutes = max(1, (int) config('auth.login_lockout.decay_minutes', 10));

            // [ONB-11 2026-08-28] Le message etait en anglais, et surtout il ne DISAIT
            // pas le delai — `retry_after` etait calcule juste en dessous et jamais
            // montre. Un commercant qui se trompe de mot de passe dix fois au comptoir
            // un vendredi soir lisait « Too many login attempts. Please try again
            // later. » sans savoir s'il devait attendre une minute ou rappeler
            // quelqu'un. On traduit, et on donne la minute.
            $tooMany = function () use ($decayMinutes) {
                return response()->json([
                    'message' => trans('auth.trop_de_tentatives', ['minutes' => $decayMinutes]),
                    'retry_after' => $decayMinutes * 60,
                ], 429);
            };

            // [SEC MISSION-31 2026-07-31] Plafond GLOBAL (toutes IP confondues) EN PLUS du par-(email|IP).
            // TrustProxies='*' rend le limiteur par-IP contournable via X-Forwarded-For (rotation = bucket
            // neuf à chaque requête) → brute-force login ILLIMITÉ sur un compte connu. Miroir exact du
            // pattern déjà appliqué aux PIN Carnet/Stock (daily-book-pin/mobile-stock-pin) : le plafond
            // global ferme le vecteur de spoofing. 30/min = large pour l'usage humain légitime (mono-resto,
            // quelques logins/h), borne le brute-force distribué.
            return [
                Limit::perMinutes($decayMinutes, $maxAttempts)->by($key)->response($tooMany),
                // [AUDIT SÉCURITÉ 2026-09-29 · P1] Le seau « par compte » était clé
                // `<email>|<IP>` : une rotation de X-Forwarded-For le contournait, et il ne
                // restait que le global (30/min = 1 800 essais/h sur un compte NOMMÉ). Ce seau
                // par identifiant SEUL survit à la rotation d'IP — même motif que `otp-id:`.
                Limit::perMinutes($decayMinutes, $maxAttempts)->by('login-id:'.$identifier)->response($tooMany),
                Limit::perMinute(120)->by('login-global')->response($tooMany),
            ];
        });

        // [LIVRAISON QR 2026-11-01] Remise par QR : une connexion dédiée (e-mail + mot de passe) et deux routes à jeton court.
        // Chacune a SON limiteur nommé (docs/LIVRAISON.md §3quinquies : jamais un `throttle:N,M` nu). La connexion est calquée sur
        // `login-lockout` : seau par (compte|IP), seau par compte SEUL (survit à la rotation d'IP), plafond global.
        RateLimiter::for('delivery-handover-login', function (Request $request) {
            $email = $request->input('email');
            // La base compare sans accent : 'jeán@' et 'jean@' = même compte = même seau.
            $identifier = trim(Str::lower(Str::ascii(is_string($email) && $email !== '' ? $email : 'anon')));
            $maxAttempts = max(1, (int) config('auth.login_lockout.max_attempts', 10));
            $decayMinutes = max(1, (int) config('auth.login_lockout.decay_minutes', 10));
            $tooMany = function () use ($decayMinutes) {
                return response()->json([
                    'message' => trans('auth.trop_de_tentatives', ['minutes' => $decayMinutes]),
                    'retry_after' => $decayMinutes * 60,
                ], 429);
            };

            return [
                Limit::perMinutes($decayMinutes, $maxAttempts)->by('dhl:'.$identifier.'|'.$request->ip())->response($tooMany),
                Limit::perMinutes($decayMinutes, $maxAttempts)->by('dhl-id:'.$identifier)->response($tooMany),
                Limit::perMinute(120)->by('dhl-global')->response($tooMany),
            ];
        });
        // [LIVREUR CAISSE 2026-11-02] « Ma caisse » : un limiteur nommé par route, par livreur (jamais un `throttle:N,M` nu).
        foreach (['delivery-run-cash' => 120, 'delivery-run-cash-close' => 20] as $name => $perMinute) {
            RateLimiter::for($name, function (Request $request) use ($name, $perMinute) {
                $who = $request->user()?->getAuthIdentifier();

                return Limit::perMinute($perMinute)->by($name.':'.($who ?: 'ip:'.$request->ip()))->response(function () {
                    return response()->json(['message' => 'Trop de tentatives. Patientez une minute.', 'retry_after' => 60], 429);
                });
            });
        }
        // [ACCÈS LIVREUR 2026-12-01] Un code à 192 bits ne se devine pas ; le plafond par IP et le plafond global ne sont là que contre le bruit.
        RateLimiter::for('delivery-access-redeem', function (Request $request) {
            $tooMany = fn () => response()->json(['status' => false, 'message' => 'Trop de tentatives. Patientez une minute.', 'retry_after' => 60], 429);

            return [
                Limit::perMinute(20)->by('dar:'.$request->ip())->response($tooMany),
                Limit::perMinute(120)->by('dar-global')->response($tooMany),
            ];
        });
        foreach (['delivery-handover-resolve' => 30, 'delivery-handover-confirm' => 20] as $name => $perMinute) {
            RateLimiter::for($name, function (Request $request) use ($name, $perMinute) {
                $who = $request->user()?->getAuthIdentifier();

                return Limit::perMinute($perMinute)->by($name.':'.($who ?: 'ip:'.$request->ip()))->response(function () {
                    return response()->json(['message' => 'Trop de tentatives. Patientez une minute.', 'retry_after' => 60], 429);
                });
            });
        }
    }

    protected function mapWebRoutes()
    {
        if (file_exists(storage_path('installed'))) {

            try {
                $files = scandir(__DIR__ . '/../Http/PaymentGateways/Routes');
                if (count($files) > 2) {
                    foreach ($files as $file) {
                        if ($file != '.' && $file != '..') {
                            Route::middleware('web')
                                ->group(__DIR__ . "/../Http/PaymentGateways/Routes/{$file}");
                        }
                    }
                }
            } catch (Exception $e) {
                Log::info($e->getMessage());
            }
        }
    }

    /**
     * [GOAL-OPS-SWAP W4 2026-08-13] DÉFINITION UNIQUE de la clé de comptage.
     *
     * LE DÉFAUT CORRIGÉ : treize compteurs répétaient
     * `by($request->user()?->id ?: $request->ip())`. Un compte, une clé — donc
     * la caisse, l'écran cuisine, l'écran client et les ponts d'impression
     * connectés sous le MÊME login se partageaient chaque budget. Relevé en
     * production : `pos-order-create` = 60/min PARTAGÉS, soit l'encaissement
     * lui-même ; `pos-loyalty-lookup` = 30/min partagés.
     *
     * Le caissier voyait « Trop de requêtes » sans que personne n'ait rien fait
     * de mal — et le message s'affiche sur N'IMPORTE QUEL 429, pas seulement
     * celui de `throttle:api`. Corriger un seul compteur ne suffisait donc pas.
     *
     * UNE seule définition, parce que treize copies de la même règle, c'est
     * treize occasions d'en oublier une à la prochaine correction.
     *
     * L'identité d'appareil n'est pas inventée ici : `X-Device-Id` part sur
     * CHAQUE requête (`resources/js/shared/axios-setup.js:90`) et
     * `DeviceTokenService::resolveDeviceId()` la valide déjà par liste blanche
     * stricte, avec repli déterministe pour les clients anciens.
     *
     * ANONYMES : clé par IP, strictement inchangée. Un client sans compte ne
     * doit jamais s'offrir un budget neuf en inventant un en-tête.
     *
     * PAS DE PLAFOND GLOBAL ICI : `throttle:api` s'applique à TOUTES les routes
     * `/api/*` et porte déjà 600/min par compte tous appareils confondus. C'est
     * lui qui borne la rotation d'identifiant, quel que soit le compteur
     * spécifique traversé ensuite.
     *
     * ⛔ NE PAS l'employer sur les compteurs anti-bruteforce de PIN
     * (`wheel-pin`, `daily-book-pin`, `mobile-stock-pin`) : là, un budget neuf
     * par appareil offrirait un code à deviner à volonté. Ils restent par IP.
     * Garde : tests/Feature/Security/ThrottleKeysArePerDeviceTest.php
     */
    private function throttleKeyParAppareil(Request $request): string
    {
        $user = $request->user();
        if (! $user) {
            return (string) $request->ip();
        }

        $deviceId = app(\App\Services\Auth\DeviceTokenService::class)->resolveDeviceId($request);

        return 'u'.$user->id.'|d'.$deviceId;
    }

}
