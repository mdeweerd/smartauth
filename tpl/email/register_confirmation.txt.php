<?php
/**
 * register_confirmation.txt.php
 *
 * Plain-text body of the registration confirmation email.
 *
 * Variables: $confirmUrl, $clientName, $clientLogoUrl, $issuer
 */
?>
Bonjour,

<?php if (!empty($clientName)): ?>
Vous venez de créer un compte pour accéder à <?= $clientName ?> via le portail
SmartAuth (<?= $issuer ?>).
<?php else: ?>
Vous venez de créer un compte sur <?= $issuer ?>.
<?php endif; ?>

Pour activer votre compte et choisir votre mot de passe, cliquez sur le lien suivant
(valable 24 heures) :

<?= $confirmUrl ?>

Si vous n'êtes pas à l'origine de cette demande, ignorez ce message ; aucun
compte ne sera activé sans confirmation explicite.

--
L'équipe CAP-REL
<?= $issuer ?>
