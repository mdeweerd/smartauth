---
title: "SmartAuth 2.0.68 : utilisateurs externes cloisonnés à leur société, listes de photos et correctifs Dolibarr 23 et 24"
summary: "Un utilisateur externe ne voit plus, dans les applications SmartMaker, que les tiers, contacts et documents de sa propre société. Les listes de choix ne publient jamais de colonne secrète. Les fiches Dolibarr reçoivent des listes de photos, et cette version rassemble les correctifs des 2.0.62 à 2.0.66, non diffusées."
type: release
version: "2.0.68"
focus: security
project: smartauth
maturity: stable
compat_status: declared
dolibarr_min: 18
dolibarr_max: 24
locale: fr_FR
---

Cette version rassemble aussi le contenu des 2.0.62, 2.0.64 et 2.0.66, qui
n'ont pas été diffusées. Elle corrige deux défauts de sécurité : installez-la
sans attendre si des utilisateurs externes se connectent à vos applications.

## Les utilisateurs externes cloisonnés à leur société

Un utilisateur Dolibarr rattaché à un tiers (portail client, sous-traitant) ne
voit dans Dolibarr que les données de sa société. Dans les applications
SmartMaker, la façade d'objets et le moteur de synchronisation ne vérifiaient
que son droit Dolibarr : avec le droit de lire les tiers, il obtenait tous les
tiers, contacts, propositions et factures de l'entité.

SmartAuth applique maintenant la même frontière que Dolibarr, en lecture comme
en écriture, y compris pour les modifications poussées après une période hors
connexion. Un utilisateur externe ne peut pas non plus rattacher une fiche à une
autre société. La façade et la synchronisation partagent une seule
implémentation de cette garde, pour qu'elles ne divergent plus.

## Aucune colonne secrète dans une liste de choix

Les applications reçoivent les options des champs "liste issue d'une table".
Quand la définition d'une telle liste venait de données importées par un module
plutôt que d'un champ déclaré par l'administrateur, elle pouvait viser n'importe
quelle table. SmartAuth refuse désormais les tables et colonnes qui portent des
secrets (mots de passe, clés, jetons, constantes, sessions) et tout filtre qui
n'est pas une simple condition ; le refus est journalisé.

## Plus de faux conflits à la synchronisation

Le moteur de synchronisation comparait la date de modification envoyée par
l'application, au format ISO 8601 que lui sert le pull, à la date brute de la
base : les deux ne coïncidaient jamais, et chaque modification faite hors
connexion revenait en conflit. La comparaison se fait maintenant en instants,
comme pour la suppression, et `server_tms` est renvoyé au format du pull.

## Des listes de photos sur les fiches Dolibarr

Un champ supplémentaire dont le code commence par `smartlistphoto_` devient une
liste de photos annotées dans les applications SmartMaker, sur les
interventions, les projets, les contacts et les adhérents. Chaque photo est un
document joint de la fiche. Le nombre maximal de photos se règle dans un nouvel
onglet de la configuration de SmartAuth, **Champs des applications** (20 par
défaut, de 1 à 100), et le réglage d'un champ supprimé est purgé par la tâche
planifiée.

## Applications et intégrateurs

- Les champs dont le nom contient un point (`member.birth`) gardent leur valeur
  au lieu d'arriver vides ; un nouveau type de schéma `map` déclare les champs
  indexés par du texte libre (lignes d'une grille, libellés).
- L'en-tête `Idempotency-Key` est accepté par la politique CORS par défaut : une
  application servie depuis un autre domaine relance un envoi interrompu sans
  créer de doublon.
- Un identifiant d'appareil absent ou mal formé à la connexion répond une erreur
  explicite (400) au lieu d'une erreur serveur.
- Le cache des routes se construit proprement quand les premières requêtes d'une
  installation arrivent ensemble, sans avertissement `open_basedir`.

## Correctifs des 2.0.62 à 2.0.66

- Dolibarr 24 : le couplage d'un téléphone par QR code et l'historique des
  connexions de la fiche utilisateur fonctionnent de nouveau.
- Dolibarr 23 et plus sur MySQL ou MariaDB : la première activation crée bien la
  table des jetons.
- MySQL et MariaDB : les annotations de photos ne sont plus perdues au
  rechargement.

## Mise à jour

Remplacez le dossier du module, puis désactivez et réactivez SmartAuth : la
réactivation crée la table des réglages de champs et répare le champ des
annotations de photos.
