<?php

namespace App\Services\Uber;

use App\Services\Hardware\KitchenTicketSymbolicFormatter;

/**
 * [UBER-PHOTO 2026-08-10 · owner] Range une OPTION lue sur un ticket Uber dans la bonne case de
 * la composition, pour que la cuisine la voie exactement comme une commande maison.
 *
 * LE PROBLÈME
 * -----------
 * Sur un ticket Uber, tout ce qui accompagne un produit arrive en vrac, sous forme de lignes de
 * texte : « Viande : Poulet mariné », « Sauce Algérienne », « Coca-Cola 33cl », « Supplément
 * Cheddar (+1,00 €) », « 2x Oignons frits », « Sans oignons ». Le ticket cuisine et l'écran KDS,
 * eux, attendent une STRUCTURE : les viandes et les sauces vont dans la ligne symbolique, les
 * crudités se replient en « STO », les boissons ont leur propre ligne, les suppléments payants
 * restent écrits EN TOUTES LETTRES.
 *
 * L'owner l'a formulé exactement ainsi : « tout traduire en symbole comme il faut, SAUF les
 * suppléments — ça va être complet, les boissons, etc. » C'est déjà, mot pour mot, le
 * comportement du ticket cuisine maison. Il n'y a donc rien à réinventer : il suffit de déposer
 * chaque option lue dans la case que la cuisine lit déjà.
 *
 * LA RÈGLE DE DÉCISION
 * --------------------
 * 1. Une ÉTIQUETTE explicite sur la ligne gagne toujours (« Sauce : … », « Viande : … »). C'est
 *    l'information la plus fiable du ticket : elle vient du menu Uber, pas d'une devinette.
 * 2. Sinon on interroge les tables de la CUISINE elle-même (viandes, crudités, boissons). Ces
 *    tables sont la référence unique du projet — en réutiliser une copie serait la garantie
 *    d'une divergence le jour où l'owner ajoute une sauce.
 * 3. Ce qui n'est reconnu par personne devient un SUPPLÉMENT écrit en toutes lettres. C'est le
 *    repli le plus sûr : le cuisinier lit le texte d'origine et décide lui-même, au lieu de voir
 *    un symbole faux — ou pire, de ne rien voir du tout.
 *
 * Jamais d'invention : une option non reconnue n'est jamais RECLASSÉE en produit du catalogue.
 */
final class UberTicketOptionClassifier
{
    public const VIANDE = 'viande';
    public const SAUCE = 'sauce';
    /**
     * La sauce qui accompagne les FRITES est un canal à part, et c'est une distinction qui se
     * mange : rangée avec les sauces du produit, un « Sauce frites : Ketchup » ferait mettre du
     * ketchup DANS le tacos. La cuisine l'affiche à sa place, sur la ligne du menu (« MENU : KTP »).
     */
    public const SAUCE_FRITES = 'sauce_frites';
    public const SUPPORT = 'support';
    public const CRUDITE = 'crudite';
    public const BOISSON = 'boisson';
    public const MENU = 'menu';
    /** Frites servies en accompagnement, hors formule — une portion de plus au bain de friture. */
    public const FRITES = 'frites';
    public const SUPPLEMENT = 'supplement';
    /**
     * [RETRAIT 2026-08-12] Un RETRAIT : « Sans oignons », « Pas de sauce », « Retirer : Tomate ».
     *
     * Nos canaux maison sont ADDITIFS — on ne coche pas « oignons », donc il n'y en a pas ; le mot
     * « sans » n'y existe même pas. Le ticket Uber, lui, s'écrit en NÉGATIF. Sans cette case, la
     * table des crudités trouvait « oignon » dans « Sans oignons » et le repliait en garniture :
     * la cuisine lisait « O » et en mettait, à quelqu'un qui venait EXPRESSÉMENT de les refuser.
     * Mesuré en production sur une vraie photo : `CHEESE BURGER | O`.
     */
    public const RETRAIT = 'retrait';
    /**
     * [SAUCES FRITES UBER 2026-11-20 · owner] Un DESSERT pris avec le produit (« Dessert : Tiramisu »).
     * Il ne se prépare pas au poste du sandwich : la cuisine le lit en bas du ticket, avec les
     * boissons, « pour qu'on n'oublie pas ». Rangé en supplément, il se perdait sous le produit.
     */
    public const DESSERT = 'dessert';

