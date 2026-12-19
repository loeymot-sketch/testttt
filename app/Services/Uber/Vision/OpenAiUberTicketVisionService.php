<?php

namespace App\Services\Uber\Vision;

use App\Services\Uber\UberTicketRubriques;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * [UBER-PHOTO 2026-08-10 · owner] Lecture réelle du ticket Uber par un modèle de vision.
 *
 * Même famille que {@see \App\Services\Purchasing\Vision\OpenAiInvoiceVisionService} — même clé,
 * même config `services.openai`, même discipline : appel via `Http::` (donc entièrement simulable
 * par `Http::fake()`, aucun réseau en test), `temperature 0`, réponse contrainte en JSON.
 *
 * CE QUE LE PROMPT INTERDIT, ET POURQUOI
 * --------------------------------------
 * Un lecteur de ticket qui « complète » est bien pire qu'un lecteur qui laisse un trou : une
 * sauce inventée part en cuisine sans que personne ne s'en aperçoive, alors qu'un trou saute aux
 * yeux de l'humain qui valide. Le prompt exige donc de recopier ce qui est ÉCRIT, de laisser vide
 * ce qui est illisible, et de ne JAMAIS traduire un produit vers un autre nom que celui du ticket.
 * La mise en correspondance avec le catalogue se fait ensuite côté serveur, sur des règles
 * vérifiables — pas dans la tête du modèle.
 *
 * FAIL-CLOSED : sans clé, on lève une exception explicite. Le binding évite ce cas en amont
 * (doublure locale) ; c'est une seconde barrière si quelqu'un instancie cette classe directement.
 *
 * Domaine NEUF, ADDITIF, HORS NF525.
 */
class OpenAiUberTicketVisionService implements UberTicketVisionContract
{
    /**
     * Le ticket Uber est en FRANÇAIS et le restaurant est « Le Cayenne » : le prompt le dit, sinon
     * le modèle « corrige » les noms de produits vers des équivalents génériques.
     */
    private const PROMPT = <<<'TXT'
Tu lis le TICKET DE COMMANDE d'une plateforme de livraison (Uber Eats) photographié dans un
restaurant français. Plusieurs images peuvent composer UN SEUL ticket : lis-les dans l'ordre et
rends UNE seule commande, sans répéter une ligne vue sur deux photos qui se chevauchent.

Réponds en JSON STRICT, un objet unique de la forme :
{"texte_lu":[string],"customer_name":string,"display_id":string,"order_type":string,
 "items":[{"title":string,"quantity":number,"options":[string],"note":string}],
 "total":number}

AVANT TOUT : remplis d'abord texte_lu en recopiant, ligne par ligne, le texte réellement VISIBLE sur
les images. S'il n'y a aucun texte de ticket lisible (image unie, noire, floue, autre objet), réponds
exactement {"texte_lu":[],"customer_name":"","display_id":"","order_type":"","items":[]} et RIEN d'autre.
Les noms cités en exemple dans cette consigne ne sont PAS sur le ticket : ne les rends que si tu les LIS.

Règles impératives :
- customer_name = le prénom/nom du CLIENT écrit sur la commande. Vide si absent.
- display_id = le numéro/code de commande affiché sur le ticket. Vide si absent.
- order_type = "delivery" si livraison, "pickup" si retrait au comptoir, sinon "".
- title = le nom du produit RECOPIÉ MOT POUR MOT depuis le ticket. Ne traduis pas, ne corrige
  pas, ne remplace pas par un produit approchant.
- quantity = le nombre d'exemplaires de cette ligne. ATTENTION : le ticket l'écrit EN TÊTE de la
  ligne produit, sous la forme « 2 x Cheese Burger ». Ce nombre va dans quantity, et le title ne
  le garde pas. L'oublier fait manquer un plat au client : c'est l'erreur la plus grave possible.
  Ne le confonds pas avec les « 1x » des lignes d'options en dessous, qui décrivent les choix.
  1 seulement si aucun nombre n'est écrit devant le produit.
- options = la liste des choix/suppléments/sauces/boissons imprimés SOUS le produit, un par
  entrée, recopiés tels quels.
- Les titres de RUBRIQUE en capitales (PAIN, SAUCE, CRUDITÉS, BOISSON, SUPPLÉMENTS, VIANDE,
  SAUCE FRITES, DESSERT…) ne sont PAS des produits : ils annoncent les options du produit écrit
  AU-DESSUS. Ne crée jamais une ligne d'items pour eux. Recopie CHAQUE titre de rubrique DANS
  options, tel qu'il est imprimé et à sa place, juste avant les choix qu'il annonce (ex. "SAUCE",
  "1x Algérienne", "1x Harissa", "SAUCE FRITES", "1x Ketchup") : c'est lui qui dit si une sauce
  va dans le sandwich ou avec les frites.
- note = l'instruction libre du client pour cette ligne ("sans oignons"...). Vide si absente.
- total = le montant total du ticket en euros, ou omets le champ si tu ne le lis pas.
- N'INVENTE RIEN. Un champ illisible se laisse VIDE. Une ligne illisible se laisse hors du
  tableau plutôt que devinée.
TXT;

