---
project: smartauth
name: "SmartAuth"
summary: "Vos comptes Dolibarr deviennent les identifiants de toutes vos applications : jetons pour les applications mobiles, serveur OAuth2/OpenID Connect pour le SSO, accès machine à machine et couplage d'un téléphone par QR code."
locale: fr_FR
license: GPL-3.0-or-later
link_doc: https://doc.cap-rel.fr/smartauth/
link_dolistore: https://www.dolistore.com/product.php?id=2509&l=fr
link_support: https://cap-rel.fr/sav-module-dolibarr/
gallery: users/screenshots/tableau-de-bord.webp | Le tableau de bord : jetons actifs, utilisateurs connectés, connexions échouées et alertes de sécurité
gallery: users/screenshots/onglet-utilisateur.webp | L'onglet SmartAuth de la fiche utilisateur : ses jetons, ses appareils et l'historique de ses connexions
gallery: users/screenshots/liste-jetons.webp | La liste des jetons actifs avec les informations de connexion
gallery: users/screenshots/liste-peripheriques.webp | La liste des appareils enregistrés
gallery: users/screenshots/configuration-oauth.webp | La configuration du serveur OAuth2/OpenID Connect
gallery: users/screenshots/liste-journaux.webp | Les journaux d'authentification, avec le détail de chaque requête
---

## Présentation

Vos utilisateurs ont déjà un compte Dolibarr. Pourtant, chaque application que
vous ajoutez autour de l'ERP réclame son propre annuaire, ses propres mots de
passe et sa propre procédure de départ. SmartAuth fait de Dolibarr le point
d'authentification unique de vos applications mobiles, de vos services tiers et
de vos échanges entre serveurs : l'arrivée ou le départ d'un collaborateur se
règle sur une seule fiche utilisateur.

SmartAuth est aussi le socle des applications SmartMaker : il leur sert les
données de Dolibarr à travers une API qui respecte les droits de chaque
utilisateur, y compris hors connexion grâce à la synchronisation.

Le module s'adresse aux organisations qui font tourner une application mobile,
un portail client ou un service maison à côté de leur Dolibarr, et qui ne
veulent plus gérer deux listes de comptes.

## Fonctionnalités

- **Jetons pour les applications mobiles** : un jeton d'accès et un jeton de
  rafraîchissement par appareil, renouvelés à chaque usage
- **Serveur OAuth2 / OpenID Connect** : Dolibarr devient le fournisseur
  d'identité de WordPress, Nextcloud ou de toute application compatible, avec
  PKCE pour les clients publics
- **Accès machine à machine** (client credentials) pour les échanges entre
  serveurs, sans interaction d'un utilisateur
- **Couplage par QR code** : un poste Dolibarr déjà connecté affiche un QR code
  éphémère, le téléphone le lit et reçoit ses jetons après confirmation, sans
  saisir de mot de passe
- **Un appareil, une famille de jetons** : un téléphone perdu se révoque seul,
  sans déconnecter les autres, et la réutilisation d'un jeton volé coupe toute
  la famille
- **Limitation de débit** contre la force brute, par adresse IP et par compte
- **Alerte par courriel** quand un compte est utilisé depuis une adresse IP ou
  un appareil inconnus
- **Utilisateurs externes** (portail client, sous-traitants) limités aux
  données de leur propre société, comme dans Dolibarr
- **Inscription et mot de passe oublié** en libre-service, le mot de passe se
  choisissant depuis le courriel de confirmation
- **Tableau de bord**, journaux d'authentification et onglet SmartAuth sur la
  fiche utilisateur, pour que chacun voie et coupe ses propres sessions
- **Huit langues** : français, anglais, allemand, espagnol, italien,
  néerlandais, polonais et portugais (Portugal et Brésil)

## Se documenter

- Documentation utilisateur : [doc.cap-rel.fr/smartauth](https://doc.cap-rel.fr/smartauth/)
- Support : [cap-rel.fr/sav-module-dolibarr](https://cap-rel.fr/sav-module-dolibarr/)