    public function __construct(
        private readonly KitchenTicketSymbolicFormatter $formatter = new KitchenTicketSymbolicFormatter,
    ) {
    }

    /**
     * Analyse une ligne d'option brute.
     *
     * `etiquette` = la rubrique lue devant la valeur (« sauce », « supplements »…, normalisée), vide
     * sinon : le mapper en a besoin pour ne pas ranger aux frites une sauce PAYANTE du sandwich.
     *
     * @return array{kind: string, label: string, quantity: int, price: float, raw: string, etiquette: string}
     */
    public function classify(string $raw): array
    {
        $raw = trim($raw);
        $reste = $raw;

        // (1) Quantité en tête : « 2x Cheddar », « 2 × Cheddar », « x2 Cheddar ».
        $quantity = 1;
        if (preg_match('/^\s*(\d{1,2})\s*[x×]\s*(.+)$/iu', $reste, $m)) {
            $quantity = max(1, (int) $m[1]);
            $reste = trim($m[2]);
        } elseif (preg_match('/^\s*[x×]\s*(\d{1,2})\s+(.+)$/iu', $reste, $m)) {
            $quantity = max(1, (int) $m[1]);
            $reste = trim($m[2]);
        }

        // (2) Prix en fin de ligne : « (+1,00 €) », « +1.00€ », « 1,00 € ». Un prix > 0 est le
        //     signe le plus net d'un supplément payant — Uber ne chiffre pas les choix inclus.
        $price = 0.0;
        if (preg_match('/[(\[]?\s*\+?\s*(?:€|EUR)?\s*(\d+[.,]\d{1,2})\s*(?:€|EUR)?\s*[)\]]?\s*$/u', $reste, $m)) {
            $price = (float) str_replace(',', '.', $m[1]);
            // Retrait par LONGUEUR, pas par recherche : le motif est ancré en FIN de chaîne, et
            // un `mb_strpos` couperait à la PREMIÈRE occurrence si le même montant apparaissait
            // plus tôt dans le libellé — amputant le nom du produit au passage.
            $reste = trim(mb_substr($reste, 0, mb_strlen($reste) - mb_strlen($m[0])));
            $reste = trim($reste, " \t-–—:•·");
        }

        // (3) Étiquette de groupe en tête : « Sauce : Algérienne », « Choix de viande - Poulet ».
        $etiquette = '';
        if (preg_match('/^([\p{L}\s\'’()]{2,40}?)\s*[:：]\s*(.+)$/u', $reste, $m)) {
            $etiquette = $this->norm($m[1]);
            $reste = trim($m[2]);
        }

        $label = trim($reste, " \t-–—:•·");
        if ($label === '') {
            // Une ligne réduite à son étiquette (« Sauce : ») n'apporte rien — on rend le brut
            // en supplément pour que le cuisinier voie quand même le texte d'origine.
            return ['kind' => self::SUPPLEMENT, 'label' => $raw, 'quantity' => $quantity, 'price' => $price, 'raw' => $raw, 'etiquette' => $etiquette];
        }

        $kind = $this->kindFromLabel($etiquette, $label, $price);

        return ['kind' => $kind, 'label' => $label, 'quantity' => $quantity, 'price' => $price, 'raw' => $raw, 'etiquette' => $etiquette];
    }

