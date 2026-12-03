<?php

namespace App\Services\Hardware;

use App\Contracts\BroadcastableOrder;
use App\Services\Receipt\ReceiptDataService;

/**
 * [PRINT-SAGA 2026-06-24] Renders an Order into a raw ESC/POS byte stream for a
 * thermal receipt printer (e.g. the counter SAGA, USB on the caisse PC).
 *
 * Reads the SAME source of truth as the on-screen receipt:
 *   - line items + composition from order_items.composition_snapshot (NF525 SSOT),
 *   - NF525 header (fiscal seq / SIRET / TVA intra / legal footer / operator) via
 *     {@see ReceiptDataService} so the printed ticket cannot drift from the API/HTML one.
 *
 * ENCODING CONTRACT: the EscPosCommandBuilder text methods (lineKV/textLine/...)
 * do UTF-8-safe layout (mb_strlen / mb_strimwidth / preg `/u`). So we assemble the
 * WHOLE ticket in UTF-8 and transcode to the printer code page (CP858) ONCE at the
 * end — never per-string, which would feed invalid-UTF-8 bytes back into the
 * `/u` sanitizer and silently DROP accented labels (« Viande supplémentaire »).
 *
 * Money is formatted FR ("7,90 EUR").
 */
final class OrderReceiptEscPosRenderer
{
    public function __construct(
        private readonly ReceiptDataService $receiptData = new ReceiptDataService,
        private readonly KitchenTicketSymbolicFormatter $symbolic = new KitchenTicketSymbolicFormatter,
        private readonly \App\Services\Kitchen\MeatPortionCalculator $portions = new \App\Services\Kitchen\MeatPortionCalculator,
        // [T-KDS-MENU-DOUBLON 2026-08-19 · GOAL owner] Replie les lignes de formule
        // déjà décrites sous leur produit parent. Jumeau strict de
        // resources/js/helpers/kdsBundledAddons.js (écran cuisine).
        private readonly KitchenBundledAddonCollapser $bundledAddons = new KitchenBundledAddonCollapser,
    ) {}

    /**
     * [BORNE-EURO 2026-07-09] Suffixe monétaire du ticket, fixé au début de chaque rendu
     * client. Défaut « €» (symbole, CP858 — SAGA caisse). La BORNE (SK1-31, codepage
     * imprévisible) peut demander « EUR» en texte via opts['euro_as_text'] pour ne JAMAIS
     * imprimer « ⌐ » quand aucune page de code € fiable n'est configurée.
     */
    private string $moneySuffix = ' €';

