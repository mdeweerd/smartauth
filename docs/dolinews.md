---
title: "SmartAuth 2.0.70 : documents privés, inscription et mot de passe oublié verrouillés, tableau de bord juste"
summary: "Les applications SmartMaker ne publient plus les documents par un lien public de Dolibarr. L'inscription fait choisir le mot de passe depuis le mail de confirmation, le lien de réinitialisation ne part qu'à l'adresse du compte, et une série d'accès indus aux appareils, notifications et jetons d'autrui est fermée. Le tableau de bord affiche enfin des chiffres exacts."
type: release
version: "2.0.70"
focus: security
project: smartauth
maturity: stable
compat_status: declared
dolibarr_min: 18
dolibarr_max: 24
locale: fr_FR
---

Cette version est avant tout une version de sécurité : installez-la sans
attendre, en particulier si vos applications affichent des documents ou si
l'inscription libre est ouverte.

## Les documents ne sont plus publiés par un lien public

Pour chaque document listé par une application SmartMaker, SmartAuth créait un
lien de partage public de Dolibarr : un lien qui ouvre le fichier sans connexion
et n'expire jamais. Les applications reçoivent maintenant une référence privée,
qui n'ouvre rien par elle-même : chaque téléchargement vérifie les droits de
l'utilisateur connecté, et il est inscrit dans le journal de l'API.

Les liens créés par les versions précédentes restent publics : retirez le
partage des fichiers qui ne doivent pas l'être, dans l'onglet **Fichiers
joints** de leur fiche.

## Inscription et mot de passe oublié

- Le mot de passe se choisit sur la page ouverte par le lien du mail de
  confirmation, plus dans le formulaire d'inscription : on ne peut plus inscrire
  l'adresse d'un tiers pour prendre son compte à la confirmation.
- Le lien de réinitialisation ne part qu'à l'adresse de l'utilisateur, plus à
  celle de sa société ou de son contact, souvent une boîte partagée.
- Le formulaire "mot de passe oublié" refuse une demande venue d'un autre site,
  et le mail "vous avez déjà un compte" part au plus une fois par délai
  d'attente et cinq fois par jour pour une même adresse.
- Les tentatives de connexion, d'inscription et d'obtention de jeton sont
  comptées avant d'être vérifiées : une rafale simultanée atteint la limite.
- Le portail SSO refuse un identifiant d'une autre entité, et la suppression
  d'un compte inscrit en libre-service désactive ses accès au portail.

## Les appareils, notifications et jetons d'autrui hors d'atteinte

- Un utilisateur ne peut plus renommer ni s'approprier l'appareil d'un autre,
  ni recevoir ses notifications push ; le journal des notifications ne montre à
  un non-administrateur que les siennes.
- Un lien piégé ne peut plus révoquer ni supprimer les jetons d'un utilisateur
  depuis l'onglet **SmartAuth** de sa fiche, et le bouton **Annuler** des fiches
  de jeton et d'appareil ne renvoie plus vers un autre site.
- Les actions d'administration du client OAuth vérifient le jeton de sécurité
  de la page, et le tableau de bord échappe l'adresse e-mail des utilisateurs.

## Un tableau de bord qui dit juste

Les connexions échouées comptent les vrais échecs et non chaque
rafraîchissement de jeton, y compris sous PostgreSQL. L'évolution hebdomadaire
des jetons actifs et le taux de réussite des rafraîchissements, bloqués à 0 %,
affichent leur vraie valeur. Le tableau de bord et la liste des journaux de
l'API sont traduits, et leur filtre par appareil fonctionne sur Dolibarr 19 à
21.

## Synchronisation hors ligne et intégrateurs

- Une même modification envoyée deux fois en même temps ne crée plus deux
  fiches, une suppression n'efface plus une fiche modifiée entre-temps, et
  l'application apprend quels champs n'ont pas été enregistrés.
- Le champ `share` des listes de documents porte la référence privée ; il
  s'utilise comme avant avec `?q=` ou `file/{hash}`.
- Les listes de choix qui liraient une colonne secrète sont refusées, un compte
  bancaire ne peut plus être rattaché à une société hors du périmètre de
  l'utilisateur, et les filtres numériques refusent ce qui n'est pas un nombre.

Le détail est dans les
[nouveautés de la version 2.0.70](https://doc.cap-rel.fr/smartauth/nouveautes-2-0#version-2-0-70).

## Mise à jour

Remplacez le dossier du module : aucune réactivation n'est nécessaire.