    /**
     * [RUBRIQUES 2026-08-12] Un en-tête de rubrique n'est pas un produit.
     *
     * Le ticket Uber range les choix sous des titres en capitales — PAIN, SAUCE, CRUDITÉS,
     * BOISSON, SUPPLÉMENTS. Sur une VRAIE commande (7B9F2, BOUDJEMA), la lecture en a fait des
     * LIGNES DE PRODUIT à part entière : la cuisine recevait « CRU | TO », « SUP + Chéddar » et
     * une ligne « Menu (Frites + Boisson) » née du seul mot « Boisson » — trois plats fantômes
     * pour une commande qui n'en comptait qu'un. Deux lectures du MÊME ticket ont donné des
     * structures différentes : la consigne ne suffit pas, il faut une garde déterministe.
     *
     * On replie donc la rubrique sur le produit qui la précède : son titre disparaît (il ne porte
     * aucune information), ses options rejoignent celles du produit — donc RIEN n'est perdu, ni
     * la sauce, ni la boisson, ni le supplément payé.
     *
     * Sans produit au-dessus, on ne replie pas : mieux vaut une ligne étrange et VISIBLE, que le
     * personnel corrigera à l'écran, qu'un choix client silencieusement supprimé.
     *
     * @param  list<array{title: string, quantity: int, options: list<string>, note: string}>  $items
     * @return list<array{title: string, quantity: int, options: list<string>, note: string}>
     */
    private static function replierLesRubriques(array $items): array
    {
        $sortie = [];

        foreach ($items as $item) {
            // [SAUCES FRITES UBER 2026-11-20] « SAUCE FRITES » lu comme un article est aussi une
            // rubrique ; et ses choix gardent son nom en étiquette, sinon le Ketchup des frites
            // rejoindrait les sauces du sandwich (voir UberTicketRubriques).
            $estRubrique = UberTicketRubriques::estArticleRubrique((string) $item['title'], $item['options'] !== []);

            if ($estRubrique && $sortie !== []) {
                $dernier = count($sortie) - 1;
                $titreRubrique = mb_strtoupper(trim((string) $item['title']), 'UTF-8');
                foreach (UberTicketRubriques::attacher(array_merge([$titreRubrique], $item['options'])) as $o) {
                    $sortie[$dernier]['options'][] = $o;
                }
                if (($item['note'] ?? '') !== '') {
                    $sortie[$dernier]['note'] = trim($sortie[$dernier]['note'].' '.$item['note']);
                }

                continue;
            }

            $sortie[] = $item;
        }

        return $sortie;
    }

    public function driverName(): string
    {
        return 'openai';
    }