    /** Client (fiscal) ticket — prices, totals, TVA, payment, NF525 footer. */
    public function renderClientTicket(BroadcastableOrder $order, array $opts = []): string
    {
        // [TICKET-WIDTH 2026-07-04] Largeur PILOTÉE PAR CONFIG (défaut 48). Cale-la sur la
        // largeur PHYSIQUE de l'imprimante (SAGA=42) via RECEIPT_WIDTH_CHARS : au-delà,
        // l'imprimante ré-enroule les derniers caractères (adresse/prix/en-tête coupés).
        $w = (int) ($opts['width_chars'] ?? 0) ?: ((int) config('printing.receipt.width_chars', 0) ?: 48);
        $codePage = (int) ($opts['code_page'] ?? 19); // 19 = CP858 (FR accents + €)
        $isDuplicata = (bool) ($opts['is_duplicata'] ?? false);
        $counterCopy = (bool) ($opts['counter_copy'] ?? false);
        // [BORNE-EURO 2026-07-09] La borne peut demander « EUR» texte (repli sûr) au lieu du
        // symbole « €» quand aucune page de code € fiable n'est calée sur la SK1-31.
        $this->moneySuffix = ($opts['euro_as_text'] ?? false) ? ' EUR' : ' €';
        $head = $this->receiptData->buildForOrderModel($order);
        $branch = $order->branch;

        $b = EscPosCommandBuilder::init();
        $b .= EscPosCommandBuilder::selectCodePage($codePage);

        // ── En-tête établissement (centré) ──────────────────────────────────
        // [TICKET-WIDTHSAFE 2026-07-01] Nom en double HAUTEUR + gras (PAS double largeur :
        // celle-ci débordait le papier 58mm → ré-enroulement). Toutes les lignes sont
        // word-wrappées à la largeur pour ne JAMAIS être coupées par l'imprimante.
        $b .= EscPosCommandBuilder::alignCenter();
        // [ONB-01 2026-08-28] Le repli valait `'LE CAYENNE'` en dur. Un ticket est
        // un document fiscal : il ne doit jamais porter le nom d'un autre
        // etablissement. On prend le nom de la branche, sinon le repli configure,
        // sinon RIEN — un en-tete absent se corrige, un en-tete faux trompe.
        $enTete = (string) (optional($branch)->name ?: config('printing.receipt.name', ''));
        if (trim($enTete) !== '') {
            $b .= EscPosCommandBuilder::doubleHeight(true).EscPosCommandBuilder::bold(true);
            $b .= EscPosCommandBuilder::textWrap($enTete, $w);
            $b .= EscPosCommandBuilder::doubleHeight(false).EscPosCommandBuilder::bold(false);
        }
        // [TICKET-ADRESSE 2026-07-03] Adresse = branche si renseignée, SINON défaut config
        // (`printing.receipt.address`) → design pro (nom/adresse/tél) même sans adresse en base.
        $address = (string) (optional($branch)->address ?: config('printing.receipt.address', ''));
        if (trim($address) !== '') {
            $b .= EscPosCommandBuilder::textWrap($address, $w);
        }
        // [TICKET-PHONE 2026-07-03] Téléphone = branche si renseigné, SINON défaut config
        // (`printing.receipt.phone`). [ONB-01 2026-08-28] Ce defaut valait le numero
        // de Le Cayenne : il est desormais VIDE, et la ligne est simplement omise
        // quand l'etablissement n'a pas renseigne le sien.
        $phone = (string) (optional($branch)->phone ?: config('printing.receipt.phone', ''));
        if (trim($phone) !== '') {
            $b .= EscPosCommandBuilder::textWrap('Tél : '.$this->formatPhone($phone), $w);
        }
        if (optional($branch)->email) {
            $b .= EscPosCommandBuilder::textWrap('E-mail : '.$branch->email, $w);
        }
        // [ONB-05 2026-08-28] Le site web allait DIRECTEMENT a la configuration, dont
        // le defaut vaut `lecayenne.fr` (`config/printing.php:83`). Les deux lignes
        // au-dessus — adresse et telephone — font pourtant « etablissement d'abord,
        // configuration ensuite ». Le champ « Site web » que le commercant remplit
        // dans Reglages > Entreprise n'etait relu par personne, et son client
        // repartait avec un ticket portant l'adresse web d'un AUTRE restaurant.
        //
        // Meme defaut que celui corrige pour la borne le 2026-08-28 (`ef2cc618c`,
        // telephone + adresse), reste en place ici. On aligne le site web sur le
        // meme ordre de priorite.
        // ⚠️ Le rendu d'un ticket ne doit dependre d'AUCUNE table. Ce service tourne
        // dans des contextes ou `settings` n'existe pas — 41 bancs de rendu l'ont
        // montre des ma premiere version, qui appelait `Settings::group()` a nu et
        // levait `no such table: settings`. Un ticket doit sortir meme si la base de
        // reglages est absente ou en panne : c'est un document fiscal, pas un ecran.
        $siteCommercant = rescue(
            static fn (): string => (string) (
                \Smartisan\Settings\Facades\Settings::group('company')->all()['company_website'] ?? ''
            ),
            '',
            false
        );

        $website = (string) ($siteCommercant ?: config('printing.receipt.website', ''));
        if ($website !== '') {
            $b .= EscPosCommandBuilder::textWrap('Web : '.$website, $w);
        }
        if (! empty($head['pos_siret'])) {
            $b .= EscPosCommandBuilder::textWrap('SIRET '.$head['pos_siret'], $w);
        }
        $b .= EscPosCommandBuilder::separator('-', $w);

        // ── N° de ticket (gros) + date (centrés) ────────────────────────────
        $serial = (string) ($order->order_serial_no ?? $order->id);
        // [NUMÉRO CLIENT 2026-12-02 · propriétaire] Commande EN LIGNE : le reçu du client porte son ticket « T- », celui de son
        // téléphone et de l'écran des numéros, et non notre numéro de file (qui se suit). Borne et comptoir : inchangé (le client
        // y est appelé par son numéro). La série et le numéro fiscal restent imprimés plus bas (obligation légale).
        $ticketDuClient = \App\Services\Orders\CustomerTicketCode::forOrder($order);
        $ticketNo = (string) ($ticketDuClient ?? ($order->queue_number ?: $serial));
        if ($ticketDuClient !== null) {
            $b .= EscPosCommandBuilder::textLine('Votre ticket');
        }
        // Le n° de file (« A0004 ») est court → double taille OK s'il tient en largeur/2,
        // sinon double HAUTEUR (jamais de débordement largeur).
        if (mb_strlen($ticketNo) <= max(1, (int) floor($w / 2))) {
            $b .= EscPosCommandBuilder::doubleSize(true).EscPosCommandBuilder::bold(true);
            $b .= EscPosCommandBuilder::textLine($ticketNo);
            $b .= EscPosCommandBuilder::doubleSize(false).EscPosCommandBuilder::bold(false);
        } else {
            $b .= EscPosCommandBuilder::doubleHeight(true).EscPosCommandBuilder::bold(true);
            $b .= EscPosCommandBuilder::textWrap($ticketNo, $w);
            $b .= EscPosCommandBuilder::doubleHeight(false).EscPosCommandBuilder::bold(false);
        }
        $dt = $order->order_datetime ?? $order->created_at;
        if ($dt) {
            $b .= EscPosCommandBuilder::textWrap($this->frenchDateTime($dt), $w);
        }
        $b .= EscPosCommandBuilder::separator('-', $w);

        // ── Bannière type de commande (double HAUTEUR + gras, pas double largeur) ──
        $orderType = $this->orderTypeLabel($order);
        if ($orderType !== '') {
            $b .= EscPosCommandBuilder::doubleHeight(true).EscPosCommandBuilder::bold(true);
            $b .= EscPosCommandBuilder::textWrap('*** '.mb_strtoupper($orderType).' ***', $w);
            $b .= EscPosCommandBuilder::doubleHeight(false).EscPosCommandBuilder::bold(false);
        }
        // [C2-CAISSE 2026-07-05] Nom du client (optionnel) → appeler la commande par le nom.
        // [NOM-COMMANDE-BORNE 2026-10-19 · owner] « Quand un client vient, il me dit : j'ai la commande
        // au nom de X. » Le NOM est donc en double hauteur + gras (lisible d'un coup d'œil par le
        // caissier), comme le numéro de commande juste au-dessus.
        $clientName = $this->nomClientPourTicket($order);
        if ($clientName !== '') {
            $b .= EscPosCommandBuilder::doubleHeight(true).EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textWrap('Client : '.$clientName, $w).EscPosCommandBuilder::bold(false).EscPosCommandBuilder::doubleHeight(false);
        }
        // [C4-CAISSE-TELEPHONE FIX-3 2026-07-07] Téléphone du client (commande téléphone
        // différée surtout) → rappeler/reconnaître le client au comptoir. Ligne propre
        // width-safe (textWrap ≤ $w) ; champ absent = aucune ligne (0 régression ticket normal).
        // [LIVRAISON-TICKETS 2026-11-10 · T-1.1.2] Une commande du SITE n'a pas de saisie caisse : le téléphone est
        // celui du compte client (même périmètre que le nom, par surface). Le livreur doit pouvoir appeler.
        $clientPhone = \App\Support\CoordonneesClientTicket::telephone($order);
        if ($clientPhone !== '') {
            $b .= EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textWrap('Tel : '.$clientPhone, $w).EscPosCommandBuilder::bold(false);
        }
        // [LIVRAISON-TICKETS 2026-11-10 · T-1.1.3] Adresse de livraison de nos tournées (jamais retrait/borne/Uber) :
        // le ticket client part avec le livreur, c'est lui qui lit où aller.
        $lignesAdresse = \App\Support\CoordonneesClientTicket::lignesAdresseLivraison($order);
        if ($lignesAdresse !== []) {
            $b .= EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textLine('LIVRER A :').EscPosCommandBuilder::bold(false);
            foreach ($lignesAdresse as $ligne) {
                $b .= EscPosCommandBuilder::textWrap($ligne, $w);
            }
        }
        if ($counterCopy) {
            $b .= EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textLine('*** COMMANDE BORNE - COPIE CAISSE ***').EscPosCommandBuilder::bold(false);
        }
        if ($isDuplicata) {
            $b .= EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textLine('*** DUPLICATA ***').EscPosCommandBuilder::bold(false);
        }

        // ── Articles ────────────────────────────────────────────────────────
        $b .= EscPosCommandBuilder::alignLeft();
        $b .= EscPosCommandBuilder::doubleHeight(true); // [TICKET-BIG] corps grand & lisible (48 col conservées)
        $b .= EscPosCommandBuilder::feed(1);
        $b .= EscPosCommandBuilder::lineKV('QT ARTICLES', 'MONTANT', $w);
        $b .= EscPosCommandBuilder::separator('-', $w);
        foreach ($this->lines($order) as $line) {
            $b .= $this->renderClientItem($line, $w);
        }
        $b .= EscPosCommandBuilder::separator('-', $w);

        // ── Totaux ──────────────────────────────────────────────────────────
        $b .= EscPosCommandBuilder::lineKV('SOUS-TOTAL :', $this->money((float) ($order->subtotal ?? 0)), $w);
        $discount = (float) ($order->discount ?? 0);
        $b .= EscPosCommandBuilder::lineKV('REDUCTION :', ($discount > 0 ? '-' : '').$this->money($discount), $w);
        $delivery = (float) ($order->delivery_charge ?? 0);
        if ($delivery > 0) {
            $b .= EscPosCommandBuilder::lineKV('LIVRAISON :', $this->money($delivery), $w);
        }
        $b .= EscPosCommandBuilder::separator('-', $w);
        // [TICKET-WIDTHSAFE] Total en double HAUTEUR + gras (pas double largeur), montant
        // atomique aligné à droite sur toute la largeur → jamais coupé.
        $b .= EscPosCommandBuilder::bold(true).EscPosCommandBuilder::doubleHeight(true);
        $b .= EscPosCommandBuilder::lineItemKV('MONTANT TOTAL', $this->money((float) ($order->total ?? 0)), $w);
        $b .= EscPosCommandBuilder::bold(false);
        $b .= EscPosCommandBuilder::separator('-', $w);

        // ── TVA (par taux) ──────────────────────────────────────────────────
        $taxLines = $this->taxLines($order);
        if (! empty($taxLines)) {
            foreach ($taxLines as $tl) {
                $rate = rtrim(rtrim(number_format((float) $tl['rate'], 2, ',', ''), '0'), ',');
                $b .= EscPosCommandBuilder::lineKV('TVA '.$rate.'% :', $this->money($tl['tax']), $w);
            }
        } elseif ((float) ($order->total_tax ?? 0) > 0) {
            $b .= EscPosCommandBuilder::lineKV('TVA :', $this->money((float) $order->total_tax), $w);
        }

        // ── Paiement (ou à régler en caisse si non payé) ────────────────────
        $payments = $this->payments($order);
        if (! empty($payments)) {
            foreach ($payments as $p) {
                $b .= EscPosCommandBuilder::lineKV(mb_strtoupper($p['label']).' :', $this->money($p['amount']), $w);
                if (($p['change'] ?? 0) > 0) {
                    $b .= EscPosCommandBuilder::lineKV('RENDU :', $this->money($p['change']), $w);
                }
            }
        } elseif ((int) ($order->payment_status ?? 0) === \App\Enums\PaymentStatus::PAID) {
            // Paid outside the POS tender flow (e.g. online/web order) — never tell the
            // customer to pay again; just confirm it is settled.
            $b .= EscPosCommandBuilder::alignCenter();
            $b .= EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textLine('*** PAYÉ ***').EscPosCommandBuilder::bold(false);
            $b .= EscPosCommandBuilder::alignLeft();
        } elseif ((float) ($order->total ?? 0) > 0) {
            $b .= EscPosCommandBuilder::lineKV('A REGLER TTC :', $this->money((float) $order->total), $w);
            $b .= EscPosCommandBuilder::alignCenter();
            // [LIVRAISON-TICKETS 2026-11-10 · T-1.1.4] Une livraison s'encaisse À LA PORTE, avec le moyen que le
            // client a choisi sur le site (espèces / carte au livreur / titre-restaurant) — jamais « en caisse ».
            $porte = \App\Support\CoordonneesClientTicket::reglementALaPorte($order);
            $mention = $porte !== null ? '** A REGLER A LA LIVRAISON : '.$porte.' **' : '** A REGLER EN CAISSE **';
            $b .= EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textWrap($mention, $w).EscPosCommandBuilder::bold(false);
            $b .= EscPosCommandBuilder::alignLeft();
        }

        // ── Pied : remerciement + mentions fiscales (centré) ────────────────
        $b .= EscPosCommandBuilder::separator('-', $w);
        $b .= EscPosCommandBuilder::alignCenter();
        $b .= EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textWrap('BON APPÉTIT ET À BIENTÔT !', $w).EscPosCommandBuilder::bold(false);
        $b .= EscPosCommandBuilder::doubleHeight(false); // mentions légales en taille normale (fine print)
        $b .= EscPosCommandBuilder::feed(1);
        if (! empty($head['fiscal_sequence_no'])) {
            $b .= EscPosCommandBuilder::textWrap('Ticket fiscal N '.$head['fiscal_sequence_no'], $w);
        }
        if (! empty($head['pos_vat_intra'])) {
            $b .= EscPosCommandBuilder::textWrap('TVA '.$head['pos_vat_intra'], $w);
        }
        if (! empty($head['pos_legal_footer'])) {
            $b .= EscPosCommandBuilder::textWrap((string) $head['pos_legal_footer'], $w);
        }
        $b .= EscPosCommandBuilder::textWrap('Prix nets en euros TTC', $w);

        // [LIVRAISON QR 2026-11-01] QR de remise à usage unique (livraisons seulement, jamais bloquant).
        $b .= $this->deliveryHandoverQrBlock($order, $w);

        // ── Bloc opération (gauche, infos techniques discrètes) ─────────────
        $b .= EscPosCommandBuilder::separator('-', $w);
        $b .= EscPosCommandBuilder::alignLeft();
        // [MP-04 2026-07-22] Le type d'opération doit être EXACT (NF525). Un reçu de remboursement
        // (miroir RTN- : status=RETURNED + parent_order_id, totaux négatifs) était marqué « VENTE ».
        // On calcule le type — parité avec le badge REMBOURSEMENT de l'écran (ReceiptRemboursementMarker.vue,
        // qui clé sur parent_order_id) et avec le SSOT comptable Order::isRealizedRevenueRow.
        $b .= EscPosCommandBuilder::textWrap('Operation : '.($this->isRefundReceipt($order) ? 'REMBOURSEMENT' : 'VENTE'), $w);
        if (! empty($head['operator_name'])) {
            $b .= EscPosCommandBuilder::textWrap('Caissier : '.$head['operator_name'], $w);
        }
        $b .= EscPosCommandBuilder::textWrap('Ticket : '.$serial, $w);
        if ($dt) {
            $b .= EscPosCommandBuilder::textWrap($this->frenchDateTime($dt), $w);
        }
        // [TICKET-FEED 2026-06-30] Queue plus longue à hauteur NORMALE avant la coupe
        // (le ticket tombait : feed(3) ≈ 10 mm ne dégageait pas la barre de coupe
        // ~15-20 mm au-dessus de la tête). Longueur + mode (full/partial) pilotés par
        // config/printing.php → réglables sur la vraie SAGA sans redéployer le code.
        // [TICKET-BORNE-LONG 2026-07-02] Feed + coupe surchargeables par le contexte (la borne
        // passe une queue plus longue + coupe partielle pour que le ticket ne tombe pas).
        $feedLines = (int) ($opts['feed_lines'] ?? $this->feedLinesBeforeCut());
        $partial = array_key_exists('cut_partial', $opts) ? (bool) $opts['cut_partial'] : $this->cutIsPartial();
        $b .= EscPosCommandBuilder::doubleHeight(false);
        $b .= EscPosCommandBuilder::feed($feedLines);
        $b .= EscPosCommandBuilder::cut($partial);

        // Transcode the WHOLE assembled stream once (control bytes are <0x80 and
        // pass through iconv unchanged; only the UTF-8 text becomes CP858).
        return EscPosCommandBuilder::encodeForPrinter($b, $this->encodingFor($codePage));
    }

