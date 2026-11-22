# Audit E2E — ticket Uber photographié (2026-11-22) — CONVERGENCE

**Verdict : GREEN — convergence au tour 4.** Tours 3 et 4 : mêmes constats produit (mêmes identifiants, mêmes sévérités), P0 + P1 = 0 sur les quatre tours. Superviseur adverse indépendant à chaque tour (`round-N/findings.json`).

## Parcours mesuré
`/admin/uber-photo` (scan → aperçu → avertissement doublon → « Envoyer en cuisine ») → octets du ticket cuisine lus par la **même adresse que le pont d'impression** (`GET /api/admin/pos/orders/{id}/escpos?ticket=kitchen`) → écran cuisine. Largeurs 1280 et 390. Commit `9db42fe91`.

Banc : serveur local **:8767** avec lecteur factice (`UBER_VISION_ENABLED=false`) ; les appels du bundle vers :8766 (serveur d'une autre session, vraie lecture) sont redirigés vers :8767. Diffuseur temps réel :6001 démarré. Commandes de test (`#E2E…`) passées « livrées » après chaque tour (`nettoyer.sh`, base locale seulement). Scripts : `parcours.cjs`, `decode.php`, `nettoyer.sh`.

## Exigences du propriétaire — sur le papier : 6/6 respectées
1. Sauces du produit dans la ligne du produit.
2. Sauce des frites devant MENU / FRITES (`MENU : KTP`, `FRITES : Burg`, `MENU : MAY`).
3. Boissons et desserts tout en bas (`BOISSONS / DESSERTS`), menu ×2 additionné (`2 Fanta Orange`).
4. Frites avec leur produit ; « FORMULE / Seul » sans menu ; CUISSON juste (recalculée).
5. Aucun titre de rubrique Uber imprimé (FORMULE, SUPPLÉMENTS BURGERS, SAUCE GRATUITE / SUPPLÉMENTAIRE FRITES, titres nus).
6. Boisson lue deux fois : signalée, jamais retirée.

Aucune réponse 4xx/5xx. Seules erreurs console : sondes `:9100/health` et `:9101/health` (ponts d'impression absents du banc — prouvé par URL).

## Constats ouverts (non bloquants) — à trancher par le propriétaire
- **UBER-001 / UBER-016 (P2)** — l'écran cuisine garde les boissons sous chaque produit et écrit `▸ 1× Fanta` sous `2× Tacos` (par unité), le papier dit `2 Fanta Orange` en bas. L'exigence « boissons en bas » vaut-elle aussi pour l'écran ?
- **UBER-002 (P2, candidat P1)** — carte cuisine de hauteur fixe : une longue commande est coupée (Chicken Burger, Terminator « Seul » cachés) sans compteur de lignes restantes.
- **UBER-003 (P2)** — écran cuisine illisible à 390 px (écran mural : faible impact).
- **UBER-004 / 005 / 015 (P2)** — liste « Commandes du service » de la page Uber : déborde sur téléphone, non filtrée sur le jour, affiche « en cuisine » d'après la capture et non d'après la commande.
- **UBER-006 (P2)** — menu enfant : bandeau isolé `| KTP` sur le papier.
- **UBER-007 (P2)** — texte blanc sur vert Uber `#06C167` : contraste ≈ 2,4:1.
- **P3** — « TIR » à l'écran vs « Tiramisu » sur papier ; pied de ticket hétérogène ; boissons de l'aperçu en bleu lien ; `arbre_modifie` du rapport incomplet.
- Hors constats : « partie en cuisine » sans confirmation de sortie papier ; abréviation « Burg ».

## Réserve
Le papier et l'écran cuisine mesurés incluent des modifications **non commitées d'une autre session active** (`OrderReceiptEscPosRenderer.php`, `KitchenTicketSymbolicFormatter.php`, `MeatPortionCalculator.php`, `kdsSymbolic.js`, `KdsOrderLine.vue`, `KitchenDisplaySystemComponent.vue`) : mise en forme (bandeaux suppléments/notes, frites écrites en entier, frites d'un bol). Le placement sauces / boissons / desserts vient du code commité (`d0de24a1d`, `278294a70`) et a été prouvé en production sur la commande 2784 (2026-11-21).

Aucune correction produit pendant cet audit : aucun P0/P1, et les P2 touchent l'écran cuisine, voie d'une autre session en cours.
