---
title: "Utilisation"
weight: 30
description: "Utilisation quotidienne de SmartAuth : tableau de bord, gestion des jetons, appareils, journaux et onglet utilisateur."
---

# Utilisation

Le module SmartAuth est accessible depuis le menu **Outils > SmartAuth** dans le menu latéral gauche de Dolibarr.

## Tableau de bord

La page d'accueil du module affiche un tableau de bord avec quatre indicateurs clés :

- **Jetons actifs** -- Nombre total de jetons (access + refresh) actuellement valides, avec la variation sur 7 jours
- **Utilisateurs connectés** -- Nombre d'utilisateurs distincts ayant au moins un jeton actif
- **Échecs de connexion** -- Nombre de connexions des applications refusées dans les dernières 24 heures (mot de passe erroné ou limite de tentatives atteinte) et nombre d'adresses IP concernées
- **Taux de succès refresh** -- Pourcentage de rafraîchissements de jetons réussis dans les dernières 24 heures. Il se calcule à partir des journaux : activez leur collecte (option SMARTAUTH_COLLECT_LOGS) pour qu'il s'affiche

![Tableau de bord SmartAuth avec les quatre indicateurs de sécurité](screenshots/tableau-de-bord.webp)

### Alertes de sécurité

Le tableau de bord affiche automatiquement des alertes lorsqu'il détecte :

- **Attaques replay** -- Des familles de jetons ont été révoquées suite à une réutilisation suspecte d'un refresh token
- **Échecs de connexion en série** -- Une adresse IP a échoué plus de 50 fois à se connecter en une heure
- **Tentative de force brute** -- Un compte utilisateur a subi plus de 10 tentatives de connexion échouées en une heure

### Utilisateurs principaux

Le tableau affiche les 10 utilisateurs les plus actifs avec le nombre de jetons, le nombre d'appareils et la date de dernière activité.

### Liens rapides

Le tableau de bord propose des accès directs vers :

- La gestion des jetons
- Les journaux
- La configuration

### Statistiques complémentaires

La partie droite du tableau de bord affiche :

- **Blocages récents** -- Les derniers échecs de connexion de la dernière heure, avec l'adresse IP ou le compte, l'action et le délai
- **Statistiques des familles de jetons** -- Familles actives, familles révoquées, moyenne de rafraîchissements et attaques replay détectées

## Gestion des jetons

Accessible depuis **Outils > SmartAuth > Jetons**, cette page liste tous les jetons d'authentification actifs.

![Liste des jetons actifs avec les informations de connexion](screenshots/liste-jetons.webp)

Pour chaque jeton, vous consultez :

- L'identifiant du jeton
- L'application associée
- L'utilisateur ou la société liée
- La date de création
- La date de dernière utilisation
- L'adresse IP de la dernière connexion
- La date de péremption

### Révoquer un jeton

Pour révoquer un jeton et déconnecter l'appareil associé :

1. Repérez le jeton dans la liste
2. Cliquez sur l'action de révocation
3. Confirmez la révocation

La révocation est immédiate : l'appareil est déconnecté et devra se ré-authentifier.

## Gestion des appareils

Accessible depuis **Outils > SmartAuth > Périphériques**, cette page liste tous les appareils enregistrés.

![Liste des périphériques enregistrés dans SmartAuth](screenshots/liste-peripheriques.webp)

Pour chaque appareil, vous pouvez :

- **Renommer** -- Attribuer un nom personnalisé pour faciliter l'identification (exemple : "Téléphone de Jean", "Tablette entrepôt")
- **Consulter l'historique** -- Voir les dernières activités de l'appareil
- **Révoquer** -- Déconnecter l'appareil et invalider tous ses jetons

## Journaux (logs)

Accessible depuis **Outils > SmartAuth > Journaux (Logs)**, cette page affiche l'historique des connexions et des appels API.

![Liste des journaux d'authentification avec les détails de chaque requête](screenshots/liste-journaux.webp)

Les journaux contiennent :

- La date et l'heure de la requête
- La méthode HTTP et le point d'accès (endpoint)
- Le statut de la réponse
- L'utilisateur associé
- L'adresse IP source

> **Attention** : La collecte des journaux doit être activée dans la [configuration](/smartauth/configuration) (option SMARTAUTH_COLLECT_LOGS) pour que les entrées apparaissent.

## Onglet utilisateur

SmartAuth ajoute un onglet **SmartAuth** dans la fiche de chaque utilisateur Dolibarr.

![Onglet SmartAuth dans la fiche utilisateur, avec ses sous-onglets Appareils, Jetons et Connexions API](screenshots/onglet-utilisateur.webp)

Cet onglet se divise en trois sous-onglets. Ce sont des listes Dolibarr : filtres
de recherche, tri, pagination, choix des colonnes et actions de masse.

- **Appareils** : les téléphones et les postes de l'utilisateur, avec les
  applications connectées sur chacun. Sur sa propre fiche, ou avec le droit
  d'appairer un appareil pour les autres, la carte d'appairage par QR code
  s'affiche à droite. Les actions de masse **Révoquer la sélection** et **Supprimer** sont
  réservées au propriétaire des appareils.
- **Jetons** : les jetons d'API de l'utilisateur. Les actions de masse
  **Désactiver** et **Supprimer** s'appliquent aux jetons cochés. Sur chaque
  ligne, l'icône historique ouvre le sous-onglet **Connexions API** filtré sur ce
  jeton.
- **Connexions API** : les requêtes faites avec les jetons de l'utilisateur.

L'icône crayon renomme un appareil, depuis **Appareils** comme depuis **Jetons** :
le téléphone et toutes ses applications prennent le nouveau nom, qui s'affiche
partout.

Qui peut faire quoi :

- Chacun consulte les listes de sa propre fiche.
- Sur la fiche d'un autre utilisateur, il faut le droit de lire les utilisateurs
  et le droit de lecture de SmartAuth, ou être administrateur.
- Désactiver ou supprimer des jetons et renommer un appareil demandent le droit
  de modifier la fiche : la sienne, ou celle des autres utilisateurs.
- Seuls les administrateurs suppriment des connexions.