    /** Kitchen (production) ticket — composition + instruction, NO prices. */
    public function renderKitchenTicket(BroadcastableOrder $order, array $opts = []): string
    {
        // [TICKET-WIDTH 2026-07-04] Largeur PILOTÉE PAR CONFIG (défaut 48). Cale-la sur la
        // largeur PHYSIQUE de l'imprimante (SAGA=42) via RECEIPT_WIDTH_CHARS : au-delà,
        // l'imprimante ré-enroule les derniers caractères (adresse/prix/en-tête coupés).
        $w = (int) ($opts['width_chars'] ?? 0) ?: ((int) config('printing.receipt.width_chars', 0) ?: 48);
        $codePage = (int) ($opts['code_page'] ?? 19);

        $b = EscPosCommandBuilder::init();
        $b .= EscPosCommandBuilder::selectCodePage($codePage);
        $b .= EscPosCommandBuilder::alignCenter();
        $b .= EscPosCommandBuilder::bold(true);
        $b .= EscPosCommandBuilder::textLine('CUISINE');
        $b .= EscPosCommandBuilder::bold(false);

        // [UBER-PHOTO 2026-08-10 · owner « les dessus Uber et le nom de client »] BANDEAU DE
        // CANAL — la toute première chose lue, avant même la cuisson. Une commande d'agrégateur
        // ne se prépare pas comme une commande de comptoir : elle part dans un sac scellé,
        // souvent avec un livreur qui attend déjà. Le cuisinier doit le savoir en un coup d'œil,
        // pas le déduire du type « livraison » perdu trois lignes plus bas. En double hauteur
        // parce qu'un ticket cuisine se lit à un mètre, posé sur un plan de travail.
        if ($this->isUberOrder($order)) {
            $b .= EscPosCommandBuilder::doubleHeight(true).EscPosCommandBuilder::bold(true);
            $b .= EscPosCommandBuilder::textLine('*** UBER EATS ***');
            $b .= EscPosCommandBuilder::doubleHeight(false).EscPosCommandBuilder::bold(false);
        }

        // [CUISSON 2026-08-06 owner] BANDEAU DE CUISSON — la toute première chose que le
        // cuisinier lit, AU-DESSUS du numéro de commande, comme demandé. Il agrège TOUTES les
        // viandes de la commande entière en une seule ligne symbolique (« 9K 3P 2Cordon ») :
        // sa mission est de mettre à cuire, puis de préparer pains/sauces/crudités pendant la
        // cuisson — il ne doit plus lire la commande produit par produit pour cela.
        // Les mêmes portions alimentent la consommation de stock : un seul moteur, jamais deux.
        $cuisson = $this->portions->forOrder(array_map(static fn ($oi): array => [
            'name' => (string) ($oi->manual_label ?? $oi->name ?? optional($oi->orderItem)->name ?? ''),
            'snapshot' => is_array($oi->composition_snapshot) ? $oi->composition_snapshot : [],
            'quantity' => max(1, (int) ($oi->quantity ?? 1)),
            'instruction' => (string) ($oi->instruction ?? ''),
        ], iterator_to_array($order->orderItems ?? collect())));

        if ($cuisson['texte'] !== '') {
            $b .= EscPosCommandBuilder::separator('-', $w);
            $b .= EscPosCommandBuilder::bold(true);
            $b .= EscPosCommandBuilder::textLine('CUISSON');
            $b .= EscPosCommandBuilder::doubleHeight(true);
            // textWrap et non textLine : une grosse commande peut dépasser la largeur, et une
            // viande tronquée serait une viande non cuite.
            $b .= EscPosCommandBuilder::textWrap($cuisson['texte'], $w);
            $b .= EscPosCommandBuilder::doubleHeight(false);
            $b .= EscPosCommandBuilder::bold(false);
            $b .= EscPosCommandBuilder::separator('-', $w);
        }

        // [AUDIT F1] Same call number as the client ticket (queue, not the long serial),
        // big so the cook can match it when handing the order over.
        $callNo = (string) ($order->queue_number ?: ($order->order_serial_no ?? $order->id));
        // [TICKET-WIDTHSAFE] n° court → grand ; sinon double hauteur (jamais déborder).
        // [GOAL REMARQUES 2026-10-03 · R-052] Propriétaire : « 4 cm ou 3 cm de la page ». Hauteur au
        // MAXIMUM de l'ESC/POS (×8 ≈ 2,4 cm, police A) et la plus grande largeur qui tient sur une
        // ligne (largeur × caractères ≤ colonnes). Au-delà de ×8 : image tramée (porte G4).
        $largeurNo = min(8, intdiv($w, max(1, mb_strlen($callNo))));
        if ($largeurNo >= 2) {
            $b .= EscPosCommandBuilder::textSize($largeurNo, 8).EscPosCommandBuilder::bold(true);
            $b .= EscPosCommandBuilder::textLine($callNo);
            $b .= EscPosCommandBuilder::textSize(1, 1).EscPosCommandBuilder::bold(false);
        } else {
            $b .= EscPosCommandBuilder::doubleHeight(true).EscPosCommandBuilder::bold(true);
            $b .= EscPosCommandBuilder::textWrap($callNo, $w);
            $b .= EscPosCommandBuilder::doubleHeight(false).EscPosCommandBuilder::bold(false);
        }
        // [AXE-7 GOAL-8AXES 2026-08-05 owner] Chaque ligne d'EN-TÊTE = GRAS + UNE SEULE
        // LIGNE garantie (troncature « … », plus jamais de repli textWrap qui cassait la
        // bannière ou le nom client sur 2 lignes). Le corps du ticket reste inchangé.
        $headerLine = static function (string $text) use ($w): string {
            if (mb_strlen($text) > $w) {
                // '...' ASCII (l'ellipse U+2026 n'existe pas en CP858 imprimante).
                $text = mb_substr($text, 0, max(1, $w - 3)).'...';
            }

            return EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textLine($text).EscPosCommandBuilder::bold(false);
        };
        // [AUDIT F2] Order type — packaging/prep differs (sur place / à emporter / livraison).
        $orderType = $this->orderTypeLabel($order);
        if ($orderType !== '') {
            $b .= $headerLine('*** '.mb_strtoupper($orderType).' ***');
        }
        // [C2-CAISSE 2026-07-05] Nom du client aussi en cuisine (appel de commande).
        $kClientName = $this->nomClientPourTicket($order);
        if ($kClientName !== '') {
            $b .= $headerLine('Client : '.$kClientName);
        }
        // [C4-CAISSE-TELEPHONE FIX-3 2026-07-07] Téléphone client aussi en cuisine (rappel/
        // reconnaissance d'une commande téléphone). Width-safe ; absent = rien.
        // [LIVRAISON-TICKETS 2026-11-10 · T-1.1.2/3] Même téléphone que le ticket client (compte du client du site à
        // défaut de saisie caisse) ; adresse de livraison sur UNE ligne d'en-tête (le détail est sur le ticket client).
        $kClientPhone = \App\Support\CoordonneesClientTicket::telephone($order);
        if ($kClientPhone !== '') {
            $b .= $headerLine('Tel : '.$kClientPhone);
        }
        $kAdresse = \App\Support\CoordonneesClientTicket::adresseLivraisonUneLigne($order);
        if ($kAdresse !== '') {
            $b .= $headerLine('Livrer : '.$kAdresse);
        }
        $dt = $order->order_datetime ?? $order->created_at;
        if ($dt) {
            $b .= EscPosCommandBuilder::textLine($dt->format('H:i'));
        }
        // [PAYÉ / NON PAYÉ 2026-12-02 · propriétaire] « Commande par téléphone, par exemple : payé ou non payé, c'est mieux de le
        // préciser. » Aucun montant (la cuisine ne voit jamais de prix) ; « NON PAYÉ » en double taille. Uber est réglé chez Uber.
        // État au moment de l'impression.
        if (! $this->isUberOrder($order)) {
            $etat = (int) ($order->payment_status ?? 0);
            if ($etat === \App\Enums\PaymentStatus::PAID) {
                $b .= EscPosCommandBuilder::doubleHeight(true).EscPosCommandBuilder::bold(true);
                $b .= EscPosCommandBuilder::textLine('PAYÉ');
                $b .= EscPosCommandBuilder::doubleHeight(false).EscPosCommandBuilder::bold(false);
            } elseif (in_array($etat, [\App\Enums\PaymentStatus::UNPAID, \App\Enums\PaymentStatus::PENDING_COUNTER], true)) {
                // Remboursée ou autre état : ne rien affirmer (« non payé » ferait réencaisser).
                // Pas de bandeau noir ici : il reste le signal des suppléments, des frites et des notes. La double taille suffit.
                $b .= EscPosCommandBuilder::textSize(2, 2).EscPosCommandBuilder::bold(true);
                $b .= EscPosCommandBuilder::textLine('** NON PAYÉ **');
                $b .= EscPosCommandBuilder::textSize(1, 1).EscPosCommandBuilder::bold(false);
            }
        }
        // [NUMÉRO CLIENT 2026-12-02] Le client en ligne annonce SON numéro de ticket : le voici, pour le retrouver au comptoir.
        $ticketClient = \App\Services\Orders\CustomerTicketCode::forOrder($order);
        if ($ticketClient !== null) {
            $b .= $headerLine('Ticket client : '.$ticketClient);
        }
        $b .= EscPosCommandBuilder::separator('=', $w);
        $b .= EscPosCommandBuilder::alignLeft();
        $b .= EscPosCommandBuilder::doubleHeight(true); // [TICKET-BIG] cuisine grand & lisible

        // [KITCHEN-SYMBOLS 2026-06-28 / KITCHEN-2LINES 2026-06-30] Le cuisinier lit du
        // symbolique en 2 lignes CLAIRES par produit :
        //   L1 : qty x [Support] | [Produit] | [Taille] | [Viande] | [Crudités] | [Sauce]
        //   L2 : MENU (: sauce frites en symbole)  + suppléments
        // Un item « Menu/Formule » séparé est FUSIONNÉ comme ligne 2 du produit précédent
        // (pas de bloc « MENU » isolé) → 2 lignes nettes, jamais le détail « Frites+Boisson ».
        //
        // [T-KDS-MENU-DOUBLON 2026-08-19 · GOAL owner] Cette fusion était ANNONCÉE ici
        // depuis 2026-06-30 mais jamais réalisée : la branche `isMenuItem` plus bas y
        // renonçait explicitement (« Pas de fusion devinée : le menu n'est pas forcément
        // adjacent à son produit »). Résultat sur le ticket réel de la commande 6598 :
        //     S | CAY | P | ST | ALG
        //       FRITES : MAY          <- la sauce frites, sur le sandwich
        //     MENU : MAY              <- LA MÊME, une seconde fois
        // Le propriétaire l'a signalé (« ça écrit en double »). Le lien manquant existe
        // pourtant : le parent revendique lui-même « + <nom de la formule> » dans son
        // instruction. On ne devine plus, on lit — et on ne replie qu'à hauteur de ce qui
        // est revendiqué, pour qu'une formule commandée SEULE reste toujours imprimée.
        // Filtre d'affichage uniquement : la ligne comptable reste intacte en base.
        $blocks = [];
        // [SAUCES FRITES UBER 2026-11-20 · owner] Commande Uber : boissons et desserts EN BAS du ticket,
        // jamais sous chaque produit — « on affiche les boissons et les desserts tout en bas, pour qu'on
        // n'oublie pas ». Les frites, elles, restent avec leur produit (badge MENU / FRITES).
        // Limité au canal Uber : la mise en page des commandes caisse, borne et site ne bouge pas.
        $ticketUber = $this->isUberOrder($order);
        $enBas = [];
        $blocsEnBas = [];
        // [BOISSONS EN BAS 2026-12-02 · propriétaire] Toutes les autres commandes (site, téléphone, caisse, borne) font désormais
        // comme Uber : boissons et desserts tout en bas, cumulés (« 3 Coca-Cola 33cl »).
        $totaux = [];
        $descendre = function (array $snap, string $instruction, int $qty) use (&$totaux): void {
            foreach ($this->symbolic->boissonsEtDessertsDeLaLigne($snap, $instruction) as $nom => $parExemplaire) {
                $cle = mb_strtolower((string) $nom);
                $totaux[$cle] = ['nom' => $totaux[$cle]['nom'] ?? (string) $nom, 'q' => ($totaux[$cle]['q'] ?? 0) + $parExemplaire * $qty];
            }
        };
        $sansLignesBoisson = fn (string $note): string => implode("\n", array_filter(
            explode("\n", $note),
            fn (string $l): bool => $this->symbolic->boissonEcriteSeule($l) === null
        ));
        foreach ($this->bundledAddons->collapse($order->orderItems ?? collect()) as $oi) {
            $name = (string) ($oi->manual_label ?? $oi->name ?? optional($oi->orderItem)->name ?? 'Article');
            $snap = is_array($oi->composition_snapshot) ? $oi->composition_snapshot : [];
            // [GOAL REMARQUES 2026-10-03 · R-072] Extras lus comme l'écran (instantané, sinon ancienne
            // colonne) : les options d'une formule repliée sous un sandwich sans extra propre
            // n'étaient pas imprimées. Vue d'affichage, rien n'est écrit.
            $snap = $this->symbolic->avecExtrasEffectifs($snap, $oi);
            $qty = max(1, (int) ($oi->quantity ?? 1));
            // [KITCHEN-QTY 2026-07-15 owner] Préfixe quantité affiché UNIQUEMENT si > 1
            // (« 2 x … »). À 1 exemplaire (cas courant) → nom SEUL, le « 1 x » allongeait
            // la ligne pour rien. À 2/3 le préfixe reste utile au cuisinier.
            $qtyPrefix = $qty > 1 ? $qty.' x ' : '';
            $instruction = (string) ($oi->instruction ?? '');

            // [AUDIT AVAL 2026-09-29 · P0] SUPPLÉMENT LIBRE : libellé COMPLET, jamais le moteur
            // symbolique — et AVANT la branche menu (« Supplément — Formule du midi » y devenait
            // « MENU »). `produitCode()` réduit un nom à ses 3 premières lettres significatives ;
            // or tout supplément libre commence par « Supplément — … » (PricingService), donc
            // le papier cuisine imprimait « SUP » pour « Supplément — Sauce blanche maison »
            // comme pour « Supplément — Viande hachée en plus », et « Supplément — Tacos en
            // plus » devenait « Tacos » : le cuisinier préparait un taco entier. Le ticket
            // CLIENT, lui, imprimait déjà le libellé complet — c'est la cuisine qui le perdait.
            // Jumeau STRICT : kdsSymbolic.js renderItemSymbolic(), branche manual_supplement.
            if ((string) ($oi->line_type ?? 'catalog') === \App\Models\OrderItem::LINE_TYPE_MANUAL_SUPPLEMENT) {
                $suppNote = $this->symbolic->cleanInstruction($instruction, $name, []);
                $blocks[] = [
                    'head' => $qtyPrefix.trim($name),
                    'menu' => null,
                    'supps' => [],
                    'drinks' => [],
                    'notes' => array_values(array_filter(array_map('trim', explode("\n", $suppNote)))),
                ];

                continue;
            }

            if ($this->symbolic->isMenuItem($name)) {
                // Item Menu/Formule = SKU séparé → ligne propre, claire et symbolique :
                // « N x MENU : <sauce frites> », jamais le détail « Frites + Boisson » ni un prix.
                // (Pas de fusion devinée : le menu n'est pas forcément adjacent à son produit.)
                $sym = $this->symbolic->fritesSauceSymbol($instruction);
                $menuLine = $sym !== '' ? 'MENU : '.$sym : 'MENU';
                // [W3-FIX-C 2026-07-06] La boisson de la formule sort AUSSI en cuisine
                // (owner : le cuisinier prépare les boissons).
                // [FIX-1 2026-08-25 · P0 cuisine, constat E-002] Les SUPPLÉMENTS de cette ligne
                // sortent enfin. `'supps' => []` était écrit EN DUR : un cheddar facturé sur une
                // ligne « Menu (Frites + Boisson) » n'était imprimé nulle part, et l'écran V2
                // avait exactement le même trou. La règle owner [KITCHEN-MENU 2026-06-30] visait
                // le DÉTAIL de la formule et le PRIX — jamais un extra payé, qui est du travail
                // en plus à faire. Le repli des formules revendiquées (KitchenBundledAddonCollapser)
                // ne déplace aucun extra : aucun doublon possible avec le bloc du parent.
                // Jumeau STRICT : kdsSymbolic.js renderItemSymbolic(), branche isMenuItem.
                // [GOAL REMARQUES 2026-10-03 · revue F3] La note du CLIENT d'une formule commandée seule
                // (« [sans sel] ») sortait à l'écran mais jamais sur le papier (`'notes' => []` en dur).
                // Même nettoyage que la branche produit ; la sauce frites reste sur la ligne MENU.
                $menuSupps = $this->symbolic->supplementLines($snap, $instruction);
                $menuDrinks = $this->symbolic->drinkLines($snap);
                $menuNote = $this->symbolic->sansMarqueurUber($this->symbolic->sansOptionsDejaAffichees(
                    $this->symbolic->cleanInstruction($instruction, $name, $menuDrinks),
                    $menuSupps
                ));
                if ($ticketUber) {
                    array_push($enBas, ...$this->symbolic->boissonsEtDessertsUber($snap, $qty));
                } else {
                    $descendre($snap, $instruction, $qty);
                    $menuNote = $sansLignesBoisson($menuNote);
                }
                $menuDrinks = [];
                $blocks[] = [
                    'head' => $qtyPrefix.$menuLine, 'menu' => null, 'supps' => $menuSupps, 'drinks' => $menuDrinks,
                    'notes' => array_values(array_filter(array_map('trim', explode("\n", $menuNote)))),
                    'hash' => $this->symbolic->porteUnSupplement($snap), 'cadre' => true,
                ];

                continue;
            }

            // [FRITES-SAUCE 2026-08-10] La règle du badge (MENU / FRITES / BOISSON, annoté de la
            // sauce des frites) vit désormais avec les autres règles symboliques : l'aperçu d'une
            // commande Uber photographiée doit montrer EXACTEMENT ce badge, et une recopie aurait
            // fini par diverger de ce qui s'imprime réellement.
            $menu = $this->symbolic->menuBadge($snap, $name, $instruction);
            // [D-1 GOAL-8AXES 2026-08-05] Boissons du canal ADDON calculées AVANT la
            // note : cleanInstruction les reçoit pour ne pas ré-émettre la même
            // boisson via la ligne « Formule : … (X) » de l'instruction.
            $drinks = $this->symbolic->drinkLines($snap);
            $note = $this->symbolic->cleanInstruction($instruction, $name, $drinks);
            // [W3-FIX-C 2026-07-06] Item BOISSON (Coca standalone) → NOM COMPLET :
            // « 1 x COC » ne dit pas au cuisinier QUELLE boisson préparer. Jumeau
            // écran : kdsSymbolic.js renderItemSymbolic (categorize==='drink').
            $head = $this->symbolic->isDrinkItem($name)
                ? $qtyPrefix.trim($name)
                : $qtyPrefix.$this->symbolic->mainLine($name, $snap, $instruction);
            $supps = $this->symbolic->supplementLines($snap, $instruction);
            // [GOAL REMARQUES 2026-10-03 · R-049] « ↳ Grande Portion » ne ressort pas en note quand
            // l'option est déjà imprimée en supplément (cadre noir) : une seule mention.
            $note = $this->symbolic->sansOptionsDejaAffichees($note, $supps);
            // [GOAL REMARQUES 2026-10-03 · R-075] Le titre Uber non reconnu EST la ligne produit : son
            // marqueur technique ne se répète pas en note (la note du client, elle, reste).
            $note = $this->symbolic->sansMarqueurUber($note);
            // Une boisson ou un dessert commandé SEUL : sa ligne entière descend (traité plus bas).
            $seul = $this->symbolic->isDrinkItem($name) || $this->symbolic->isDessertItem($name);
            if ($ticketUber) {
                array_push($enBas, ...$this->symbolic->boissonsEtDessertsUber($snap, $qty));
            } else {
                // Y compris pour une boisson / un dessert commandé seul : une boisson prise avec lui doit sortir aussi.
                $descendre($snap, $instruction, $qty);
                $note = $sansLignesBoisson($note);
            }
            $drinks = [];
            $bloc = [
                'head' => $head,
                'menu' => $menu !== '' ? $menu : null,
                'supps' => $supps,
                'hash' => $this->symbolic->porteUnSupplement($snap),
                // [Revue vague 1 · P1 R-053] « lorsqu'il y a une frite » : des frites vendues comme
                // PRODUIT (et le Menu Enfant, qui en contient) sont encadrées en noir comme le badge.
                'cadre' => $this->symbolic->estProduitAFrites($name),
                'drinks' => $drinks,
                'notes' => array_values(array_filter(array_map('trim', explode("\n", $note)))),
            ];
            // Une boisson ou un dessert commandé SEUL descend aussi, écrit EN ENTIER (« Tiramisu »,
            // pas « TIR ») : en bas, c'est le nom qui évite l'oubli.
            if ($seul) {
                // Un dessert à choix (parfum…) garde son choix à côté de son nom.
                $choix = ! $ticketUber && ! $this->symbolic->isDrinkItem($name)
                    ? array_filter(array_map(static fn ($l): string => trim((string) ($l['variation_name'] ?? '')), (array) ($snap['lines'] ?? [])))
                    : [];
                $bloc['head'] = $qtyPrefix.trim($name).($choix !== [] ? ' ('.implode(', ', $choix).')' : '');
                $bloc['dansLeBas'] = true; // sous « BOISSONS / DESSERTS » : une liste serrée, sans trait entre chaque canette
                $blocsEnBas[] = $bloc;

                continue;
            }
            $blocks[] = $bloc;
        }
        foreach ($totaux as $t) {
            $enBas[] = $t['q'].' '.$t['nom'];
        }
        if ($enBas !== [] || $blocsEnBas !== []) {
            $blocks[] = [
                'head' => 'BOISSONS / DESSERTS', 'menu' => null, 'supps' => [], 'drinks' => $enBas,
                'notes' => [], 'separateur' => true,
            ];
            array_push($blocks, ...$blocsEnBas);
        }

        $halfW = (int) max(8, floor($w / 2));
        foreach ($blocks as $rang => $blk) {
            // [SÉPARATIONS 2026-12-02 · propriétaire] « Une petite séparation entre chaque produit, que ça ne soit pas comme un
            // paragraphe. » Un trait entre deux blocs ; un trait double avant « BOISSONS / DESSERTS ».
            if (! empty($blk['separateur'])) {
                $b .= EscPosCommandBuilder::separator('=', $w);
            } elseif ($rang > 0 && empty($blk['dansLeBas'])) {
                $b .= EscPosCommandBuilder::separator('-', $w);
            }
            // [T2-CUISINE 2026-07-05] Ligne produit en DOUBLE TAILLE (2×2) → grosse & lisible de
            // loin (owner : « ça sort trop petit »). Avec les codes 3 lettres (CAY/TER) elle tient
            // en général sur une ligne. Enroulée à la MOITIÉ de la largeur (double-largeur = 2 col
            // physiques/caractère) → JAMAIS coupée par l'imprimante, elle passe à la ligne proprement.
            // [PRODUIT PLUS GRAND 2026-12-02 · propriétaire] « L'écriture de chaque produit, disons 30 % plus grande » : l'imprimante
            // ne connaît que des multiples entiers — largeur ×2 gardée (même enroulement), hauteur ×3 au lieu de ×2.
            $b .= EscPosCommandBuilder::textSize(2, 3).EscPosCommandBuilder::bold(true);
            // [GOAL CAISSE/CUISINE #7 2026-10-02] La ligne produit qui porte au moins un supplément
            // COMMENCE par un « # » gras : le cuisinier voit d'un coup d'œil qu'il y a un extra à
            // lire dessous (jumeau écran : KdsOrderLine « kds-line__hash »).
            // [GOAL REMARQUES 2026-10-03 · R-072] … ET dès qu'un extra payant ou offert existe, même replié
            // dans la ligne produit (sauce en plus) ou sur le badge (2ᵉ sauce frites).
            $headText = ($blk['supps'] !== [] || ! empty($blk['hash'])) ? '# '.$blk['head'] : $blk['head'];
            // [GOAL REMARQUES 2026-10-03 · R-054] « 2 x » sur fond NOIR (lecture inversée), même largeur
            // visible que le texte d'origine : aucun risque de débordement.
            $qtyMark = preg_match('/^(\d+ x )/u', (string) $blk['head'], $mq) ? $mq[1] : '';
            // [GOAL REMARQUES 2026-10-03 · R-053] Une formule commandée SEULE (« MENU : MAY ») est
            // encadrée en noir comme le badge MENU / FRITES : un espace de chaque côté fait le bandeau.
            $cadre = ! empty($blk['cadre']);
            foreach (EscPosCommandBuilder::wrapIndented($headText, $cadre ? $halfW - 2 : $halfW, '  ') as $i => $headLine) {
                // Les octets GS B ne passent PAS par textLine() (sanitize() les détruirait) : la ligne,
                // déjà assainie par wrapIndented(), est émise brute puis terminée par textLine('').
                // [revue F5] wrapIndented() rogne la fin de ligne : quand la ligne s'enroule juste après
                // « 2 x », l'espace final disparaît — on accepte « 2 x » seul et on remet l'espace s'il suit.
                $qtyCore = rtrim($qtyMark);
                if ($i === 0 && $qtyMark !== '' && ! $cadre
                    && preg_match('/^(\s*(?:#\s)?)'.preg_quote($qtyCore, '/').'(?: (.*))?$/us', $headLine, $hm)) {
                    $reste = $hm[2] ?? '';
                    $b .= $hm[1].EscPosCommandBuilder::invert(true).$qtyCore.($reste !== '' ? ' ' : '').EscPosCommandBuilder::invert(false).$reste.EscPosCommandBuilder::textLine('');
                } elseif ($cadre) {
                    $b .= '  '.EscPosCommandBuilder::invert(true).' '.ltrim($headLine).' '.EscPosCommandBuilder::invert(false).EscPosCommandBuilder::textLine('');
                } else {
                    $b .= EscPosCommandBuilder::textLine($headLine);
                }
            }
            // Retour en double HAUTEUR (grand mais pleine largeur) pour le détail menu/suppléments.
            $b .= EscPosCommandBuilder::bold(false).EscPosCommandBuilder::doubleSize(false).EscPosCommandBuilder::doubleHeight(true);
            if ($blk['menu'] !== null) {
                $b .= EscPosCommandBuilder::bold(true);
                // [GOAL REMARQUES 2026-10-03 · R-053] Propriétaire : « lorsqu'il y a une frite […] soit menu
                // soit frites ça doit être encadré en noir ». MENU / FRITES / F en lecture inversée, même
                // gabarit que les suppléments ; la BOISSON seule (aucune frite) reste en gras simple.
                $encadre = (bool) preg_match('/^(MENU|FRITES|F)\b/u', (string) $blk['menu']);
                foreach (EscPosCommandBuilder::wrapIndented($blk['menu'], $encadre ? $w - 6 : $w - 2, $encadre ? '' : '  ') as $menuLine) {
                    $b .= $encadre
                        ? '  '.EscPosCommandBuilder::invert(true).' '.$menuLine.' '.EscPosCommandBuilder::invert(false).EscPosCommandBuilder::textLine('')
                        : EscPosCommandBuilder::textLine('  '.$menuLine);
                }
                $b .= EscPosCommandBuilder::bold(false);
            }
            // [T3-CUISINE 2026-07-05] Suppléments en GRAS + étoile « * » → le cuisinier voit tout
            // de suite qu'il y a un extra (owner). Étoile ASCII (les emojis ne s'encodent pas CP858).
            foreach ($blk['supps'] as $sup) {
                // [GOAL CAISSE/CUISINE #7 2026-10-02] LECTURE INVERSÉE : gras BLANC sur cadre NOIR
                // (GS B). Le cadre ne couvre que les caractères imprimés → un espace de chaque côté
                // fait le bandeau. Plus d'étoile : le cadre noir est le signal.
                // [GOAL REMARQUES 2026-10-03 · R-071] Propriétaire, 02/10 : « c'est pas écrit en grand ».
                // DOUBLE TAILLE (2×2), comme la ligne produit, au lieu de la double hauteur seule. En
                // double largeur un caractère prend 2 colonnes : enroulé à la moitié de la largeur,
                // moins l'indentation et les deux espaces du bandeau → jamais coupé par l'imprimante.
                $label = trim((string) preg_replace('/^\+\s*/', '', (string) $sup));
                // Garde « jamais un mot coupé » (régression C4-001) : sur papier étroit (58 mm, 32 col.)
                // un mot plus long que la place en double largeur (« supplémentaire ») serait scindé.
                // Ce supplément reste alors en double HAUTEUR, pleine largeur : grand, jamais coupé.
                // [revue 2 · P2-1] Décidé sur le LIBELLÉ ENTIER : un bandeau = un supplément. Enroulé en
                // double largeur, « Viande supplémentaire : Poulet » faisait trois bandeaux et « Poulet »
                // seul se lisait comme un autre supplément.
                $placeDouble = max(4, $halfW - 4);
                $double = mb_strlen($label) <= $placeDouble;
                // [OWNER 2026-11-22 · « 20 % plus grand que l'actuel »] Le supplément passe de 2×2 à
                // largeur ×2 / HAUTEUR ×3 (hauteur +50 %). L'imprimante ne sait faire que des multiples
                // ENTIERS (GS ! 1..8) : 20 % exacts n'existent pas, ×3 en hauteur est le cran juste au-dessus.
                // La largeur reste à ×2 : la place par ligne (et donc l'enroulement) ne change pas.
                // Repli (libellé trop long) : pleine largeur, hauteur ×3, au lieu de la double hauteur.
                $b .= EscPosCommandBuilder::textSize($double ? 2 : 1, 3).EscPosCommandBuilder::bold(true);
                foreach (EscPosCommandBuilder::wrapIndented($label, $double ? $placeDouble : $w - 6, '') as $supLine) {
                    $b .= '  '.EscPosCommandBuilder::invert(true).' '.$supLine.' '.EscPosCommandBuilder::invert(false).EscPosCommandBuilder::textLine('');
                }
                $b .= EscPosCommandBuilder::bold(false).EscPosCommandBuilder::doubleHeight(true);
            }
            // [W3-FIX-C 2026-07-06] Boissons (addon drink / menu_boisson) en GRAS,
            // même gabarit width-safe que menu/suppléments (jamais coupées à 32 col).
            foreach (($blk['drinks'] ?? []) as $drink) {
                $b .= EscPosCommandBuilder::bold(true);
                foreach (EscPosCommandBuilder::wrapIndented((string) $drink, $w - 2, '  ') as $drinkLine) {
                    $b .= EscPosCommandBuilder::textLine('  '.$drinkLine);
                }
                $b .= EscPosCommandBuilder::bold(false);
            }
            // [NOTES-EN-GRAND 2026-10-19 · owner] La note du client (« sans œuf », « bien cuit »…) sort en
            // GRAS et en DOUBLE TAILLE, comme la ligne produit : « on oublie de les lire » quand elle
            // est écrite plus petit que tout le reste. Enroulée à la MOITIÉ de la largeur (un
            // caractère double largeur prend 2 colonnes) pour ne jamais être coupée par l'imprimante.
            // [OWNER 2026-11-22 · « les instructions spéciales en blanc sur un cadre rouge, 20 % plus grand »]
            // La note sort sur la MÊME bande inversée que les suppléments (blanc sur noir — une thermique
            // n'imprime pas de rouge), à la même taille (largeur ×2, hauteur ×3). Le cadre remplace le
            // préfixe « ** » : il est le signal. Même budget de place que les suppléments (un espace de chaque
            // côté + l'indentation), donc jamais coupé par l'imprimante ; une note longue fait plusieurs
            // bandes, enroulées entre les mots.
            if ($blk['notes'] !== []) {
                $placeNote = max(4, $halfW - 4);
                $b .= EscPosCommandBuilder::textSize(2, 3).EscPosCommandBuilder::bold(true);
                foreach ($blk['notes'] as $n) {
                    foreach (EscPosCommandBuilder::wrapIndented($n, $placeNote, '') as $noteLine) {
                        $b .= '  '.EscPosCommandBuilder::invert(true).' '.$noteLine.' '.EscPosCommandBuilder::invert(false).EscPosCommandBuilder::textLine('');
                    }
                }
                $b .= EscPosCommandBuilder::bold(false).EscPosCommandBuilder::doubleSize(false).EscPosCommandBuilder::doubleHeight(true);
            }
            // Pas de ligne vide entre deux articles de la liste du bas.
            if (empty($blk['dansLeBas']) && empty($blk['separateur'])) {
                $b .= EscPosCommandBuilder::textLine('');
            }
        }
        // [TICKET-FEED 2026-06-30] Queue plus longue à hauteur NORMALE avant la coupe
        // (le ticket tombait : feed(3) ≈ 10 mm ne dégageait pas la barre de coupe
        // ~15-20 mm au-dessus de la tête). Longueur + mode (full/partial) pilotés par
        // config/printing.php → réglables sur la vraie SAGA sans redéployer le code.
        $b .= EscPosCommandBuilder::doubleHeight(false);
        $b .= EscPosCommandBuilder::feed($this->feedLinesBeforeCut());
        $b .= EscPosCommandBuilder::cut($this->cutIsPartial());

        return EscPosCommandBuilder::encodeForPrinter($b, $this->encodingFor($codePage));
    }

