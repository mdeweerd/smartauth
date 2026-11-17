<?php
/**
 * register_password.tpl.php
 *
 * Second step of the self-service registration: the holder of the address,
 * who opened the link of the confirmation email, chooses the password. The
 * account is activated only when this form is submitted.
 *
 * Expected variables:
 * - $token: string Plain register token of the link, sent back with the form
 * - $csrfToken: string CSRF token for POST /register/confirm
 * - $errors: array<string,string> Field-level error messages keyed by field
 * - $issuer: string Issuer URL
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 * License: AGPL-3.0+
 */

$pageTitle = 'Choisir votre mot de passe';
$pageClass = 'register-page';

$token = $token ?? '';
$errors = $errors ?? [];

include dol_buildpath('/smartauth/tpl/layout.tpl.php', 0);

$h = function ($value) {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};
?>
    <div class="login-container">
        <div class="login-header">
            <img src="/assets/img/logo.svg" alt="SmartAuth" class="logo" onerror="this.style.display='none'">
            <p class="page-eyebrow">Portail SSO</p>
            <h1>Choisir votre mot de passe</h1>
        </div>

        <?php if (!empty($errors['_global'])): ?>
        <div class="alert alert-error" role="alert">
            <?= $h($errors['_global']) ?>
        </div>
        <?php endif; ?>

        <p>Votre adresse e-mail est confirmée. Choisissez le mot de passe de votre compte pour l'activer.</p>

        <form method="POST" action="/register/confirm" class="login-form" novalidate data-submit-once>
            <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
            <input type="hidden" name="token" value="<?= $h($token) ?>">

            <div class="form-group">
                <label for="password">Mot de passe</label>
                <input type="password"
                       id="password"
                       name="password"
                       required
                       autofocus
                       autocomplete="new-password"
                       aria-describedby="password-hint"
                       aria-invalid="<?= isset($errors['password']) ? 'true' : 'false' ?>">
                <span id="password-hint" class="form-hint">12 caractères minimum, majuscules, minuscules et chiffres.</span>
                <?php if (isset($errors['password'])): ?>
                    <span class="field-error" role="alert"><?= $h($errors['password']) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-group">
                <label for="password_confirm">Confirmation du mot de passe</label>
                <input type="password"
                       id="password_confirm"
                       name="password_confirm"
                       required
                       autocomplete="new-password"
                       aria-invalid="<?= isset($errors['password_confirm']) ? 'true' : 'false' ?>">
                <?php if (isset($errors['password_confirm'])): ?>
                    <span class="field-error" role="alert"><?= $h($errors['password_confirm']) ?></span>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn btn-primary">Activer mon compte</button>
        </form>
    </div>
<?php include dol_buildpath('/smartauth/tpl/layout-footer.tpl.php', 0); ?>
