# GOAL — « N'importe qui gère toute la caisse » (propriétaire, 2026-11-22)

Demande (dictée) : ticket en cours avec l'en-tête (nom, téléphone, à emporter / livraison) FIXE pendant qu'on fait défiler
les produits ; n'importe quel employé, sans formation, doit pouvoir suivre les commandes en cours, encaisser (borne À PART des
commandes téléphone), gérer les livraisons et les commandes du site ; accès à la cuisine depuis la caisse (voir, marquer prête,
remettre) ; simplifier l'interface ; audit, tests, déploiement.

Incident qui motive la livraison : une commande de livraison est restée ~10 h « en cours » — le livreur ne se connecte pas à son
écran, et la caisse refusait de la remettre (« la remise se fait depuis l'écran du livreur »).

## Lots

1. **Ticket : en-tête fixe.** Livraison active/Tournées sortent du ticket (vers le panneau Livraisons) ; titre + profondeur cuisine
   sur une ligne ; client + mise en attente sur une ligne ; « Programmer » replié ; « annuler la dernière ligne » à côté du compte.
   L'en-tête ne rétrécit plus en vente normale ; seul le corps (les produits) défile. Repli de sécurité conservé (pied jamais rogné).
2. **Panneaux d'accueil** : « À encaisser » coupé en deux — 🖥️ Borne / 📞 Téléphone & comptoir (`support/filesCaisse.js`, testé).
   Nouveau panneau 🛵 Livraisons (cuisine → prête à partir → en route) avec actions. Les livraisons quittent « Prêt à livrer ».
3. **Livraison depuis la caisse (serveur)** : `POST pos-delivery/stops/depart` (désigne le livreur si besoin, PRÉPARÉE → EN ROUTE)
   et `POST pos-delivery/stops/deliver` (remise + encaissement au mode du client, ou moyens choisis). La caisse agit POUR le
   livreur désigné : la voie officielle `OrderService::deliveryBoyOrderChangeStatus` est appelée telle quelle (NF525, escrow
   attribué AU LIVREUR qui tient l'argent) + trace d'audit `delivery.pos_on_behalf` (qui à la caisse, pour quel livreur).
   Logique de remise extraite de `DeliveryRunController::deliver` dans un service partagé (chemin livreur inchangé).
4. **Cuisine depuis la caisse** : bouton 🍳 Cuisine → tiroir de contrôle, onglet cuisine avec « Prête » et « Remise » ;
   lien « Écran cuisine complet » (nouvel onglet).

Hors périmètre : zones gelées (pos-wizard, PaymentComponent, OrderStateMachine, fiscaux), clôture de la caisse livreur depuis la
caisse (page existante « Caisses livreurs »).