    /**
     * [NOM-COMMANDE-BORNE 2026-10-19 · owner] Le nom imprimé sur les tickets.
     *
     * Un nom SAISI pour cette commande (`pos_customer_name` : borne, caisse, téléphone, agrégateur)
     * prime toujours. À défaut, seules les commandes du SITE (client absent, titulaire du compte =
     * le client) reprennent le nom du compte, comme l'écran caisse. La borne et le comptoir ne
     * l'empruntent JAMAIS : leur compte porteur est technique (« Admin Le Cayenne ») — un nom faux
     * fait chercher quelqu'un qui n'existe pas (cf. SimpleOrderResource::displayCustomerName).
     */
    private function nomClientPourTicket(BroadcastableOrder $order): string
    {
        $saisi = trim((string) ($order->pos_customer_name ?? ''));
        if ($saisi !== '') {
            return $saisi;
        }

        // Le site (web / en ligne) ET la LIVRAISON du site : le client est absent, le titulaire du compte
        // EST le client. Même périmètre que l'écran caisse (SimpleOrderResource), moins le téléphone
        // dont le compte porteur est un client « de passage » choisi par le caissier.
        // (par SURFACE, jamais par type de commande : une commande de CAISSE de type livraison, sans nom
        // saisi, n'imprime aucune ligne client — cf. KitchenTicketCustomerNameTest.)
        $clientAbsent = in_array((string) ($order->source_surface ?? ''), ['web', 'online', 'delivery'], true);
        if (! $clientAbsent) {
            return '';
        }

        $user = $order->relationLoaded('user') ? $order->getRelation('user') : null;
        $nom = trim((string) ($user->name ?? ''));

        // « Guest User » est un nom de substitution de compte invité, pas une personne.
        return \App\Support\NomClient::estGenerique($nom) ? '' : $nom;
    }

