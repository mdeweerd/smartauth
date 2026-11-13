---
title: "Nouveautés de la version 2.0.68"
weight: 270
description: "Un utilisateur externe ne voit plus que les données de sa propre société, les listes de photos arrivent sur les fiches Dolibarr et plusieurs correctifs de connexion et d'installation sont livrés dans la version 2.0.68 de SmartAuth."
---

# Nouveautés de la version 2.0.68

Cette version rassemble aussi le contenu des versions 2.0.62, 2.0.64 et 2.0.66,
qui n'ont pas été diffusées. Leurs correctifs sont décrits en fin de page.

## Un utilisateur externe ne voit que sa propre société

Un utilisateur externe est un utilisateur Dolibarr rattaché à un tiers : l'accès
d'un client à son portail, ou celui d'un sous-traitant. Dans Dolibarr, il ne
voit que les données de sa société. Dans les applications SmartMaker, seul son
droit Dolibarr était vérifié : un utilisateur externe ayant le droit de lire les
tiers voyait tous les tiers, contacts, propositions commerciales et factures de
l'entité, pas seulement ceux de sa société.

SmartAuth applique maintenant la même limite que Dolibarr, à la lecture comme à
l'enregistrement, y compris pour les modifications faites hors connexion et
envoyées plus tard. Un utilisateur externe ne peut pas non plus rattacher une
fiche à une autre société que la sienne.

Si des utilisateurs externes se connectent à vos applications, installez cette
version sans attendre.

## Aucun mot de passe ni clé dans une liste de choix

Les applications affichent les listes de choix des champs supplémentaires de
type "liste issue d'une table". Quand la définition d'une telle liste provenait
de données importées par un module, et non d'un champ déclaré par vous, elle
pouvait désigner n'importe quelle table de Dolibarr.

SmartAuth refuse désormais toute liste qui lirait une table ou une colonne
contenant des secrets (mots de passe, clés, jetons de connexion, réglages de
Dolibarr), ainsi que tout filtre qui ne serait pas une simple condition. La
liste s'affiche alors vide et la raison est inscrite dans le journal de
Dolibarr.

## Plus de faux conflits à la synchronisation

Quand une application envoie une modification faite hors connexion, SmartAuth
vérifie que la fiche n'a pas été modifiée entre-temps sur le serveur. Cette
vérification se trompait de format de date : chaque modification envoyée était
signalée comme un conflit, et l'utilisateur devait choisir entre sa version et
celle du serveur alors que personne d'autre n'avait touché la fiche.

Seule une fiche réellement modifiée sur le serveur depuis la dernière
synchronisation déclenche désormais un conflit.

## Des listes de photos sur les fiches Dolibarr

Vous pouvez ajouter une liste de photos aux interventions, aux projets, aux
contacts et aux adhérents. Créez pour cela un champ supplémentaire dont le code
commence par `smartlistphoto_`, par exemple `smartlistphoto_avant` pour les
photos prises avant une intervention. Les applications SmartMaker qui affichent
ce champ permettent d'y prendre et d'annoter plusieurs photos ; chaque photo est
enregistrée comme un document joint de la fiche.

Le nombre maximal de photos d'un champ se règle dans **Configuration > Modules >
SmartAuth**, onglet **Champs des applications** : entre 1 et 100, 20 par
défaut. Le réglage appartient au champ, toutes les applications qui l'affichent
l'appliquent. Quand vous supprimez le champ, son réglage est effacé
automatiquement par la tâche planifiée de SmartAuth.

## Des envois de photos relancés sans doublon

Une application qui perd le réseau au milieu d'un envoi de photos le relance
plus tard. SmartAuth reconnaît cette relance et ne crée pas une seconde copie
du fichier. Cela fonctionne désormais aussi pour les applications installées
sur un autre domaine que votre Dolibarr, qui voyaient jusqu'ici leurs relances
refusées.

## Des champs qui ne perdent plus leur valeur

Les champs dont le nom contient un point, comme la date de naissance d'un
adhérent dans certaines applications, arrivaient vides côté Dolibarr : leur
valeur était perdue à l'enregistrement. Ils sont maintenant enregistrés
normalement.

## Connexion et démarrage plus fiables

- Une application qui se connecte avec un identifiant d'appareil invalide reçoit
  maintenant un message clair, au lieu d'une erreur du serveur.
- Sur un hébergement qui restreint l'accès aux fichiers (`open_basedir`), le
  journal PHP ne reçoit plus d'avertissement à chaque activation ou mise à jour
  d'un module SmartMaker.
- Quand plusieurs applications se connectent en même temps juste après
  l'installation, SmartAuth prépare sa configuration sans erreur.

## Correctifs des versions 2.0.62 à 2.0.66

- Sur Dolibarr 24, le couplage d'un téléphone par QR code et l'historique des
  connexions de l'onglet **SmartAuth** de la fiche utilisateur fonctionnent de
  nouveau.
- Sur Dolibarr 23 ou plus récent avec MySQL ou MariaDB, la première activation
  du module crée bien la table des connexions des applications.
- Sur MySQL ou MariaDB, les annotations ajoutées aux photos sont de nouveau
  conservées : elles étaient perdues à chaque rechargement.

## Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.68.
2. Désactivez puis réactivez le module SmartAuth dans **Configuration >
   Modules**. Cette étape est nécessaire : elle crée les réglages des listes de
   photos et répare la conservation des annotations de photos.