    public function readTicket(array $photoPaths): array
    {
        $key = (string) config('services.openai.key', '');

        if ($key === '') {
            throw new RuntimeException(
                'Lecture Uber indisponible : OPENAI_API_KEY absente. '
                .'Le binding doit retomber sur MockUberTicketVisionService en l\'absence de clé.'
            );
        }

        $images = [];
        foreach ($photoPaths as $path) {
            $encoded = $this->encodeImage((string) $path);
            if ($encoded !== null) {
                $images[] = ['type' => 'image_url', 'image_url' => ['url' => $encoded]];
            }
        }

        if ($images === []) {
            Log::warning('[UberTicketVision] aucune photo lisible, extraction abandonnée', ['paths' => $photoPaths]);

            return self::emptyTicket();
        }

        // [LECTEUR EN PANNE 2026-12-06 · propriétaire « toujours ticket illisible alors que c'est bien lisible »]
        // Le 2026-12-05, le fournisseur a retiré le modèle configuré (404 « no longer available ») : chaque scan
        // rendait un ticket VIDE, affiché « Ticket illisible — reprenez la photo ». Le personnel reprenait des
        // photos parfaites pour rien. Désormais : on essaie les modèles de secours dans l'ordre, et si AUCUN ne
        // répond, on lève une erreur qui dit la vérité (le lecteur est en panne, pas la photo).
        // [LECTEUR 2026-12-16 · propriétaire « ticket uber tjr ne se lise pas »] Une réponse 200 n'est pas une
        // lecture : contenu vide, texte libre ou JSON coupé font essayer le modèle suivant. Le temps
        // total est borné pour que la tablette reçoive une réponse avant la coupure du serveur web (60 s).
        $fin = microtime(true) + (int) config('services.openai.budget', 50);
        $erreurs = [];
        foreach (self::modeles() as $rang => $modele) {
            $reste = (int) floor($fin - microtime(true));
            if ($rang > 0 && $reste < 5) {
                $erreurs[] = 'temps de lecture épuisé';
                break;
            }

            try {
                $response = Http::withToken($key)
                    ->timeout(max(5, min((int) config('services.openai.timeout', 30), $reste)))
                    ->acceptJson()
                    ->post(rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/').'/chat/completions', [
                        'model' => $modele,
                        'temperature' => 0,
                        // Sans plafond, le fournisseur réserve la réponse MAXIMALE du modèle et refuse (402)
                        // dès que le crédit restant ne la couvre pas. 8000 laisse large à un long ticket.
                        'max_tokens' => 8000,
                        'response_format' => ['type' => 'json_object'],
                        'messages' => [[
                            'role' => 'user',
                            'content' => array_merge([['type' => 'text', 'text' => self::PROMPT]], $images),
                        ]],
                    ]);
            } catch (\Throwable $e) {
                Log::warning('[UberTicketVision] appel impossible', ['model' => $modele, 'error' => $e->getMessage()]);
                $erreurs[] = $modele.' : '.mb_substr($e->getMessage(), 0, 120);

                continue;
            }

            if (! $response->successful()) {
                $detail = mb_substr((string) ($response->json('error.message') ?? ''), 0, 120);
                Log::warning('[UberTicketVision] réponse non-2xx', ['model' => $modele, 'status' => $response->status(), 'error' => $detail]);
                $erreurs[] = $modele.' : erreur '.$response->status().($detail !== '' ? ' ('.$detail.')' : '');

                continue;
            }

            $decoded = self::decoder((string) $response->json('choices.0.message.content', ''));
            if ($decoded === null) {
                Log::warning('[UberTicketVision] réponse incompréhensible', ['model' => $modele]);
                $erreurs[] = $modele.' : réponse incompréhensible';

                continue;
            }

            // « Zéro ligne » proprement dit est DÉFINITIF : demander un second avis sur une image sans texte,
            // c'est inviter un autre modèle à inventer une commande (constaté le 2026-12-16).
            return self::normalize($decoded);
        }