    /** [TICKET-FEED] Nb de lignes vierges (hauteur normale) avancées avant la coupe. */
    private function feedLinesBeforeCut(): int
    {
        return max(1, (int) config('printing.cut.feed_lines_before_cut', 8));
    }

    /** [TICKET-FEED] true = coupe partielle (GS V 1, le ticket reste accroché). */
    private function cutIsPartial(): bool
    {
        return strtolower((string) config('printing.cut.mode', 'full')) === 'partial';
    }

    /**
     * @return array<int, array{name:string, qty:int, total:float, comps:array<int,string>, extras:array<int,array{name:string,amount:float}>, addons:array<int,array{name:string,amount:float,role:string}>, instruction:string}>
     */
    private function lines(BroadcastableOrder $order): array
    {
        $items = $order->orderItems ?? collect();
        $out = [];
        foreach ($items as $oi) {
            $name = (string) ($oi->manual_label ?? $oi->name ?? optional($oi->orderItem)->name ?? 'Article');
            $snap = is_array($oi->composition_snapshot) ? $oi->composition_snapshot : [];
            $comps = [];
            foreach (($snap['lines'] ?? []) as $l) {
                $group = trim((string) ($l['attribute_name'] ?? ''));
                $value = trim((string) ($l['variation_name'] ?? $l['name'] ?? ''));
                if ($value === '') {
                    continue;
                }
                $comps[] = $group !== '' ? "$group: $value" : $value;
            }
            $extras = [];
            foreach (($snap['extras'] ?? []) as $e) {
                $en = trim((string) ($e['extra_name'] ?? $e['name'] ?? ''));
                if ($en === '') {
                    continue;
                }
                // [MULTISAUCE 2026-07-18] Name the generic "Sauce supplémentaire" with the
                // recovered sauce name(s) so the 2nd+ sauce is visible on the client ticket
                // (parity with the payment screen). Price-neutral — amount unchanged.
                $en = $this->symbolic->extraDisplayName($en, (string) ($oi->instruction ?? ''));
                $extras[] = [
                    'name' => $en,
                    'amount' => (float) ($e['line_total'] ?? $e['unit_price'] ?? 0),
                    // [GOAL #5 2026-10-02] « OFFERT » : la ligne reste visible à 0 € avec la mention.
                    'offered' => ! empty($e['offered']),
                    'quantity' => max(1, (int) ($e['quantity'] ?? 1)),
                ];
            }
            $addons = [];
            foreach (($snap['addons'] ?? []) as $a) {
                $an = trim((string) ($a['addon_name'] ?? $a['name'] ?? ''));
                if ($an === '') {
                    continue;
                }
                // [MENU-ROLE-CLIENT 2026-07-23] Transporte AUSSI le `role` du snapshot
                // (menu_full / menu_frites / menu_boisson). Sur la borne une formule = UN
                // seul addon « Menu (Frites + Boisson) » (item id 1) : le choix réel du client
                // (complet / frites seules / boisson seule) n'est porté QUE par le role, pas
                // par addon_name (identique pour les 3). renderClientItem() s'en sert pour un
                // libellé fidèle. Prix inchangé (line_total scellé, NF525).
                $addons[] = [
                    'name' => $an,
                    'amount' => (float) ($a['line_total'] ?? 0),
                    'role' => strtolower(trim((string) ($a['role'] ?? ''))),
                ];
            }
            $out[] = [
                'name' => $name,
                'qty' => max(1, (int) ($oi->quantity ?? 1)),
                'total' => (float) ($oi->total_price ?? 0),
                'comps' => $comps,
                'extras' => $extras,
                'addons' => $addons,
                'instruction' => trim((string) ($oi->instruction ?? '')),
            ];
        }

        return $out;
    }

