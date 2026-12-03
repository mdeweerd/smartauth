---
title: "Nouveautés de la version 2.0"
weight: 399
description: "Toutes les nouveautés, corrections de sécurité et améliorations des versions 2.0 de SmartAuth, de la plus récente à la plus ancienne."
---

# Nouveautés de la version 2.0

## Version 2.0.78

Version publiée le 3 décembre 2026. Elle rassemble aussi le contenu de la
2.0.76, qui n'a pas été diffusée : voir sa section ci-dessous.

### Les limites de connexion ne se contournent plus depuis le réseau local

SmartAuth limite par adresse IP les tentatives de connexion, de renouvellement
de jeton, d'appairage par QR code et de réinitialisation de mot de passe.
Derrière un reverse proxy, il lit l'adresse du client dans les en-têtes
`X-Real-IP` et `X-Forwarded-For`. Il croyait ces en-têtes dès qu'une requête
venait d'une adresse privée : dans un magasin ou un bureau, n'importe quel
appareil du réseau local pouvait annoncer une adresse différente à chaque essai
et passer outre ces limites.

Sans réglage, SmartAuth ne croit plus que le proxy installé sur la même machine
que Dolibarr.

### Les appareils, jetons et connexions d'un utilisateur en sous-onglets

L'onglet **SmartAuth** de la fiche utilisateur se divise en trois sous-onglets :
**Appareils**, **Jetons** et **Connexions API**. Ce sont des listes Dolibarr,
avec filtres, tri, pagination, choix des colonnes et actions de masse, et elles
ne s'arrêtent plus aux cinq dernières lignes. Voir
[Onglet utilisateur](/smartauth/utilisation#onglet-utilisateur).

- Les actions de masse remplacent les boutons de chaque ligne : révoquer ou
  supprimer des appareils, désactiver ou supprimer des jetons.
- L'icône historique d'un jeton ouvre ses connexions, à la place de la fenêtre
  d'historique.
- La colonne **Appareil** des listes de jetons montre le nom de l'appareil après
  sa référence.
- La liste des jetons se filtre aussi sur les jetons en brouillon, et
  **Désactivé** regroupe tous les jetons affichés comme désactivés.

### Un seul nom par appareil

Renommer un appareil depuis la fiche utilisateur, dans **Appareils** comme dans
**Jetons**, renomme le téléphone et toutes ses applications. Avant, le crayon des
jetons ne changeait que le nom d'une application : le téléphone gardait l'ancien
nom.

### Qui voit les sessions des autres utilisateurs

Les listes de la fiche d'un autre utilisateur montrent ses sessions : adresses
IP, navigateurs, dates. Les consulter demande désormais, en plus du droit de
lire les utilisateurs, le droit de lecture de SmartAuth ou d'être
administrateur. Chacun voit toujours les listes de sa propre fiche.

Renommer un appareil depuis la fiche demande le droit de modifier cette fiche.
Un technicien qui n'a pas le droit de modifier sa propre fiche renomme son
téléphone depuis l'application.

### Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.78, puis
   désactivez et réactivez le module : la base gagne une table et deux colonnes
   dans le journal de l'API (changement de la 2.0.76). Tant que le module n'est
   pas réactivé, le journal continue d'être rempli, sans l'utilisateur ni la
   raison des refus.
2. Si votre reverse proxy est sur une autre machine ou dans un conteneur Docker,
   déclarez son adresse dans **IPs des proxies de confiance** (voir
   [Configuration](/smartauth/configuration)). Sinon, tous les clients
   apparaissent avec l'adresse du proxy et partagent les mêmes limites : quelques
   mots de passe erronés suffiraient à bloquer les connexions de tout le monde.
   Un proxy installé sur la même machine que Dolibarr ne demande rien.
3. Donnez le droit de lecture de SmartAuth à ceux qui doivent consulter les
   sessions des autres utilisateurs depuis leur fiche.

## Version 2.0.76

Version préparée le 30 novembre 2026 mais non diffusée : son contenu est livré
avec la 2.0.78. Elle reprend aussi les changements des versions 2.0.71, 2.0.72
et 2.0.74, décrits ici.

### Rester connecté sur un appareil utilisé tous les jours

Une application SmartMaker renouvelle son jeton d'accès toutes les heures.
SmartAuth limitait ce renouvellement à cent fois par appareil : une application
ouverte toute la journée redemandait le mot de passe au bout d'une à deux
semaines.

- Cette limite devient une durée : un appareil reste connecté 90 jours après sa
  connexion, quel que soit l'usage qu'on en fait, puis demande le mot de passe
  une fois.
- Un appareil laissé de côté pendant 30 jours doit toujours se reconnecter.
- La durée se règle par la constante `SMARTAUTH_TOKEN_FAMILY_MAX_DAYS`, en
  jours. La valeur 0 supprime la limite, ce qui est déconseillé : une session
  volée resterait valable tant qu'elle sert.
- Un appareil qui renvoie sa demande de renouvellement, sur un réseau mobile
  instable par exemple, n'est plus déconnecté pour autant.

### Savoir pourquoi un appareil a été déconnecté

SmartAuth ferme une session quand son jeton de renouvellement est présenté une
deuxième fois, le signe d'un jeton copié, ou quand elle atteint sa durée
maximale. La requête refusée apparaît alors dans les journaux de l'onglet
**SmartAuth** de la fiche utilisateur, avec la raison dans la colonne
**Message**. Il faut pour cela que le journal soit activé (**Activer la collecte
des journaux (logs) webs**, dans la configuration du module).

La liste des jetons du même onglet se filtre sur les jetons expirés, qui ne sont
plus comptés parmi les jetons actifs.

### Un journal de l'API plus parlant

- Une requête refusée porte sa raison et l'utilisateur qui l'a envoyée.
- Chaque connexion et chaque renouvellement de jeton est rattaché à son jeton et
  à son utilisateur.
- Les photos, les documents et les autres réponses sont journalisés avec leur
  vrai type et leur vraie taille.
- La colonne **Élément**, toujours vide, est masquée.

### Ouvrir l'application depuis le QR code

Le QR code de l'onglet **SmartAuth** ouvre l'application d'un module, et son
adresse s'affiche avec lui.

### Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.76.
2. Désactivez puis réactivez le module : la base gagne une table et deux
   colonnes dans le journal de l'API. Tant que le module n'est pas réactivé, le
   journal continue d'être rempli, sans l'utilisateur ni la raison des refus.

## Version 2.0.70

Version publiée le 18 novembre 2026. C'est avant tout une version de sécurité :
elle ferme plusieurs accès qu'un utilisateur ou un visiteur pouvait obtenir sans
y avoir droit. Installez-la sans attendre.

### Les documents ne sont plus publiés par un lien public

Quand une application SmartMaker affichait les documents d'une fiche, SmartAuth
créait pour chacun un lien de partage public de Dolibarr. Ce lien ouvre le
fichier sans connexion et n'expire jamais : un document consulté depuis une
application était donc lisible par toute personne qui obtenait son lien.

Les applications reçoivent maintenant une référence privée, qui n'ouvre rien par
elle-même : chaque téléchargement vérifie les droits de l'utilisateur connecté.
SmartAuth ne crée plus aucun lien de partage. Ceux créés par les versions
précédentes restent publics, voir "Mise à jour" plus bas.

Les téléchargements de documents faits depuis les applications sont désormais
inscrits dans le journal de l'API.

### Inscription et mot de passe oublié

- Le formulaire d'inscription ne demande plus de mot de passe : il se choisit
  sur la page ouverte par le lien du mail de confirmation. Seule la personne qui
  reçoit les mails de l'adresse peut donc activer le compte. Jusqu'ici,
  quelqu'un pouvait inscrire l'adresse d'un tiers avec son propre mot de passe
  et prendre le compte dès sa confirmation.
- Le lien de réinitialisation du mot de passe n'est envoyé qu'à l'adresse de
  l'utilisateur lui-même, jamais à celle de sa société ou de son contact,
  souvent une boîte partagée.
- Le formulaire "mot de passe oublié" refuse une demande envoyée depuis un
  autre site.
- Le mail "vous avez déjà un compte" part au plus une fois par délai d'attente
  et cinq fois par jour pour une même adresse : il ne peut plus servir à
  inonder une boîte.
- Les tentatives de connexion, d'inscription et d'obtention de jeton sont
  comptées avant d'être vérifiées : une rafale de requêtes simultanées atteint
  la limite au lieu de passer d'un coup.
- La suppression d'un compte créé par inscription libre désactive aussi ses
  accès au portail.
- Le portail de connexion unique (SSO) refuse un identifiant qui appartient à
  une autre entité de Dolibarr.

### Appareils et notifications

- Un utilisateur ne peut plus renommer ni s'approprier l'appareil d'un autre
  utilisateur.
- Une notification envoyée à un appareil n'atteint plus l'abonnement d'un autre
  utilisateur.
- Dans le journal des notifications push, un utilisateur qui n'est pas
  administrateur ne voit que ses propres notifications.

### Onglet SmartAuth et pages d'administration

- Un lien piégé ne peut plus révoquer ni supprimer tous les jetons d'un
  utilisateur depuis l'onglet **SmartAuth** de sa fiche : ces actions ne sont
  acceptées que si elles sont envoyées par la page elle-même.
- La révocation de plusieurs appareils à la fois n'annonce plus que les
  appareils réellement révoqués.
- Le bouton **Annuler** des fiches de jeton et d'appareil ne peut plus renvoyer
  vers un autre site.
- La création du client OAuth de Dolibarr, son test de connexion et l'envoi
  d'un retour vérifient le jeton de sécurité de la page.
- L'adresse e-mail d'un utilisateur ne peut plus injecter de code dans le
  tableau de bord de SmartAuth.

### Un tableau de bord qui dit juste

- Les connexions échouées comptent les vrais échecs, et non chaque
  rafraîchissement de jeton, y compris sous PostgreSQL.
- L'évolution des jetons actifs sur la semaine s'affiche : elle indiquait
  toujours 0 %.
- Le taux de réussite des rafraîchissements est lu dans le journal des
  requêtes : il indiquait toujours 0,0 %. Quand ce journal n'est pas collecté,
  la carte le dit au lieu d'afficher un taux.
- Le tableau de bord, la liste des journaux de l'API et le titre de la page de
  configuration sont traduits dans toutes les langues du module.
- Sur Dolibarr 19 à 21, le filtre par appareil des listes de jetons et de
  journaux fonctionne : il affichait une erreur.

### Synchronisation hors ligne

- Une même modification faite hors connexion et envoyée deux fois en même temps
  ne crée plus deux fiches.
- Une suppression envoyée par synchronisation n'efface plus une fiche modifiée
  entre-temps sur le serveur.
- L'application est informée des champs d'une modification qui n'ont pas été
  enregistrés.

### Applications et intégrateurs

- Le champ `share` des listes de documents porte une référence privée au lieu
  du lien de partage de Dolibarr ; elle s'utilise comme avant avec `?q=` ou
  `file/{hash}`.
- Une liste de choix de champ supplémentaire est refusée quand sa définition
  lirait une colonne secrète, aussi pour les valeurs renvoyées avec une fiche.
- Un compte bancaire ne peut plus être rattaché par l'API à une société hors du
  périmètre de l'utilisateur.
- Les filtres numériques des listes de l'API refusent une valeur qui n'est pas
  un nombre.
- Les adresses IPv6 sont conservées entières dans le journal de l'API.
- Les accents des traductions espagnole, portugaise, allemande, polonaise et
  italienne sont rétablis.

### Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.70. Aucune
   réactivation du module n'est nécessaire.
2. Les liens de partage public créés par les versions précédentes, pour les
   documents consultés depuis les applications, restent actifs. Pour fermer
   ceux qui ne doivent pas être publics, retirez le partage du fichier dans
   l'onglet **Fichiers joints** de la fiche Dolibarr concernée.

## Version 2.0.68

Version publiée le 13 novembre 2026.

Cette version rassemble aussi le contenu des versions 2.0.62, 2.0.64 et 2.0.66,
qui n'ont pas été diffusées. Leurs correctifs sont décrits plus bas.

### Un utilisateur externe ne voit que sa propre société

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

### Aucun mot de passe ni clé dans une liste de choix

Les applications affichent les listes de choix des champs supplémentaires de
type "liste issue d'une table". Quand la définition d'une telle liste provenait
de données importées par un module, et non d'un champ déclaré par vous, elle
pouvait désigner n'importe quelle table de Dolibarr.

SmartAuth refuse désormais toute liste qui lirait une table ou une colonne
contenant des secrets (mots de passe, clés, jetons de connexion, réglages de
Dolibarr), ainsi que tout filtre qui ne serait pas une simple condition. La
liste s'affiche alors vide et la raison est inscrite dans le journal de
Dolibarr.

### Plus de faux conflits à la synchronisation

Quand une application envoie une modification faite hors connexion, SmartAuth
vérifie que la fiche n'a pas été modifiée entre-temps sur le serveur. Cette
vérification se trompait de format de date : chaque modification envoyée était
signalée comme un conflit, et l'utilisateur devait choisir entre sa version et
celle du serveur alors que personne d'autre n'avait touché la fiche.

Seule une fiche réellement modifiée sur le serveur depuis la dernière
synchronisation déclenche désormais un conflit.

### Des listes de photos sur les fiches Dolibarr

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

### Des envois de photos relancés sans doublon

Une application qui perd le réseau au milieu d'un envoi de photos le relance
plus tard. SmartAuth reconnaît cette relance et ne crée pas une seconde copie
du fichier. Cela fonctionne désormais aussi pour les applications installées
sur un autre domaine que votre Dolibarr, qui voyaient jusqu'ici leurs relances
refusées.

### Des champs qui ne perdent plus leur valeur

Les champs dont le nom contient un point, comme la date de naissance d'un
adhérent dans certaines applications, arrivaient vides côté Dolibarr : leur
valeur était perdue à l'enregistrement. Ils sont maintenant enregistrés
normalement.

### Connexion et démarrage plus fiables

- Une application qui se connecte avec un identifiant d'appareil invalide reçoit
  maintenant un message clair, au lieu d'une erreur du serveur.
- Sur un hébergement qui restreint l'accès aux fichiers (`open_basedir`), le
  journal PHP ne reçoit plus d'avertissement à chaque activation ou mise à jour
  d'un module SmartMaker.
- Quand plusieurs applications se connectent en même temps juste après
  l'installation, SmartAuth prépare sa configuration sans erreur.

### Correctifs des versions 2.0.62 à 2.0.66

- Sur Dolibarr 24, le couplage d'un téléphone par QR code et l'historique des
  connexions de l'onglet **SmartAuth** de la fiche utilisateur fonctionnent de
  nouveau.
- Sur Dolibarr 23 ou plus récent avec MySQL ou MariaDB, la première activation
  du module crée bien la table des connexions des applications.
- Sur MySQL ou MariaDB, les annotations ajoutées aux photos sont de nouveau
  conservées : elles étaient perdues à chaque rechargement.

### Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.68.
2. Désactivez puis réactivez le module SmartAuth dans **Configuration >
   Modules**. Cette étape est nécessaire : elle crée les réglages des listes de
   photos et répare la conservation des annotations de photos.

## Version 2.0.60

Version publiée le 20 octobre 2026.

### Les applications mobiles savent si le serveur répond

Une application mobile connectée à SmartAuth vérifie régulièrement que le
serveur est joignable, pour savoir si elle peut envoyer ce qu'elle a enregistré
hors connexion. Elle dispose désormais d'une adresse prévue pour cela, qui
répond sans connexion préalable, sans charger la base de données et sans
remplir le journal des requêtes de SmartAuth, même appelée toutes les minutes.

Jusqu'ici, cette vérification passait par des adresses qui demandaient une
connexion : l'application pouvait croire le serveur injoignable alors qu'il
répondait.

### Une installation incomplète est signalée clairement

Un module SmartMaker, comme SmartInterventions, a besoin de SmartAuth. Si
l'activation de SmartAuth échoue, par exemple parce qu'une de ses tables n'a pas
pu être créée, Dolibarr laisse pourtant le module SmartMaker activé. Son
application mobile échouait alors à la connexion sur une erreur de base de
données difficile à comprendre.

L'application reçoit maintenant un message indiquant que SmartAuth n'est pas
activé, et la cause est inscrite dans le journal de Dolibarr. Pour corriger,
activez SmartAuth dans **Configuration > Modules** : le message d'erreur affiché
à l'activation indique ce qui bloque.

### Des conflits de synchronisation résolus sur le bon objet

Quand une modification faite hors connexion entre en conflit avec une
modification faite entre-temps sur le serveur, SmartAuth conserve les deux
versions jusqu'à ce que l'utilisateur choisisse. Chaque conflit enregistre
désormais le type exact de l'objet concerné, et l'application le reçoit
directement au lieu de le déduire.

Le choix de l'utilisateur est ainsi appliqué avec les règles de ce type d'objet
(champs modifiables, droits), y compris quand un module SmartMaker ajoute ses
propres types d'objets à côté de ceux de SmartAuth.

### Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.60.
2. Désactivez puis réactivez le module SmartAuth dans **Configuration >
   Modules** : la réactivation ajoute la nouvelle information des conflits de
   synchronisation. Sans réactivation, tout continue de fonctionner, les
   conflits étant alors rattachés à leur type comme auparavant.

## Version 2.0.59

Version publiée le 20 octobre 2026.

### Le titre et la légende d'une photo restent dans le fichier

Quand une application mobile connectée à SmartAuth envoie une photo avec un
titre, une légende ou des mots-clés, ces informations peuvent désormais être
écrites dans le fichier de la photo lui-même, et plus seulement dans Dolibarr.

Une photo téléchargée depuis Dolibarr, copiée sur un poste ou transmise à un
client garde ainsi sa description. Les visionneuses et logiciels de photo
courants l'affichent, car elle est enregistrée au format standard XMP.

Les formats concernés sont le JPEG, le WebP et le PNG. L'image elle-même n'est
pas modifiée : sa qualité reste celle de l'envoi. Si la description est modifiée
plus tard, elle est réécrite dans le fichier sans être dupliquée.

Cette possibilité est utilisée par les applications mobiles qui transmettent ces
informations avec leurs photos. Si l'écriture échoue sur un fichier, la photo
est tout de même enregistrée telle qu'elle a été envoyée.

### Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.59.
2. Aucune réactivation du module n'est nécessaire : la nouveauté s'applique dès
   le remplacement des fichiers.

## Version 2.0.58

Version publiée le 16 octobre 2026.

La version 2.0.58 est une version de sécurité. Elle renforce la fin des
sessions ouvertes par connexion unique (SSO) auprès des services connectés à
SmartAuth. Nous vous recommandons de l'installer rapidement.

### Une session volée est entièrement coupée

Une application connectée à SmartAuth renouvelle régulièrement sa session. Chaque
renouvellement ne sert qu'une fois : si un ancien renouvellement est présenté de
nouveau, SmartAuth y voit le signe d'un vol et coupe toute la session.

Jusqu'ici, cette coupure ne touchait que les premiers renouvellements de la
session. Le plus récent, celui qu'utilisait encore l'application ou la personne
qui l'avait dérobé, restait valide. Désormais, la session est coupée en entier,
quel que soit le nombre de renouvellements déjà effectués.

### Une déconnexion prend effet partout en quelques minutes

Les services connectés par SSO vérifient eux-mêmes les autorisations que leur
remet SmartAuth et consultent régulièrement la liste de celles qui ont été
retirées. Plusieurs actions retiraient bien l'accès dans SmartAuth sans
l'inscrire sur cette liste : le service concerné continuait alors d'accepter la
personne jusqu'à une heure.

Les actions suivantes prennent maintenant effet sur tous les services connectés
en quelques minutes :

- le changement ou la réinitialisation du mot de passe ;
- la déconnexion, d'une session ou de toutes les sessions, depuis la page
  **Mon compte** ;
- la déconnexion depuis un service connecté ;
- la suppression du compte par son titulaire ;
- la coupure d'une session volée, décrite plus haut ;
- le retrait d'un accès demandé par une application connectée.

### Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.58.
2. Aucune réactivation du module n'est nécessaire : les corrections
   s'appliquent dès le remplacement des fichiers.

## Version 2.0.56

Version publiée le 12 octobre 2026.

La version 2.0.56 est une version de corrections. Après la mise à jour,
**désactivez puis réactivez le module** (voir "Mise à jour" plus bas) : la
correction des index ne prend effet qu'à la réactivation.

### Les applications mobiles restent connectées

Lorsqu'une application mobile renouvelle sa session, SmartAuth vérifie que le
jeton présenté n'a pas déjà servi. Jusqu'ici, si la base de données était
momentanément indisponible à cet instant, SmartAuth concluait à un vol de jeton
et déconnectait l'appareil.

Désormais, une panne de la base renvoie une erreur temporaire : la session est
conservée et l'application réessaie d'elle-même. Un jeton réellement réutilisé
reste traité comme une attaque.

### Activation du module vérifiée

À l'activation, SmartAuth vérifie que chacune de ses tables a bien été créée. Si
l'une manque, l'activation est refusée et un message indique les tables en
cause, au lieu d'un module activé qui échoue ensuite à la première connexion.

### Index complets sous PostgreSQL

Plusieurs tables du module partageaient les mêmes noms d'index. Sous
PostgreSQL, seul le premier de chaque nom était créé, et les autres tables
restaient sans index sur ces colonnes. Chaque index porte maintenant le nom de
sa table. Sous MySQL et MariaDB, les anciens index sont remplacés par les
nouveaux lors de la réactivation du module.

### Réponses aux mails rattachées au bon dossier

Les mails envoyés par SmartAuth (réinitialisation de mot de passe, inscription,
alerte de nouvelle connexion, confirmation d'une adresse alternative) portent
l'identifiant de suivi Dolibarr de leur destinataire. Si vous utilisez le
collecteur d'e-mails de Dolibarr, une réponse à l'un de ces mails est rattachée à
l'utilisateur, à l'adhérent ou au tiers concerné.

### Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.56.
2. Dans **Accueil > Configuration > Modules**, désactivez puis réactivez
   SmartAuth. La réactivation crée les index manquants et retire les anciens
   noms d'index.
3. Si la réactivation est refusée, le message liste les tables absentes :
   vérifiez les droits de l'utilisateur de la base de données, puis réactivez de
   nouveau.

## Version 2.0.54

Version publiée le 7 octobre 2026.

La version 2.0.54 fait suite à un audit de sécurité complet du module. Elle
rassemble aussi le contenu de la 2.0.52, qui n'a pas été diffusée : la
réinitialisation de mot de passe des adhérents décrite plus bas en fait partie.

Après la mise à jour, **désactivez puis réactivez le module** (voir la dernière
section) : plusieurs corrections ne prennent effet qu'à la réactivation.

### Qui voit quoi dans l'administration

Le tableau de bord, la liste des jetons, la liste des appareils et les journaux
de connexion exigent désormais le droit de lecture SmartAuth. Ils n'affichent
plus que les données de l'entité courante.

Sur l'onglet **SmartAuth** de la fiche utilisateur et dans la liste des jetons,
un utilisateur ne peut révoquer, renommer ou supprimer que ses propres jetons.
Les opérations sur les jetons des autres utilisateurs sont réservées aux
administrateurs. Supprimer un appareil révoque maintenant ses jetons.

Les liens d'action (révocation, suppression, renommage, liens de la page de
configuration) sont protégés contre les requêtes forgées : un lien piégé ouvert
par un administrateur n'a plus d'effet.

Renommer un jeton fonctionne de nouveau : le nom est enregistré sur l'appareil
correspondant.

### Mots de passe et sessions

- Une réinitialisation de mot de passe révoque toujours les sessions OAuth2, en
  plus des jetons des applications mobiles.
- Pour un adhérent qui possède aussi un compte utilisateur, le nouveau mot de
  passe est écrit sur les deux identités : la connexion à l'application ne
  refuse plus le mot de passe qui vient d'être choisi.
- Changer son mot de passe depuis la page de compte déconnecte les autres
  sessions.
- La suppression de son compte par l'utilisateur révoque aussi ses sessions
  mobiles et anonymise le contact et le tiers associés.
- Les tentatives de connexion SSO sont limitées par adresse et par identifiant.

### Connexion unique au back-office Dolibarr

La connexion au back-office Dolibarr par SmartAuth fonctionne désormais :
le retour de l'authentification atteint le module, et la page de connexion
accepte les utilisateurs internes. L'adresse de retour du client OAuth
`dolibarr-erp` devient `<adresse de Dolibarr>/index.php?afteroauthloginreturn=1`.
La réactivation du module ajoute cette adresse au client existant.

Si vous avez déclaré un autre client OAuth pour le back-office, ajoutez vous-même
cette adresse de retour dans sa fiche. Voir [OAuth2 et OpenID Connect](/smartauth/oauth).

La page de consentement affiche correctement les adhérents. Une application qui
demande une nouvelle authentification ne provoque plus de boucle de connexion.

### Synchronisation hors ligne

La synchronisation des applications mobiles applique les mêmes règles de
visibilité que l'API : un utilisateur qui ne voit que ses projets ou ses
événements n'en récupère pas d'autres par la synchronisation. Les conflits de
synchronisation ne conservent plus les champs sensibles, et une modification
malformée est signalée pour elle seule au lieu de bloquer tout l'envoi.

### Notifications push

Les notifications sont envoyées aux destinataires selon leurs droits d'entité et
de groupe. Le journal des envois peut être purgé par un administrateur.

### Corrections de bugs

- La liste des applications s'affiche de nouveau sur les bases MySQL.
- La recherche globale des listes de jetons, de journaux et d'appareils
  fonctionne de nouveau.
- La liste des clients OAuth affiche tous les clients quand aucun filtre de
  statut n'est choisi.
- La page de déconnexion OAuth affiche de nouveau le message de révocation.
- Plusieurs erreurs fatales sur certains types d'extrafields sont corrigées.
- Les accents français sont restaurés dans les traductions.

### Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.54.
2. Dans **Accueil > Configuration > Modules**, désactivez puis réactivez
   SmartAuth. La réactivation ajoute des index sur les tables de jetons, active
   la tâche planifiée de nettoyage et met à jour l'adresse de retour du client
   `dolibarr-erp`.
3. Vérifiez que les utilisateurs qui consultent le tableau de bord, les jetons ou
   les journaux disposent bien du droit de lecture SmartAuth. Voir
   [Configuration](/smartauth/configuration).