        throw new RuntimeException(self::PANNE_LECTEUR.' — '.implode(' ; ', $erreurs));
    }

    /** Le JSON du ticket, même entouré de balises de code ou d'une phrase. Null s'il est absent ou coupé. */
    private static function decoder(string $contenu): ?array
    {
        $debut = strpos($contenu, '{');
        $dernier = strrpos($contenu, '}');
        if ($debut === false || $dernier === false) {
            return null;
        }
        $decoded = json_decode(substr($contenu, $debut, $dernier - $debut + 1), true);

        if (! is_array($decoded) || ! array_key_exists('items', $decoded)) {
            return null;
        }

        // Des lignes « lues » sur une image où aucun texte n'a été recopié sont inventées : rien n'en est gardé.
        if (($decoded['texte_lu'] ?? null) === []) {
            return ['items' => []];
        }

        return $decoded;
    }

    /**
     * Début du message d'erreur quand le LECTEUR ne répond pas (jamais la photo). L'écran de capture s'en sert
     * pour ne pas dire « ticket illisible » à tort.
     */
    public const PANNE_LECTEUR = 'Le lecteur automatique ne répond pas, la photo n\'est pas en cause';

    /**
     * Secours INTÉGRÉS par fournisseur : la lecture ne doit pas dépendre d'une ligne ajoutée au `.env` de
     * production. Retenus le 2026-12-16 : 5 images sans texte refusées et 5 tickets d'épreuve lus, chacun.
     */
    private const SECOURS_PAR_HOTE = [
        'openrouter.ai' => ['google/gemini-3.8-flash', 'openai/gpt-4o-mini'],
        'api.openai.com' => ['gpt-4o-mini'],
    ];

    /** Modèles qui INVENTENT une commande sur une image sans texte (4 fois sur 5) : écartés, même réglés. */
    private const MODELES_ECARTES = ['openai/gpt-4.1-mini', 'gpt-4.1-mini'];

    /**
     * Modèle principal, puis secours réglés (`OPENAI_VISION_FALLBACK_MODELS`, séparés par des virgules),
     * puis secours intégrés du fournisseur — sans doublon ni vide.
     *
     * @return list<string>
     */
    public static function modeles(): array
    {
        $secours = config('services.openai.fallback_models', []);
        if (is_string($secours)) {
            $secours = explode(',', $secours);
        }

        $hote = (string) parse_url((string) config('services.openai.base_url', 'https://api.openai.com/v1'), PHP_URL_HOST);

        $liste = array_merge(
            [(string) config('services.openai.model', 'gpt-4o-mini')],
            (array) $secours,
            self::SECOURS_PAR_HOTE[$hote] ?? []
        );

        $liste = array_filter(array_map(static fn ($m): string => trim((string) $m), $liste), static fn (string $m): bool => $m !== '');

        return array_values(array_unique(array_diff($liste, self::MODELES_ECARTES)));
    }

    /** Encode une photo en data-URI base64. Null si illisible — jamais d'exception ici. */
    private function encodeImage(string $photoPath): ?string
    {
        if (! is_file($photoPath) || ! is_readable($photoPath)) {
            return null;
        }

        $bytes = @file_get_contents($photoPath);
        if ($bytes === false) {
            return null;
        }

        $mime = function_exists('mime_content_type')
            ? (mime_content_type($photoPath) ?: 'image/jpeg')
            : 'image/jpeg';

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    /**
     * Ramène TOUTE réponse — y compris une réponse mal formée — à la forme du contrat. Partagée
     * avec la doublure locale : les deux pilotes rendent rigoureusement la même structure, sinon
     * les tests en doublure ne prouveraient rien du chemin réel.
     *
     * @param  mixed  $decoded
     * @return array{customer_name: string, display_id: string, order_type: string, items: array<int, array{title: string, quantity: int, options: array<int,string>, note: string}>, total: float|null}
     */
    public static function normalize($decoded): array
    {
        if (! is_array($decoded)) {
            return self::emptyTicket();
        }

        $items = [];
        foreach ((array) ($decoded['items'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }
            $title = trim((string) ($line['title'] ?? $line['name'] ?? ''));
            if ($title === '') {
                continue; // une ligne sans nom n'est pas une ligne : on ne la devine pas.
            }
            $options = [];
            foreach ((array) ($line['options'] ?? []) as $opt) {
                $opt = trim((string) (is_array($opt) ? ($opt['title'] ?? $opt['name'] ?? '') : $opt));
                if ($opt === '') {
                    continue;
                }
                $options[] = $opt;
            }
            // [RUBRIQUES 2026-08-12] Un en-tête SEUL n'est pas un choix du client. Mesuré sur la
            // commande réelle E63F5 : la lecture rendait « PAIN », « SAUCE », « CRUDITÉS »,
            // « BOISSON » en plus de leurs valeurs, et la cuisine recevait « + SAUCE + CRUDITÉS »
            // — deux suppléments fantômes par ligne, à côté des vrais.
            // [SAUCES FRITES UBER 2026-11-20 · owner] … mais il dit à QUI appartient le choix qui
            // le suit. Le jeter rangeait la sauce des frites avec celles du sandwich : le titre
            // devient donc l'ÉTIQUETTE des choix suivants (« 1x SAUCE FRITES : Ketchup »), puis
            // disparaît. Aucune valeur ne se perd ; aucun titre ne devient un supplément.
            $options = UberTicketRubriques::attacher($options);
            $quantity = max(1, (int) ($line['quantity'] ?? 1));

            // [QUANTITÉ EN TÊTE 2026-08-12] Filet de sécurité : le ticket Uber écrit la quantité
            // DEVANT le produit (« 2 x Cheese Burger »). Sur une vraie commande, la lecture a
            // retiré le « 2 x » du titre sans le reporter dans quantity — un burger manquait, et
            // rien à l'écran ne le signalait. On rattrape donc le préfixe s'il survit dans le
            // titre, sans jamais écraser une quantité déjà lue plus grande (pas de doublement
            // quand la lecture a fait son travail).
            if (preg_match('/^\s*(\d{1,2})\s*[x×]\s*(.+)$/iu', $title, $m)) {
                $quantity = max($quantity, (int) $m[1]);
                $title = trim($m[2]);
            }

            $items[] = [
                'title' => $title,
                'quantity' => $quantity,
                'options' => $options,
                'note' => trim((string) ($line['note'] ?? $line['special_instructions'] ?? '')),
            ];
        }

        $items = self::replierLesRubriques($items);

        $total = $decoded['total'] ?? null;

        return [
            'customer_name' => trim((string) ($decoded['customer_name'] ?? '')),
            'display_id' => trim((string) ($decoded['display_id'] ?? '')),
            'order_type' => strtolower(trim((string) ($decoded['order_type'] ?? ''))),
            'items' => $items,
            // Tout ticket Uber porte un montant payé : un « 0 » veut dire « pas lu » (alerte « ticket coupé »).
            'total' => is_numeric($total) && (float) $total > 0 ? (float) $total : null,
        ];
    }

    /** @return array{customer_name: string, display_id: string, order_type: string, items: array<int,mixed>, total: null} */
    public static function emptyTicket(): array
    {
        return ['customer_name' => '', 'display_id' => '', 'order_type' => '', 'items' => [], 'total' => null];
    }
}