    /**
     * One article block on the client ticket (VAZY-GOOD style) :
     *   "1  Tacos M ................ 9,40 EUR"
     *   "   Cordon Bleu, Fricadelle, Samouraï"     (compo + free crudités, compact)
     *   "   + Cheddar ............... 0,90 EUR"     (paid supplements, with price)
     */
    private function renderClientItem(array $line, int $w): string
    {
        $qty = (int) $line['qty'];
        $b = EscPosCommandBuilder::bold(true);
        // [TICKET-WIDTHSAFE] nom long → enroulé sous le prix (jamais tronqué), prix atomique.
        $b .= EscPosCommandBuilder::lineItemKV($qty.'  '.$line['name'], $this->money((float) $line['total']), $w);
        $b .= EscPosCommandBuilder::bold(false);
        if ($qty > 1 && (float) $line['total'] > 0) {
            $unit = round((float) $line['total'] / $qty, 2);
            $b .= EscPosCommandBuilder::textLine('   ('.$qty.' x '.$this->money($unit).')');
        }

        // Compo values (strip the "Group: " prefix) + free (0-price) extras → one compact line.
        $compo = [];
        foreach ($line['comps'] as $c) {
            $pos = mb_strpos($c, ': ');
            $compo[] = $pos !== false ? mb_substr($c, $pos + 2) : $c;
        }
        $paid = [];
        $offered = [];
        foreach ($line['extras'] as $e) {
            if (! empty($e['offered'])) {
                // Jamais fondue dans la compo : une ligne offerte doit se VOIR, avec « OFFERT ».
                $offered[] = $e;
            } elseif (($e['amount'] ?? 0) > 0) {
                $paid[] = $e;
            } else {
                $compo[] = $e['name'];
            }
        }
        if (! empty($compo)) {
            // Word-wrap with hanging indent so a long ingredient list never overflows
            // the printer width (e.g. 67-col compo on a 48-col SAGA would wrap raw).
            foreach (EscPosCommandBuilder::wrapIndented(implode(', ', $compo), $w, '   ') as $compoLine) {
                $b .= EscPosCommandBuilder::textLine($compoLine);
            }
        }
        foreach ($paid as $e) {
            $b .= EscPosCommandBuilder::lineItemKV('   + '.$e['name'], $this->money((float) $e['amount']), $w);
        }
        foreach ($offered as $e) {
            $qtyLabel = ((int) ($e['quantity'] ?? 1)) > 1 ? ' x'.(int) $e['quantity'] : '';
            $b .= EscPosCommandBuilder::lineItemKV('   + '.$e['name'].$qtyLabel, 'OFFERT', $w);
        }
        foreach ($line['addons'] as $a) {
            // [MENU-ROLE-CLIENT 2026-07-23] Pour un addon de formule (role menu_*), imprime un
            // libellé role-aware (« Menu Frites » / « Menu Boisson » / « Menu Frites + Boisson »)
            // au lieu du nom brut scellé « Menu (Frites + Boisson) » — IDENTIQUE pour les 3 choix,
            // ce qui affichait « menu frites+boisson » sur le ticket client d'une frite seule.
            // Miroir de KitchenTicketSymbolicFormatter::menuLine() (role→MENU/FRITES/BOISSON).
            // Tout autre addon (role vide/non-menu) garde son nom brut. Le PRIX reste le
            // line_total SCELLÉ (jamais recalculé) — on ne corrige QUE le libellé.
            $label = \App\Support\Order\MenuFormulaLabel::forAddon((string) ($a['role'] ?? ''), (string) $a['name']);
            if (($a['amount'] ?? 0) > 0) {
                $b .= EscPosCommandBuilder::lineItemKV('   + '.$label, $this->money((float) $a['amount']), $w);
            } else {
                foreach (EscPosCommandBuilder::wrapIndented('+ '.$label, $w, '   ') as $addonLine) {
                    $b .= EscPosCommandBuilder::textLine($addonLine);
                }
            }
        }
        // Note client assainie : on retire le nom-produit échoé, le blob de compo
        // (déjà affiché) et les lignes menu/sauce-frites (le menu est sa propre ligne).
        $note = $this->symbolic->cleanInstruction((string) ($line['instruction'] ?? ''), (string) $line['name']);
        foreach (array_filter(explode("\n", $note)) as $noteLine) {
            // [TICKET-WIDTHSAFE 2026-07-01] Wrap la note client (miroir de la cuisine) — une note
            // libre longue débordait la largeur (asymétrie client/cuisine relevée à l'audit).
            foreach (EscPosCommandBuilder::wrapIndented('** '.trim($noteLine), $w - 3, '   ') as $wrapped) {
                $b .= EscPosCommandBuilder::textLine('   '.$wrapped);
            }
        }

        return $b;
    }

