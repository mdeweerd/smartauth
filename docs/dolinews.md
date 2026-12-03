---
title: "SmartAuth 2.0.78 : limites de connexion fiables sur le réseau local, et les sessions de chaque utilisateur en listes Dolibarr"
summary: "Un appareil du réseau local ne peut plus contourner les limites de tentatives de connexion en annonçant une fausse adresse IP. L'onglet SmartAuth de la fiche utilisateur présente ses appareils, ses jetons et ses connexions en listes Dolibarr complètes. Un appareil utilisé tous les jours reste connecté 90 jours, et l'on sait pourquoi une session s'arrête."
type: release
version: "2.0.78"
focus: security
project: smartauth
maturity: stable
compat_status: declared
dolibarr_min: 18
dolibarr_max: 24
locale: fr_FR
---

Cette version regroupe les changements publiés depuis la 2.0.70.

## Des limites de connexion qui tiennent sur le réseau local

SmartAuth limite par adresse IP les tentatives de connexion, de renouvellement
de jeton, d'appairage par QR code et de réinitialisation de mot de passe. Il
croyait jusqu'ici l'adresse annoncée par les en-têtes `X-Real-IP` et
`X-Forwarded-For` dès qu'une requête venait d'une adresse privée. Dans un
magasin ou un bureau, où toutes les tablettes et tous les postes ont une adresse
privée, n'importe quel appareil pouvait donc changer d'adresse à chaque essai et
passer outre ces limites.

Sans réglage, SmartAuth ne croit plus que le proxy installé sur la même machine
que Dolibarr. Un reverse proxy situé sur une autre machine ou dans un conteneur
Docker se déclare dans le réglage **IPs des proxies de confiance**.

## Les sessions de chaque utilisateur en listes Dolibarr

L'onglet **SmartAuth** de la fiche utilisateur se divise en trois sous-onglets :
**Appareils**, **Jetons** et **Connexions API**. Ce sont des listes Dolibarr
complètes, avec filtres, tri, pagination, choix des colonnes et actions de
masse : révoquer ou supprimer des appareils, désactiver ou supprimer des jetons.
Elles ne s'arrêtent plus aux cinq dernières lignes, et l'historique d'un jeton
s'ouvre en un clic.

Renommer un appareil, depuis ses jetons ou depuis la liste des appareils,
renomme le téléphone et toutes ses applications : un seul nom s'affiche partout.

Ces listes montrent les adresses IP et les navigateurs de l'utilisateur : sur la
fiche d'un autre, les consulter demande désormais le droit de lecture de
SmartAuth.

## Rester connecté sur un appareil utilisé tous les jours

Une application SmartMaker renouvelle son jeton d'accès toutes les heures.
SmartAuth limitait ce renouvellement à cent fois par appareil : une application
ouverte toute la journée redemandait le mot de passe au bout d'une à deux
semaines. Cette limite devient une durée : un appareil reste connecté 90 jours
après sa connexion, quel que soit l'usage qu'on en fait, puis demande le mot de
passe une fois. Un appareil laissé de côté pendant 30 jours doit toujours se
reconnecter.

La durée se règle par la constante `SMARTAUTH_TOKEN_FAMILY_MAX_DAYS`, en jours.
La valeur 0 supprime la limite, ce qui est déconseillé : une session volée
resterait valable tant qu'elle sert.

Un appareil qui renvoie sa demande de renouvellement, sur un réseau mobile
instable par exemple, n'est plus déconnecté pour autant.

## Savoir pourquoi un appareil a été déconnecté

SmartAuth ferme une session quand son jeton de renouvellement est présenté une
deuxième fois, le signe d'un jeton copié, ou quand elle atteint sa durée
maximale. La requête refusée apparaît alors dans les journaux de l'onglet
**SmartAuth** de la fiche utilisateur, avec la raison dans la colonne
**Message**. Il faut pour cela que le journal soit activé (**Activer la collecte
des journaux (logs) webs**, dans la configuration du module).

La liste des jetons du même onglet se filtre sur les jetons expirés, qui ne sont
plus comptés parmi les jetons actifs.

## Un journal de l'API plus parlant

- Une requête refusée porte sa raison et l'utilisateur qui l'a envoyée.
- Chaque connexion et chaque renouvellement de jeton est rattaché à son jeton et
  à son utilisateur.
- Les photos, les documents et les autres réponses sont journalisés avec leur
  vrai type et leur vraie taille.
- La colonne **Élément**, toujours vide, est masquée.

## Ouvrir l'application depuis le QR code

Le QR code de l'onglet **SmartAuth** ouvre l'application d'un module, et son
adresse s'affiche avec lui.

## Mise à jour

1. Remplacez le dossier du module, puis désactivez et réactivez-le : depuis la
   2.0.70, la base gagne une table et deux colonnes dans le journal de l'API.
   Tant que le module n'est pas réactivé, le journal continue d'être rempli,
   sans l'utilisateur ni la raison des refus.
2. Si votre reverse proxy est sur une autre machine ou dans un conteneur Docker,
   déclarez son adresse dans **IPs des proxies de confiance**. Sinon, tous les
   clients apparaissent avec l'adresse du proxy et partagent les mêmes limites.
3. Donnez le droit de lecture de SmartAuth à ceux qui consultent les sessions des
   autres utilisateurs depuis leur fiche.