    /**
     * Le client refuse-t-il quelque chose ?
     *
     * La négation n'est reconnue qu'en TÊTE de libellé, jamais au milieu : « Sauce sans gluten »
     * est le nom d'un produit qu'on ajoute, pas un retrait. Un `str_contains('sans')` aurait
     * supprimé la sauce demandée — l'erreur inverse, aussi fausse.
     */
    private function estRetrait(string $etiquette, string $valeur): bool
    {
        if ($etiquette !== '' && preg_match('/^(retir|enlev|supprim|sans|no|remove|without)/u', $etiquette)) {
            return true;
        }

        // « RETIRER OIGNONS », « ENLEVER TOMATE » (sans deux-points) sont aussi des refus.
        return $this->ditLeRefus($valeur);
    }

    /** La valeur porte-t-elle elle-même la négation (« Sans oignons »), sans besoin de son étiquette ? */
    public function ditLeRefus(string $valeur): bool
    {
        return (bool) preg_match('/^(sans|pas\s+d[eu\']|no|without|w\/o|retir\w*|enlev\w*|supprim\w*)\b/u', $this->norm($valeur));
    }

    /** Décide la case, étiquette d'abord, tables de la cuisine ensuite. */
    private function kindFromLabel(string $etiquette, string $valeur, float $price): string
    {
        // ── (0) Un REFUS n'est jamais un composant, et se teste AVANT tout le reste.
        // L'ordre n'est pas cosmétique : « Sans oignons » contient « oignons », donc n'importe
        // quelle table interrogée d'abord l'attraperait et transformerait le refus en ajout.
        if ($this->estRetrait($etiquette, $valeur)) {
            return self::RETRAIT;
        }

        $parEtiquette = $etiquette !== '' ? $this->kindParEtiquette($etiquette, $valeur, $price) : null;
        $parTable = $this->kindParTable($valeur, $price);
        if ($parEtiquette === null) {
            return $parTable;
        }

        // [SAUCES FRITES UBER 2026-11-20 · relecture adverse] L'étiquette vient souvent d'un TITRE DE
        // RUBRIQUE posé sur les choix qui le suivent. Qu'un titre soit mal lu (« BOISSON » absent de
        // la photo) et le Coca suivant porterait « SAUCE » : il partirait DANS le sandwich. Quand les
        // tables de la cuisine reconnaissent sans ambiguïté une boisson, un dessert, une viande ou une
        // sauce, la nature du choix l'emporte sur l'étiquette. Seule exception : entre les deux
        // canaux de sauce, c'est l'étiquette qui dit à qui va la sauce (produit ou frites).
        if (in_array($parTable, [self::BOISSON, self::DESSERT, self::VIANDE, self::SAUCE, self::MENU, self::FRITES, self::SUPPORT, self::CRUDITE], true)
            && $parTable !== $parEtiquette) {
            if ($parTable === self::SAUCE && $parEtiquette === self::SAUCE_FRITES) {
                return self::SAUCE_FRITES;
            }

            return $parTable;
        }

        // [RIEN DE PERDU 2026-12-16] Un titre ne transforme en CODE que ce que la cuisine reconnaît. Un texte
        // inconnu sous SAUCE, VIANDE, PAIN, CRUDITÉS ou SAUCE FRITES (allergie, « bien cuit », Tortilla,
        // Cheddar…) devenait « ALL », « BIE » ou disparaissait : il s'écrit désormais en toutes lettres.
        if ($parTable === self::SUPPLEMENT
            && in_array($parEtiquette, [self::SAUCE, self::VIANDE, self::SUPPORT, self::CRUDITE, self::SAUCE_FRITES], true)
            && ! (in_array($parEtiquette, [self::SAUCE, self::SAUCE_FRITES], true) && $this->estSauceDeLaCarte($valeur))) {
            return self::SUPPLEMENT;
        }

        return $parEtiquette;
    }

