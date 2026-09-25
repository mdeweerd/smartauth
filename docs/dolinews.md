---
title: "SmartAuth 2.0.52 : amélioration de la sécurité"
summary: "Un adhérent qui possède aussi un compte utilisateur Dolibarr voyait sa réinitialisation de mot de passe confirmée, puis sa connexion refusée : le nouveau mot de passe n'était écrit que sur la fiche adhérent. SmartAuth passe maintenant par l'objet Dolibarr, qui tient les deux identités en phase, vide la colonne de mot de passe en clair et révoque les sessions en cours."
type: release
version: "2.0.52"
focus: bugfix_major
project: smartauth
maturity: stable
compat_status: declared
dolibarr_min: 18
dolibarr_max: 24
locale: fr_FR
---

## Un mot de passe réinitialisé qui n'ouvrait rien

Dolibarr range un mot de passe par identité connectable, pas par personne. Un
adhérent d'association qui dispose en plus d'un compte utilisateur en porte donc
deux, reliés entre eux. L'espace adhérent authentifie contre la fiche adhérent,
les applications SmartMaker contre le compte utilisateur.

La réinitialisation n'écrivait le nouveau mot de passe que sur la fiche
adhérent. L'adhérent recevait la confirmation que son mot de passe était changé,
puis se voyait refuser la connexion à son application : celle-ci interrogeait
l'autre identité, restée sur l'ancien mot de passe.

SmartAuth écrit désormais par l'objet Dolibarr plutôt que par une mise à jour
directe en base. Dolibarr propage lui-même le mot de passe vers le compte
utilisateur lié, et les deux identités de la même personne restent en phase.

## L'ancien mot de passe cesse d'être accepté

Par compatibilité avec de très anciennes versions, Dolibarr accepte encore un
mot de passe conservé en clair lorsque la vérification de l'empreinte échoue.
L'écriture directe précédente laissait ce champ intact : sur une base qui le
renseignait encore, l'ancien mot de passe continuait d'ouvrir le compte après la
réinitialisation. Passer par l'objet le vide, comme le fait Dolibarr partout
ailleurs.

## Les sessions des deux identités sont révoquées

Une réinitialisation coupait déjà les sessions de l'identité concernée, pour
qu'un jeton obtenu avant le changement ne survive pas. Les deux identités
partageant maintenant le même mot de passe, les jetons JWT et OAuth2 des deux
sont révoqués ensemble.

De la même façon, l'obligation de changer de mot de passe à la prochaine
connexion est levée sur le compte utilisateur lié, et plus seulement sur celui
que désignait le lien de réinitialisation.

Les comptes de portail ne sont pas concernés : ils sont rattachés à une société
et non à une personne, et n'ont donc pas d'identité liée avec laquelle se
synchroniser.
