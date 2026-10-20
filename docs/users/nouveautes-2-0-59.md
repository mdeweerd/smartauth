---
title: "Nouveautés de la version 2.0.59"
weight: 290
description: "Les photos envoyées depuis les applications mobiles gardent leur titre, leur légende et leurs mots-clés dans le fichier lui-même avec la version 2.0.59 de SmartAuth."
---

# Nouveautés de la version 2.0.59

## Le titre et la légende d'une photo restent dans le fichier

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

## Mise à jour

1. Remplacez le dossier `smartauth` par celui de l'archive 2.0.59.
2. Aucune réactivation du module n'est nécessaire : la nouveauté s'applique dès
   le remplacement des fichiers.