    /**
     * Une sauce de NOTRE carte (`config/pos_sauces.php`, la liste officielle) que la table des symboles ignore —
     * « Américaine ». « Sans sauce » n'en est pas une : il s'écrit en toutes lettres.
     */
    private function estSauceDeLaCarte(string $valeur): bool
    {
        $v = trim((string) preg_replace('/^sauce\s+/u', '', $this->norm($valeur)));
        foreach ((array) config('pos_sauces.catalog', []) as $sauce) {
            if (($sauce['key'] ?? '') === 'sans_sauce') {
                continue;
            }
            foreach ((array) ($sauce['aliases'] ?? []) as $alias) {
                if ($v === trim((string) preg_replace('/^sauce\s+/u', '', $this->norm((string) $alias)))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Case désignée par une étiquette reconnue, null si l'étiquette ne dit rien d'utile. */
    private function kindParEtiquette(string $etiquette, string $valeur, float $price): ?string
    {
        // ── (1) Étiquette explicite : l'information la plus fiable du ticket.
        // AVANT « sauce » tout court : « Sauce frites » n'est pas la sauce du produit.
        // [SAUCES FRITES UBER 2026-11-20] Toutes les façons dont un titre de rubrique désigne les
        // frites : « SAUCE FRITES », « SAUCES FRITES », « SAUCE POUR VOS FRITES », « FRITES » (le
        // choix sous ce titre est leur sauce), « DIP ». « SAUCES » seul reste la sauce du produit.
        if ($this->etiquetteDesFrites($etiquette)) {
            // Sous le titre « FRITES », seule une SAUCE est la sauce des frites ; une taille
            // (« Grande ») reste la portion à plonger.
            if (preg_match('/^\s*frites?\s*$/u', $etiquette) && $this->formatter->knownSauceSymbol($valeur) === '') {
                return preg_match('/^(grande?|petite?|maxi|xl|\d+)?\s*(frites?)?$/u', $this->norm($valeur)) ? self::FRITES : self::SUPPLEMENT;
            }

            return self::SAUCE_FRITES;
        }
        if (preg_match('/dessert/u', $etiquette)) {
            return self::DESSERT;
        }
        if (preg_match('/viande|meat|proteine/u', $etiquette)) {
            return self::VIANDE;
        }
        if (preg_match('/sauce/u', $etiquette)) {
            return self::SAUCE;
        }
        if (preg_match('/pain|galette|support|base|bread/u', $etiquette)) {
            return self::SUPPORT;
        }
        if (preg_match('/crudite|garniture|legume|salade/u', $etiquette)) {
            // Une crudité PAYANTE sous le titre CRUDITÉS reste un supplément écrit en toutes
            // lettres : sans titre, les tables la rangeaient déjà ainsi (règle « crudités
            // payantes réellement servies », 2026-11-11). Le titre ne doit pas la replier en STO.
            return $price > 0 ? self::SUPPLEMENT : self::CRUDITE;
        }
        if (preg_match('/boisson|drink|soda/u', $etiquette)) {
            return self::BOISSON;
        }
        if (preg_match('/menu|formule|accompagnement/u', $etiquette)) {
            // « Accompagnement : Frites » = la part frites d'une formule ; « Accompagnement :
            // Salade » n'en est pas une. On ne décide donc que sur la VALEUR.
            if ($this->estFormuleAvecFrites($valeur)) {
                return self::MENU;
            }

            // « ACCOMPAGNEMENT : Grande frites » = des frites à plonger, comme sans titre.
            return preg_match('/^(grande?|petite?|maxi|xl|\d+)?\s*frites?(\s+seules?)?$|^avec\s+(des\s+)?frites?$/u', $this->norm($valeur))
                ? self::FRITES
                : self::SUPPLEMENT;
        }
        // « supplement / extra / option / ajout » : un supplément peut malgré tout être une
        // viande ou une sauce identifiable — la cuisine préfère « + Viande : Poulet » reconnu
        // qu'un texte opaque. Les tables tranchent ; comme une étiquette inconnue.

        return null;
    }

    /** ── (2) Tables de la CUISINE — référence unique du projet. */
    private function kindParTable(string $valeur, float $price): string
    {
        // « Sauce frites Ketchup » sans deux-points reste une sauce frites : on teste le libellé
        // entier avant tout le reste, sinon la table des sauces l'attraperait comme sauce produit.
        if (preg_match('/\bsauce\s*(pour\s*(les\s*)?)?frites?\b/u', $this->norm($valeur))) {
            return self::SAUCE_FRITES;
        }
        // Frites en accompagnement, hors formule (« Frites », « Grande frites »). Testé AVANT les
        // tables : c'est du travail au bain de friture, pas un supplément à recopier.
        if (preg_match('/^(grande?|petite?|maxi|xl|\d+)?\s*frites?(\s+seules?)?$|^avec\s+(des\s+)?frites?$/u', $this->norm($valeur))) {
            return self::FRITES;
        }
        // « SUPPLÉMENT FROMAGE » resté en capitales : écrit en entier, jamais transformé en sauce « FRO ».
        if ($valeur === mb_strtoupper($valeur, 'UTF-8') && preg_match('/^supplement\b/u', $this->norm($valeur))) {
            return self::SUPPLEMENT;
        }
        if ($this->formatter->meatSymbol($valeur) !== '') {
            return self::VIANDE;
        }
        if ($this->formatter->knownSauceSymbol($valeur) !== '') {
            return self::SAUCE;
        }
        if ($this->formatter->cruditeSymbol($valeur) !== '' && $price <= 0) {
            // Une crudité PAYANTE (« Oignons frits 0,90 € ») n'est pas une garniture : c'est un
            // supplément, et le ticket cuisine le distingue déjà ainsi. Même règle ici.
            return self::CRUDITE;
        }
        if ($this->estFormuleAvecFrites($valeur)) {
            return self::MENU;
        }
        // « Menu » / « En menu » choisi seul (choix « seul ou en menu ») = la formule complète.
        if (preg_match('/^(en\s+)?(menus?|formules?)(\s+complete?)?$/u', $this->norm($valeur))) {
            return self::MENU;
        }
        if ($this->formatter->isDrinkItem($valeur)) {
            return self::BOISSON;
        }
        if ($this->formatter->isDessertItem($valeur)) {
            return self::DESSERT;
        }
        // « Galette pommes de terre » est un supplément payé, pas le pain du sandwich : elle disparaissait.
        if (preg_match('/\b(pain|galette)\b/u', $this->norm($valeur)) && ! preg_match('/pommes? de terre/u', $this->norm($valeur))) {
            return self::SUPPORT;
        }

        // ── (3) Repli sûr : écrit en toutes lettres, le cuisinier lit le texte d'origine.
        return self::SUPPLEMENT;
    }

    /**
     * Une formule qui comprend des FRITES ? C'est la seule forme de menu qui change le travail de
     * la cuisine (une portion de plus au bain de friture). « Menu », « Formule », « Frites +
     * Boisson » — dans tous les cas il faut que les frites soient nommées, sinon ce n'est qu'une
     * boisson qu'on aurait rangée au mauvais endroit.
     */
    private function estFormuleAvecFrites(string $valeur): bool
    {
        $n = $this->norm($valeur);

        return (bool) preg_match('/\bfrites?\b/u', $n)
            && (bool) preg_match('/\bmenu\b|\bformule\b|\bboisson\b|\+/u', $n);
    }

    /** Un titre de rubrique qui désigne les FRITES (et donc leur sauce). */
    private function etiquetteDesFrites(string $etiquette): bool
    {
        return (bool) preg_match('/(sauces?|dips?).*\bfrites?\b|\bfrites?\b.*(sauces?|dips?)|^\s*dips?\s*$|^\s*frites?\s*$/u', $etiquette);
    }

    private function norm(string $s): string
    {
        return mb_strtolower(trim(\Illuminate\Support\Str::ascii($s)));
    }
}