    /**
     * [MENU-ROLE-CLIENT 2026-07-23] Libellé CLIENT d'un addon de formule d'après son `role`
     * de composition_snapshot. Sur la borne une formule = UN seul addon « Menu (Frites +
     * Boisson) » (item id 1) et le choix réel du client (complet / frites seules / boisson
     * seule) est porté UNIQUEMENT par le `role` (menu_full / menu_frites / menu_boisson),
     * pas par addon_name (identique pour les 3). Le ticket CUISINE décode déjà ce rôle
     * ({@see KitchenTicketSymbolicFormatter::menuLine()} → MENU / FRITES / BOISSON) ; ce
     * miroir donne au ticket CLIENT le même libellé fidèle, en clair FR :
     *   menu_frites                             → « Frites seules »
     *   menu_boisson                            → « Boisson seule »
     *   menu_full / menu_formule / autre menu_* → « Menu Frites + Boisson »
     * Rôle vide ou non-menu → '' (l'appelant garde alors le nom d'addon brut, ex. un
     * addon « drink »/upsell hors formule). N'affecte QUE le LIBELLÉ : le prix imprimé
     * reste le `line_total` scellé (déjà proratisé, NF525) — jamais recalculé ici.
     */
    private function menuClientLabel(string $role): string
    {
        // [LIBELLÉ-FORMULE 2026-11-02] Définition unique partagée avec l'écran de suivi et le ticket
        // à l'écran : « Menu Frites + Boisson » / « Frites seules » / « Boisson seule ».
        return \App\Support\Order\MenuFormulaLabel::forRole($role);
    }

    /** "0365678291" → "03 65 67 82 91" (French 10-digit); otherwise unchanged. */
    private function formatPhone(string $p): string
    {
        $digits = preg_replace('/\D+/', '', $p);
        if (strlen($digits) === 10 && $digits[0] === '0') {
            return trim(chunk_split($digits, 2, ' '));
        }

        return trim($p);
    }

    /** "27 juin 2026 23:49" — French long date without a locale dependency. */
    private function frenchDateTime($dt): string
    {
        if (! $dt) {
            return '';
        }
        $months = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $m = (int) $dt->format('n');

        return (int) $dt->format('j').' '.($months[$m] ?? '').' '.$dt->format('Y').' '.$dt->format('H:i');
    }

    /** @return array<int, array{label:string, amount:float, change:float}> */
    private function payments(BroadcastableOrder $order): array
    {
        // [SELF-AUDIT R3 P3 2026-07-05] Map alignée sur l'enum PosPaymentMethod (MOBILE_BANKING=3,
        // OTHER=4) + le reçu à l'écran (ReceiptComponent) — jamais un tender non-carte annoncé CARTE.
        $labels = [1 => 'Espèces', 2 => 'Carte', 3 => 'Mobile banking', 4 => 'Autre', 5 => 'Ticket Resto'];

        // [SYNC-BORNE 2026-06-30] COUNTER_DEFERRED (6) = commande borne Plan B PAS encore encaissée
        // (received=0, PENDING_COUNTER). Pas un règlement réel → [] pour que le ticket affiche
        // « ** A REGLER EN CAISSE ** ». confirmCounterPayment() posera ensuite le vrai mode.
        if ((int) ($order->pos_payment_method ?? 0) === \App\Enums\PosPaymentMethod::COUNTER_DEFERRED) {
            return [];
        }

        // [MP-02 2026-07-22 · ticket split-aveugle] Ventilation MULTI-TENDER : sur un paiement split
        // (plusieurs lignes order_payments), imprimer CHAQUE tranche (ex. ESPÈCES 11,00 / CARTE 4,50)
        // et non la seule méthode dominante (pos_payment_method) — sinon le règlement papier diverge du
        // total ET du reçu écran. Miroir de OrderDetailsResource::buildPaymentsBreakdown (SSOT écran +
        // posReceiptBuilder.js) → parité écran/papier. Relation préchargée honorée sans requête ; sinon
        // lecture DB uniquement si l'ordre est persisté (id), best-effort (repli synthétique en cas d'échec).
        if (method_exists($order, 'payments')) {
            $tranches = null;
            if ($order->relationLoaded('payments')) {
                $tranches = $order->payments;
            } elseif (($order->id ?? null)) {
                try {
                    $tranches = $order->payments()->get();
                } catch (\Throwable) {
                    $tranches = null;
                }
            }
            if ($tranches instanceof \Illuminate\Support\Collection && $tranches->isNotEmpty()) {
                return $tranches->map(function ($p) use ($labels) {
                    $mode = (int) ($p->mode ?? $p->method ?? $p->payment_method ?? 0);

                    return [
                        'label' => $labels[$mode] ?? ('Paiement '.$mode),
                        'amount' => (float) ($p->amount ?? 0),
                        // Rendu ESPÈCES uniquement (seul tender qui rend la monnaie), clampé ≥0.
                        'change' => $mode === \App\Enums\PosPaymentMethod::CASH
                            ? round(max(0.0, (float) ($p->change_amount ?? 0)), 2)
                            : 0.0,
                    ];
                })->values()->all();
            }
        }

        // Repli mono-tender (vente legacy sans lignes order_payments) : ligne synthétique unique.
        $method = $order->pos_payment_method ?? null;
        if ($method === null || $method === '') {
            return [];
        }
        // [DEEP-R2b 2026-07-15 / P2] pos_received_amount a default(0) : 0 n'est jamais un encaissement
        // réel → fallback total (sinon ticket fiscal « Carte : 0,00 € »).
        $amount = (float) ($order->pos_received_amount ?? 0) > 0
            ? (float) $order->pos_received_amount
            : (float) ($order->total ?? 0);
        // [F-TICKET-RENDU 2026-07-15 / P2] Rendu (ESPÈCES only) = reçu − total, clampé ≥0 (miroir écran).
        $change = ((int) $method === \App\Enums\PosPaymentMethod::CASH)
            ? round(max(0.0, $amount - (float) ($order->total ?? 0)), 2)
            : 0.0;

        return [[
            'label' => $labels[(int) $method] ?? ('Paiement '.$method),
            'amount' => $amount,
            'change' => $change,
        ]];
    }

    /**
     * [MP-04 2026-07-22] Ce reçu est-il celui d'un remboursement/miroir (RTN-) ? Miroir du SSOT
     * comptable {@see \App\Models\Order::isRealizedRevenueRow()} et du badge écran
     * ReceiptRemboursementMarker.vue (qui clé sur parent_order_id) : un miroir de contre-passation
     * NF525 est status=RETURNED avec un parent_order_id.
     */
    /**
     * Longueur maximale (octets) de l'URL encodée dans le QR. La commande `GS ( k` écrit la longueur sur un octet
     * (`EscPosCommandBuilder::qrCode`, `chr($len % 256)`) et le flux entier est ensuite transcodé en CP858 (`iconv //IGNORE`) :
     * un octet >= 0x80 serait supprimé et décalerait tout le symbole. 124 + 3 octets d'en-tête = 127 = 0x7F, la dernière
     * valeur sûre. Au-delà, on N'IMPRIME PAS de QR (plutôt qu'un QR faux).
     */
    public const QR_MAX_URL_BYTES = 124;

    /**
     * [LIVRAISON QR 2026-11-01] Bloc « REMISE LIVREUR » : le QR à usage unique que le livreur scanne à la porte.
     * Seulement pour une LIVRAISON de nos tournées dont un jeton peut être émis ; sinon chaîne vide. Ne lève JAMAIS :
     * imprimer le ticket ne doit pas dépendre du QR (panne de base, URL trop longue, imprimante sans `GS ( k` → le ticket sort).
     * Le QR est émis en octets BRUTS (jamais par `textLine`, qui retire 0x00-0x1F) puis suivi d'un saut de ligne qui le déclenche.
     * Le jeton n'est PAS imprimé en clair à côté : le papier ne porte que le QR.
     */
    private function deliveryHandoverQrBlock(BroadcastableOrder $order, int $w): string
    {
        try {
            // Interrupteur d'impression (config/delivery.php, défaut FAUX) : fermé = aucun octet de QR, AUCUN jeton créé.
            if (! (bool) config('delivery.handover.qr_print_enabled', false)) {
                return '';
            }
            if ((int) ($order->order_type ?? 0) !== \App\Enums\OrderType::DELIVERY
                || (int) ($order->id ?? 0) <= 0
                || $this->isRefundReceipt($order)
                || $this->isUberOrder($order)) {
                return '';
            }
            $url = app(\App\Services\Delivery\DeliveryHandoverService::class)->qrUrlForOrder((int) $order->id);
            if ($url === null) {
                return '';
            }
            if (strlen($url) > self::QR_MAX_URL_BYTES || preg_match('/[^\x20-\x7E]/', $url) === 1) {
                \Illuminate\Support\Facades\Log::warning('delivery.handover.qr_url_unprintable', ['order_id' => (int) $order->id, 'bytes' => strlen($url)]);

                return '';
            }

            $b = EscPosCommandBuilder::separator('-', $w);
            $b .= EscPosCommandBuilder::alignCenter();
            $b .= EscPosCommandBuilder::bold(true).EscPosCommandBuilder::textWrap('REMISE LIVREUR', $w).EscPosCommandBuilder::bold(false);
            $b .= EscPosCommandBuilder::textWrap('Livreur : scannez ce QR pour valider la remise.', $w);
            $b .= EscPosCommandBuilder::feed(1);
            $b .= EscPosCommandBuilder::qrCode($url, 6, 'M'); // octets bruts, jamais via textLine
            $b .= EscPosCommandBuilder::textLine('');          // déclenche l'impression du symbole stocké
            $b .= EscPosCommandBuilder::textWrap('QR a usage unique.', $w);

            return $b;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('delivery.handover.qr_block_failed', ['error' => $e->getMessage()]);

            return '';
        }
    }

    private function isRefundReceipt(BroadcastableOrder $order): bool
    {
        return (int) ($order->status ?? 0) === \App\Enums\OrderStatus::RETURNED
            && ($order->parent_order_id ?? null) !== null;
    }

    /**
     * [UBER-PHOTO 2026-08-10] Commande du canal Uber ? On lit `source_surface`, la colonne qui
     * porte déjà cette vérité pour l'écran de cuisine (vignette verte UBER) et pour la caisse.
     * Les deux portes d'entrée — webhook et ticket photographié — y écrivent la même valeur, donc
     * un seul test suffit et aucune ne peut être oubliée.
     */
    private function isUberOrder(BroadcastableOrder $order): bool
    {
        $surface = strtolower(trim((string) ($order->source_surface ?? '')));

        return $surface === 'uber_eats' || $surface === 'uber' || $surface === 'ubereats';
    }

    private function orderTypeLabel(BroadcastableOrder $order): string
    {
        return match ((int) ($order->order_type ?? 0)) {
            \App\Enums\OrderType::DELIVERY => 'Livraison',
            \App\Enums\OrderType::TAKEAWAY => 'À emporter',
            \App\Enums\OrderType::DINING_TABLE => 'Sur place',
            \App\Enums\OrderType::KIOSK => 'Commande borne',
            \App\Enums\OrderType::POS => 'Sur place',
            default => '',
        };
    }

    /**
     * Ventilation de la TVA par taux — mirror of OrderDetailsResource::buildTaxLines
     * (groupe par taux, base HT = total TTC ligne - TVA ligne).
     *
     * @return array<int, array{name:string, rate:string, ht:float, tax:float}>
     */
    private function taxLines(BroadcastableOrder $order): array
    {
        $groups = [];
        foreach (($order->orderItems ?? collect()) as $oi) {
            $rate = (string) (0 + (float) ($oi->tax_rate ?? 0));
            $name = (string) ($oi->tax_name ?? 'TVA');
            $type = (int) ($oi->tax_type ?? 0);
            // [AUDIT AVAL 2026-09-29 · P1] Par (type, taux) — plus par NOM. Les lignes
            // catalogue portent le nom de taxe du catalogue (« VAT » en base) et le
            // supplément libre « TVA 10% » (config) : même taux, deux groupes, et le
            // ticket imprimait DEUX lignes « TVA 10% : … » indiscernables (seul le taux
            // est imprimé, ligne ~205). Un ticket fiscal français ventile par TAUX.
            $key = $type.'|'.$rate;
            if (! isset($groups[$key])) {
                $groups[$key] = ['name' => $name, 'rate' => $rate, 'ht' => 0.0, 'tax' => 0.0];
            }
            $tax = (float) ($oi->tax_amount ?? 0);
            $ttc = (float) ($oi->total_price ?? 0);
            $groups[$key]['tax'] += $tax;
            $groups[$key]['ht'] += max(0.0, $ttc - $tax);
        }

        $groups = array_values(array_filter($groups, fn ($g) => $g['tax'] > 0));

        // [AUDIT P2-1] An order-level discount is NOT allocated back to per-line tax,
        // so the gross ventilation would overstate the VAT and not reconcile with the
        // (discounted) total. Prorate each rate by the net/gross ratio on the goods so
        // Σ(base HT + TVA) matches what the customer actually pays.
        $discount = (float) ($order->discount ?? 0);
        if ($discount > 0 && ! empty($groups)) {
            $gross = array_sum(array_map(fn ($g) => $g['ht'] + $g['tax'], $groups));
            if ($gross > 0) {
                $ratio = max(0.0, ($gross - $discount) / $gross);
                foreach ($groups as &$g) {
                    $g['ht'] = round($g['ht'] * $ratio, 2);
                    $g['tax'] = round($g['tax'] * $ratio, 2);
                }
                unset($g);
            }
        }

        return $groups;
    }

    private function money(float $v): string
    {
        // Owner: symbole € (pas « EUR ») sur la CAISSE — CP858 (page 19) contient € → encodé
        // correctement par encodeForPrinter. La BORNE (SK1-31) bascule sur « EUR » texte via
        // $this->moneySuffix quand aucune page de code € fiable n'est configurée (jamais de « ⌐ »).
        return number_format(round($v, 2), 2, ',', ' ').$this->moneySuffix;
    }

    private function encodingFor(int $codePage): string
    {
        return $codePage === 16 ? 'CP1252' : 'CP858';
    }
}
