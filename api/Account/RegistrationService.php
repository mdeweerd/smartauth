<?php

/**
 * RegistrationService.php
 *
 * Self-service account registration for SmartAuth.
 *
 * Creates a Dolibarr prospect (`llx_societe` with prospect flag), a contact
 * (`llx_socpeople`) and an inactive portal account
 * (`llx_societe_account.status=0, site='smartauth', fk_soc=<thirdparty>`,
 * login=email). Sends a one-shot email-validation token (purpose 'register',
 * subject_type 'account') with a 24h TTL. Confirmation flips the account to
 * status=1.
 *
 * Note: the self-service subject is now a portal account
 * (llx_societe_account), aligned with the SmartAuth subject model (see
 * documentation/SPEC_SMARTAUTH_SUBJECT.md). confirmRegistration still handles
 * legacy 'user' tokens issued before this cutover. resendConfirmation and
 * lookupByEmail still operate on the legacy llx_user path (known limitation:
 * they do not yet cover the new account-based registrations).
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Api\Account;

use SmartAuth\Api\OAuth2\OAuthConfig;
use SmartAuth\Api\OAuth2\SubjectAuthenticator;
use SmartAuth\Api\RateLimiter;

// isStrongPassword() delegates to PasswordPolicy::validate(); production has no
// composer autoload, so wire the class explicitly to avoid a "Class
// PasswordPolicy not found" fatal on the self-registration path.
dol_include_once('/smartauth/api/Account/PlainTextMail.php');
dol_include_once('/smartauth/api/OAuth2/SubjectAuthenticator.php');
dol_include_once('/smartauth/api/PasswordPolicy.php');
dol_include_once('/smartauth/api/RateLimiter.php');
dol_include_once('/smartauth/class/smartauthoauthtoken.class.php');

class RegistrationService
{
    public const ERR_INVALID_EMAIL = -1;
    public const ERR_WEAK_PASSWORD = -2;
    public const ERR_EMAIL_TAKEN = -3;
    public const ERR_THIRDPARTY_FAILED = -4;
    public const ERR_CONTACT_FAILED = -5;
    public const ERR_USER_FAILED = -6;
    public const ERR_TOKEN_FAILED = -7;
    public const ERR_EMAIL_FAILED = -8;
    public const ERR_INTERNAL = -9;
    public const ERR_TOKEN_INVALID = -10;
    public const ERR_USER_NOT_FOUND = -11;
    public const ERR_ACCOUNT_NOT_DELETABLE = -12;

    /** Rate limiter buckets of the lookup mail, keyed by recipient address */
    private const RATE_ACTION_LOOKUP_MAIL = 'register_lookup_mail';
    private const RATE_ACTION_LOOKUP_MAIL_DAY = 'register_lookup_mail_day';
    private const LOOKUP_MAILS_PER_DAY = 5;

    /**
     * @var \DoliDB
     */
    private $db;

    /**
     * @var EmailValidationToken
     */
    private $tokens;

    /**
     * Optional injection for tests.
     *
     * @var callable|null fn(string $to, string $subject, string $textBody, string $htmlBody): bool
     */
    private $emailSender;

    /**
     * @param \DoliDB $db Database handle
     */
    public function __construct($db, ?callable $emailSender = null)
    {
        $this->db = $db;
        $this->tokens = new EmailValidationToken($db);
        $this->emailSender = $emailSender;
    }

    /**
     * Start a registration. Atomically:
     *   1. Validates inputs.
     *   2. Refuses if the email is already used (caller must NOT differentiate
     *      this from "new email" in HTTP responses to avoid enumeration; this
     *      method returns ERR_EMAIL_TAKEN to the caller for control flow).
     *   3. Creates a thirdparty (prospect), a contact and an inactive portal
     *      account WITHOUT password.
     *   4. Generates a token and sends the validation email.
     *
     * The password is chosen when the link of the email is opened
     * (confirmRegistration()), not here: a password set by whoever submits the
     * form would let a stranger register someone else's address and own the
     * account as soon as its holder clicks the link.
     *
     * On any failure after the thirdparty was created, the partial state is
     * rolled back via DB transaction.
     *
     * @param string      $email
     * @param string|null $firstname
     * @param string|null $lastname
     * @param int|null    $clientPkContext Client OAuth2 row id that initiated the registration (optional, for branding/logging)
     * @param string      $ip          Source IP (audit)
     * @param string|null $continueUrl Optional URL to resume the OAuth2 flow after confirmation (validated by caller)
     * @return array{user_id?:int, token_sent_to_email?:string, error?:int} Either ['user_id'=>int,'token_sent_to_email'=>string] or ['error'=>int]
     */
    public function startRegistration(
        string $email,
        ?string $firstname,
        ?string $lastname,
        ?int $clientPkContext,
        string $ip,
        ?string $continueUrl = null
    ): array {
        global $conf;

        $email = strtolower(trim($email));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            dol_syslog('[SmartAuth] RegistrationService: invalid email format', LOG_INFO);
            return ['error' => self::ERR_INVALID_EMAIL];
        }

        $this->db->begin();

        // Claim the address first: its unique index makes a concurrent
        // registration of the same address wait for this one, then find the
        // account it created (the check below alone was a check-then-create
        // race, llx_societe_account has no unique key on the login).
        if (!$this->claimAddress($email)) {
            $this->db->rollback();
            return ['error' => self::ERR_EMAIL_TAKEN];
        }

        if ($this->emailAlreadyKnown($email)) {
            $this->db->rollback();
            dol_syslog('[SmartAuth] RegistrationService: email already known: ' . $email, LOG_INFO);
            return ['error' => self::ERR_EMAIL_TAKEN];
        }

        $thirdpartyId = $this->createProspect($email, $firstname, $lastname);
        if ($thirdpartyId <= 0) {
            $this->db->rollback();
            return ['error' => self::ERR_THIRDPARTY_FAILED];
        }

        $contactId = $this->createContact($thirdpartyId, $email, $firstname, $lastname);
        if ($contactId <= 0) {
            $this->db->rollback();
            return ['error' => self::ERR_CONTACT_FAILED];
        }

        $accountId = $this->createInactivePortalAccount($thirdpartyId, $contactId, $email);
        if ($accountId <= 0) {
            $this->db->rollback();
            return ['error' => self::ERR_USER_FAILED];
        }

        $plainToken = EmailValidationToken::generatePlainToken();
        $context = [];
        if ($continueUrl !== null && $continueUrl !== '') {
            $context['continue'] = $continueUrl;
        }
        if ($clientPkContext !== null && $clientPkContext > 0) {
            $context['client_pk'] = $clientPkContext;
        }

        // The self-service subject is now a portal account (llx_societe_account),
        // so the register token carries an `account` subject (fk_user = 0).
        $tokenRowId = $this->tokens->create(
            0,
            EmailValidationToken::PURPOSE_REGISTER,
            EmailValidationToken::hashToken($plainToken),
            OAuthConfig::getRegisterTokenTTL(),
            $ip,
            $context !== [] ? $context : null,
            (int) $conf->entity,
            'account',
            $accountId,
            null
        );
        if ($tokenRowId <= 0) {
            $this->db->rollback();
            return ['error' => self::ERR_TOKEN_FAILED];
        }

        if (!$this->sendValidationEmail($email, $plainToken, $clientPkContext, $continueUrl, 'thi' . $thirdpartyId)) {
            $this->db->rollback();
            return ['error' => self::ERR_EMAIL_FAILED];
        }

        $this->releaseAddress($email);
        $this->db->commit();

        dol_syslog('[SmartAuth] RegistrationService: registration started for account_id=' . $accountId, LOG_INFO);

        return [
            'account_id' => $accountId,
            'subject_type' => 'account',
            'token_sent_to_email' => $email,
        ];
    }

    /**
     * Subject type of an active 'register' token: 'account' (the password is
     * chosen on confirmation), 'user' (legacy registration, password already
     * set), or null when the token is unknown, expired or used. Reads only.
     *
     * @param string $plainToken
     * @return string|null
     */
    public function registrationTokenSubject(string $plainToken): ?string
    {
        if ($plainToken === '') {
            return null;
        }
        $row = $this->tokens->findActive(
            EmailValidationToken::hashToken($plainToken),
            EmailValidationToken::PURPOSE_REGISTER
        );
        if ($row === null) {
            return null;
        }
        return (string) ($row['subject_type'] ?? 'user');
    }

    /**
     * Confirm a registration by consuming a 'register' token.
     *
     * On success: marks the token used, activates the subject and returns its
     * id along with the optional `continue` URL stored at registration time.
     * A portal account gets the password chosen here (it has none before);
     * a legacy 'user' registration already has one and ignores $password.
     * On failure returns a negative error code.
     *
     * @param string      $plainToken
     * @param string|null $password Password chosen on the confirmation page
     * @return array{user_id?:int, account_id?:int, continue?:string|null, error?:int}
     */
    public function confirmRegistration(string $plainToken, ?string $password = null): array
    {
        if ($plainToken === '') {
            return ['error' => self::ERR_TOKEN_INVALID];
        }

        $row = $this->tokens->findActive(
            EmailValidationToken::hashToken($plainToken),
            EmailValidationToken::PURPOSE_REGISTER
        );
        if ($row === null) {
            dol_syslog('[SmartAuth] RegistrationService: confirmRegistration - token not found / expired / used', LOG_INFO);
            return ['error' => self::ERR_TOKEN_INVALID];
        }

        $subjectType = (string) ($row['subject_type'] ?? 'user');

        // Activation target depends on the subject the token was issued for.
        if ($subjectType === 'account') {
            $accountId = (int) ($row['fk_societe_account'] ?? 0);
            if ($accountId <= 0) {
                return ['error' => self::ERR_TOKEN_INVALID];
            }
            if ($password === null || !self::isPasswordStrongEnough($password)) {
                dol_syslog('[SmartAuth] RegistrationService: confirmRegistration - password missing or rejected by policy', LOG_INFO);
                return ['error' => self::ERR_WEAK_PASSWORD];
            }

            $this->db->begin();
            if (!$this->tokens->markUsed((int) $row['rowid'])) {
                $this->db->rollback();
                return ['error' => self::ERR_INTERNAL];
            }
            $sql = "UPDATE " . MAIN_DB_PREFIX . "societe_account SET status = 1,";
            $sql .= " pass_encoding = 'dolhash',";
            $sql .= " pass_crypted = '" . $this->db->escape(dol_hash($password)) . "'";
            $sql .= " WHERE rowid = " . ((int) $accountId);
            if (!$this->db->query($sql)) {
                dol_syslog('[SmartAuth] RegistrationService: failed to activate account ' . $accountId, LOG_ERR);
                $this->db->rollback();
                return ['error' => self::ERR_INTERNAL];
            }
            $this->db->commit();

            dol_syslog('[SmartAuth] RegistrationService: registration confirmed for account_id=' . $accountId, LOG_INFO);

            return [
                'account_id' => $accountId,
                'subject_type' => 'account',
                'continue' => $this->extractContinueUrl($row),
            ];
        }

        // Legacy 'user' subject (registrations created before the societe_account cutover).
        $userId = (int) $row['fk_user'];
        if ($userId <= 0) {
            return ['error' => self::ERR_TOKEN_INVALID];
        }

        if (!class_exists('User')) {
            require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
        }

        $user = new \User($this->db);
        if ($user->fetch($userId) <= 0) {
            dol_syslog('[SmartAuth] RegistrationService: confirmRegistration - user ' . $userId . ' not found', LOG_ERR);
            return ['error' => self::ERR_USER_NOT_FOUND];
        }

        // Defence in depth on the activation itself. fetchUserByEmail now
        // refuses to issue a token for an internal user, but a token minted
        // before that fix is still sitting in llx_smartauth_email_validation
        // and would activate a staff account on redemption. An internal user
        // (fk_soc = 0) is never a self-service subject: refuse, and say the
        // same thing an unknown token says.
        if ((int) ($user->socid ?? 0) === 0) {
            dol_syslog(
                '[SmartAuth] RegistrationService: confirmRegistration refused, user ' . $userId
                . ' is an internal user (fk_soc = 0), not a self-service subject',
                LOG_WARNING
            );
            return ['error' => self::ERR_TOKEN_INVALID];
        }

        $admin = $this->getSystemUser();
        if ($admin === null) {
            return ['error' => self::ERR_INTERNAL];
        }

        $this->db->begin();

        if (!$this->tokens->markUsed((int) $row['rowid'])) {
            $this->db->rollback();
            return ['error' => self::ERR_INTERNAL];
        }

        if ((int) ($user->statut ?? 0) !== 1) {
            // Dolibarr's User::update() does not persist statut. Write it
            // directly so the activation is materialised in the database.
            $sql = "UPDATE " . MAIN_DB_PREFIX . "user SET statut = 1 WHERE rowid = " . ((int) $userId);
            if (!$this->db->query($sql)) {
                dol_syslog('[SmartAuth] RegistrationService: failed to activate user ' . $userId, LOG_ERR);
                $this->db->rollback();
                return ['error' => self::ERR_INTERNAL];
            }
            $user->statut = 1;
        }

        $this->db->commit();

        dol_syslog('[SmartAuth] RegistrationService: registration confirmed for user_id=' . $userId, LOG_INFO);

        return [
            'user_id' => $userId,
            'continue' => $this->extractContinueUrl($row),
        ];
    }

    /**
     * Pull the optional `continue` URL out of a token row's JSON context.
     *
     * @param array $row
     * @return string|null
     */
    private function extractContinueUrl(array $row): ?string
    {
        if (empty($row['context'])) {
            return null;
        }
        $decoded = json_decode((string) $row['context'], true);
        if (is_array($decoded) && !empty($decoded['continue']) && is_string($decoded['continue'])) {
            return $decoded['continue'];
        }
        return null;
    }

    /**
     * Resend a registration confirmation email if a non-active account
     * exists for that email and the cooldown is over.
     *
     * Always returns true (the controller emits a generic response) to keep
     * the enumeration mitigation: an attacker cannot tell whether or not a
     * pending account exists for the given address.
     *
     * @param string $email
     * @param string $ip
     * @return bool
     */
    public function resendConfirmation(string $email, string $ip): bool
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return true;
        }

        $userRow = $this->fetchInactiveUserByEmail($email);
        if ($userRow === null) {
            return true;
        }
        $userId = (int) $userRow['rowid'];

        $cooldown = OAuthConfig::getRegisterResendCooldown();
        $lastDatec = $this->tokens->lastActiveDatec($userId, EmailValidationToken::PURPOSE_REGISTER);
        if ($lastDatec !== null && (dol_now() - $lastDatec) < $cooldown) {
            dol_syslog('[SmartAuth] RegistrationService: resend skipped, cooldown active for user_id=' . $userId, LOG_DEBUG);
            return true;
        }

        $this->tokens->invalidateActiveForUser($userId, EmailValidationToken::PURPOSE_REGISTER);

        $plain = EmailValidationToken::generatePlainToken();
        $rowId = $this->tokens->create(
            $userId,
            EmailValidationToken::PURPOSE_REGISTER,
            EmailValidationToken::hashToken($plain),
            OAuthConfig::getRegisterTokenTTL(),
            $ip,
            null
        );
        if ($rowId <= 0) {
            return true;
        }

        $this->sendValidationEmail($email, $plain, null, null, 'use' . $userId);

        dol_syslog('[SmartAuth] RegistrationService: resend confirmation issued for user_id=' . $userId, LOG_INFO);
        return true;
    }

    /**
     * Send a "you already have an account" courtesy email if a SmartAuth
     * account is registered for that email. Always returns true to keep
     * the response indistinguishable from the "no account" case.
     *
     * @param string $email
     * @param string $ip
     * @return bool
     */
    public function lookupByEmail(string $email, string $ip): bool
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return true;
        }

        $userRow = $this->fetchActiveUserByEmail($email);
        if ($userRow === null) {
            return true;
        }
        $userId = (int) $userRow['rowid'];

        if (!$this->lookupMailAllowedFor($email)) {
            return true;
        }

        // Generate an email_change token so the recipient can opt to add
        // this address as an alternative for a service. The choice of which
        // service is made on the form opened by the link.
        $plain = EmailValidationToken::generatePlainToken();
        $context = ['source' => 'lookup_by_email'];
        $rowId = $this->tokens->create(
            $userId,
            EmailValidationToken::PURPOSE_EMAIL_CHANGE,
            EmailValidationToken::hashToken($plain),
            OAuthConfig::getRegisterTokenTTL(),
            $ip,
            $context
        );

        $alternativeUrl = null;
        if ($rowId > 0) {
            $alternativeUrl = OAuthConfig::getIssuer() . '/email-alternative/confirm?token=' . urlencode($plain);
        }

        $this->sendLookupEmail(
            $email,
            (string) ($userRow['login'] ?? ''),
            (string) ($userRow['firstname'] ?? ''),
            (string) ($userRow['lastname'] ?? ''),
            $alternativeUrl,
            $userId
        );

        dol_syslog('[SmartAuth] RegistrationService: lookupByEmail issued for user_id=' . $userId, LOG_INFO);
        return true;
    }

    /**
     * Per-recipient throttle of the lookup mail. The route itself is only
     * limited per source address, so without it a sender rotating addresses
     * could flood one mailbox (and the validation table). One mail per resend
     * cooldown and LOOKUP_MAILS_PER_DAY per day; a refusal is not counted, so
     * the flood does not extend its own window. Silent: the caller answers
     * the same page whatever happens.
     *
     * @param string $email Normalized (trimmed, lowercased) address
     * @return bool
     */
    private function lookupMailAllowedFor(string $email): bool
    {
        $limiter = new RateLimiter($this->db);
        $cooldown = $limiter->enforceLimit($email, self::RATE_ACTION_LOOKUP_MAIL, 1, max(1, OAuthConfig::getRegisterResendCooldown()), false);
        if (empty($cooldown['allowed'])) {
            dol_syslog('[SmartAuth] RegistrationService: lookup mail skipped, cooldown active for this address', LOG_NOTICE);
            return false;
        }
        $daily = $limiter->enforceLimit($email, self::RATE_ACTION_LOOKUP_MAIL_DAY, self::LOOKUP_MAILS_PER_DAY, 86400, false);
        if (empty($daily['allowed'])) {
            dol_syslog('[SmartAuth] RegistrationService: lookup mail skipped, daily cap reached for this address', LOG_NOTICE);
            return false;
        }
        return true;
    }

    /**
     * Fetch an inactive (statut=0) Dolibarr user by email.
     *
     * @param string $email
     * @return array{rowid:int,login:string,firstname:string,lastname:string}|null
     */
    private function fetchInactiveUserByEmail(string $email): ?array
    {
        return $this->fetchUserByEmail($email, 0);
    }

    /**
     * Fetch an active (statut=1) Dolibarr user by email.
     *
     * @param string $email
     * @return array{rowid:int,login:string,firstname:string,lastname:string}|null
     */
    private function fetchActiveUserByEmail(string $email): ?array
    {
        return $this->fetchUserByEmail($email, 1);
    }

    /**
     * Fetch a Dolibarr user by email + statut.
     *
     * @param string $email
     * @param int    $statut
     * @return array{rowid:int,login:string,firstname:string,lastname:string}|null
     */
    private function fetchUserByEmail(string $email, int $statut): ?array
    {
        // Two clauses that are NOT hygiene, they are the frontier of this
        // endpoint. /register/resend and /register/confirm are public and
        // unauthenticated: matching on the email and statut alone let anyone
        // knowing (or guessing) the address of a DISABLED Dolibarr account
        // trigger its reactivation mail, across entities, including an
        // internal staff account that never went through self-service.
        //
        // - entity: a public registration flow stays inside the entity it is
        //   served from (plus the entities shared with it).
        // - fk_soc != 0: an internal user (fkSoc = 0, cf TokenSubject::
        //   isInternalUser and the two-silo decision) is never a self-service
        //   subject. Only an external, company-attached account is.
        $sql = "SELECT rowid, login, firstname, lastname FROM " . MAIN_DB_PREFIX . "user";
        $sql .= " WHERE LOWER(email) = '" . $this->db->escape($email) . "'";
        $sql .= " AND statut = " . ((int) $statut);
        $sql .= " AND entity IN (" . getEntity('user') . ")";
        $sql .= " AND fk_soc IS NOT NULL AND fk_soc <> 0";
        $sql .= " LIMIT 1";

        $resql = $this->db->query($sql);
        if (!$resql) {
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        if (!$obj) {
            return null;
        }
        return [
            'rowid' => (int) $obj->rowid,
            'login' => (string) ($obj->login ?? ''),
            'firstname' => (string) ($obj->firstname ?? ''),
            'lastname' => (string) ($obj->lastname ?? ''),
        ];
    }

    /**
     * Send the courtesy "you already have an account" email used by
     * /lookup-by-email.
     *
     * @param string      $to
     * @param string      $login
     * @param string      $firstname
     * @param string      $lastname
     * @param string|null $alternativeUrl URL to add this email as alternative on a service (or null)
     * @param int         $userId         Dolibarr user owning the account
     * @return bool
     */
    private function sendLookupEmail(
        string $to,
        string $login,
        string $firstname,
        string $lastname,
        ?string $alternativeUrl,
        int $userId
    ): bool {
        $issuer = OAuthConfig::getIssuer();
        $loginUrl = $issuer . '/login';

        $textTpl = __DIR__ . '/../../tpl/email/lookup_existing_account.txt.php';
        $htmlTpl = __DIR__ . '/../../tpl/email/lookup_existing_account.html.php';

        $vars = [
            'issuer' => $issuer,
            'loginUrl' => $loginUrl,
            'alternativeUrl' => $alternativeUrl,
            'login' => $login,
            'firstname' => $firstname,
            'lastname' => $lastname,
        ];

        $textBody = $this->renderTemplate($textTpl, $vars);
        $htmlBody = $this->renderTemplate($htmlTpl, $vars);
        $subject = 'Vous avez déjà un compte chez nous';

        if ($this->emailSender !== null) {
            return (bool) call_user_func($this->emailSender, $to, $subject, $textBody, $htmlBody);
        }
        return $this->dispatchEmailViaDolibarr($to, $subject, $htmlBody, 'use' . $userId, 'SmartAuthAccountLookup');
    }

    /**
     * Self-service account deletion. Allowed only when:
     *   - the user is external (fk_soc != 0)
     *   - the linked thirdparty is in prospect mode (client=0)
     *   - no contract exists for that thirdparty (active or closed)
     *
     * On success: anonymises the user (login/email/firstname/lastname),
     * disables it (statut=0), revokes all OAuth2 tokens, deletes
     * oauth_consents and email_validation rows.
     *
     * @param int $fkUser User row id
     * @return int User id on success, or a negative error code
     */
    public function deleteSelfServiceAccount(int $fkUser): int
    {
        if ($fkUser <= 0) {
            return self::ERR_USER_NOT_FOUND;
        }

        if (!class_exists('User')) {
            require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
        }

        $user = new \User($this->db);
        if ($user->fetch($fkUser) <= 0) {
            return self::ERR_USER_NOT_FOUND;
        }

        // Dolibarr User::fetch() loads fk_soc into $this->socid (legacy
        // attribute name). Read both as a defensive fallback.
        $thirdpartyId = (int) ($user->socid ?? $user->fk_soc ?? 0);
        if ($thirdpartyId <= 0) {
            dol_syslog('[SmartAuth] RegistrationService: deleteSelfServiceAccount refused - not an external user', LOG_INFO);
            return self::ERR_ACCOUNT_NOT_DELETABLE;
        }

        if (!$this->isThirdpartyDeletableProspect($thirdpartyId)) {
            dol_syslog('[SmartAuth] RegistrationService: deleteSelfServiceAccount refused - thirdparty has contracts or is a client', LOG_INFO);
            return self::ERR_ACCOUNT_NOT_DELETABLE;
        }

        $admin = $this->getSystemUser();
        if ($admin === null) {
            return self::ERR_INTERNAL;
        }

        $this->db->begin();

        // Revoke OAuth2 tokens for this user (cascade across clients) and
        // publish their jti: the user is disabled in SQL below, so no
        // USER_ENABLEDISABLE trigger tells the resource servers.
        if (\SmartAuthOAuthToken::revokeAllForUser($this->db, $fkUser, 'account_deleted') < 0) {
            dol_syslog('[SmartAuth] RegistrationService: failed to revoke tokens for user ' . $fkUser, LOG_ERR);
            $this->db->rollback();
            return self::ERR_INTERNAL;
        }

        // Delete OAuth2 consents (no longer needed once the account is gone)
        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "smartauth_oauth_consents";
        $sql .= " WHERE fk_user = " . ((int) $fkUser);
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] RegistrationService: failed to delete consents for user ' . $fkUser, LOG_ERR);
            $this->db->rollback();
            return self::ERR_INTERNAL;
        }

        // Mobile sessions: JWT tokens and their families, then the devices.
        // Revoking OAuth2 alone left the apps of the deleted account working.
        $revocations = array(
            'JWT tokens' => "UPDATE " . MAIN_DB_PREFIX . "smartauth_auth SET status = 9"
                . " WHERE fk_authid = " . ((int) $fkUser) . " AND auth_element = 'user' AND status <> 9",
            'token families' => "UPDATE " . MAIN_DB_PREFIX . "smartauth_token_family SET revoked = 1"
                . " WHERE fk_user = " . ((int) $fkUser),
            'devices' => "UPDATE " . MAIN_DB_PREFIX . "smartauth_devices SET status = 9"
                . " WHERE fk_user_creat = " . ((int) $fkUser),
            'logical devices' => "UPDATE " . MAIN_DB_PREFIX . "smartauth_user_devices SET status = 9"
                . " WHERE fk_user = " . ((int) $fkUser),
        );
        foreach ($revocations as $what => $sql) {
            if (!$this->db->query($sql)) {
                dol_syslog('[SmartAuth] RegistrationService: failed to revoke ' . $what . ' for user ' . $fkUser . ': ' . $this->db->lasterror(), LOG_ERR);
                $this->db->rollback();
                return self::ERR_INTERNAL;
            }
        }

        // Delete pending email validation rows for this user
        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "smartauth_email_validation";
        $sql .= " WHERE fk_user = " . ((int) $fkUser);
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] RegistrationService: failed to delete email_validation for user ' . $fkUser, LOG_ERR);
            $this->db->rollback();
            return self::ERR_INTERNAL;
        }

        // Anonymise + disable the user. Dolibarr User::update() does not
        // persist statut, so write the columns directly.
        $anonLogin = 'deleted-' . $fkUser . '-' . bin2hex(random_bytes(4));
        $anonEmail = $anonLogin . '@deleted.invalid';

        $sql = "UPDATE " . MAIN_DB_PREFIX . "user SET";
        $sql .= " statut = 0,";
        $sql .= " login = '" . $this->db->escape($anonLogin) . "',";
        $sql .= " email = '" . $this->db->escape($anonEmail) . "',";
        $sql .= " firstname = '',";
        $sql .= " lastname = 'Deleted'";
        $sql .= " WHERE rowid = " . ((int) $fkUser);
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] RegistrationService: failed to anonymise user ' . $fkUser, LOG_ERR);
            $this->db->rollback();
            return self::ERR_INTERNAL;
        }
        // The contact and the prospect created with the account carry the
        // same e-mail and name: anonymise them too, or the person stays known
        // (emailAlreadyKnown() refuses any new registration).
        $contactId = (int) ($user->contact_id ?? $user->fk_socpeople ?? 0);
        if ($contactId > 0) {
            $sql = "UPDATE " . MAIN_DB_PREFIX . "socpeople SET";
            $sql .= " email = '" . $this->db->escape($anonEmail) . "',";
            $sql .= " firstname = '', lastname = 'Deleted',";
            $sql .= " phone = NULL, phone_perso = NULL, phone_mobile = NULL, address = NULL";
            $sql .= " WHERE rowid = " . $contactId . " AND fk_soc = " . $thirdpartyId;
            if (!$this->db->query($sql)) {
                dol_syslog('[SmartAuth] RegistrationService: failed to anonymise contact ' . $contactId . ': ' . $this->db->lasterror(), LOG_ERR);
                $this->db->rollback();
                return self::ERR_INTERNAL;
            }
        }
        $sql = "UPDATE " . MAIN_DB_PREFIX . "societe SET";
        $sql .= " nom = '" . $this->db->escape($anonLogin) . "',";
        $sql .= " email = '" . $this->db->escape($anonEmail) . "',";
        $sql .= " phone = NULL, address = NULL";
        $sql .= " WHERE rowid = " . $thirdpartyId;
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] RegistrationService: failed to anonymise thirdparty ' . $thirdpartyId . ': ' . $this->db->lasterror(), LOG_ERR);
            $this->db->rollback();
            return self::ERR_INTERNAL;
        }

        // The portal accounts (llx_societe_account) of the same prospect carry
        // the e-mail as login: left as they were, they stayed usable and kept
        // the address known. Revoke their OAuth2 tokens (subject 'account',
        // fk_user = 0), then disable and anonymise them. Only the sites
        // SmartAuth signs in on: an account of another website (a payment
        // provider customer for instance) is not this identity.
        $sites = array();
        foreach (array_unique(array_merge(array('smartauth'), (new SubjectAuthenticator($this->db))->authSites())) as $site) {
            $sites[] = "'" . $this->db->escape($site) . "'";
        }
        $sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "societe_account";
        $sql .= " WHERE fk_soc = " . $thirdpartyId;
        $sql .= " AND site IN (" . implode(',', $sites) . ")";
        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] RegistrationService: failed to list portal accounts of thirdparty ' . $thirdpartyId . ': ' . $this->db->lasterror(), LOG_ERR);
            $this->db->rollback();
            return self::ERR_INTERNAL;
        }
        $accountIds = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $accountIds[] = (int) $obj->rowid;
        }
        foreach ($accountIds as $accountId) {
            if (\SmartAuthOAuthToken::revokeAllForSubject($this->db, 'account', $accountId, 'account_deleted') < 0) {
                dol_syslog('[SmartAuth] RegistrationService: failed to revoke tokens of portal account ' . $accountId, LOG_ERR);
                $this->db->rollback();
                return self::ERR_INTERNAL;
            }
            $sql = "UPDATE " . MAIN_DB_PREFIX . "societe_account SET";
            $sql .= " status = 0,";
            $sql .= " login = '" . $this->db->escape($anonLogin . '-' . $accountId) . "',";
            $sql .= " pass_crypted = NULL";
            $sql .= " WHERE rowid = " . $accountId;
            if (!$this->db->query($sql)) {
                dol_syslog('[SmartAuth] RegistrationService: failed to anonymise portal account ' . $accountId . ': ' . $this->db->lasterror(), LOG_ERR);
                $this->db->rollback();
                return self::ERR_INTERNAL;
            }
        }

        $user->statut = 0;
        $user->login = $anonLogin;
        $user->email = $anonEmail;
        $user->firstname = '';
        $user->lastname = 'Deleted';

        $this->db->commit();

        dol_syslog('[SmartAuth] RegistrationService: self-service deletion completed for user_id=' . $fkUser, LOG_INFO);
        return $fkUser;
    }

    /**
     * Returns true if the given thirdparty is in prospect mode AND has no
     * contract row (whatever the contract status). Used as the guard for
     * self-service account deletion.
     *
     * @param int $thirdpartyId
     * @return bool
     */
    public function isThirdpartyDeletableProspect(int $thirdpartyId): bool
    {
        if ($thirdpartyId <= 0) {
            return false;
        }

        $sql = "SELECT client FROM " . MAIN_DB_PREFIX . "societe WHERE rowid = " . ((int) $thirdpartyId);
        $resql = $this->db->query($sql);
        if (!$resql) {
            return false;
        }
        $obj = $this->db->fetch_object($resql);
        if (!$obj) {
            return false;
        }
        // Dolibarr client column: 0=neither, 1=customer, 2=prospect, 3=both.
        // Self-deletion is only allowed for "prospect only" (value 2) or
        // "neither" (value 0). Bit 1 means "is a customer" and is a hard stop.
        $clientFlag = (int) ($obj->client ?? 0);
        if (($clientFlag & 1) !== 0) {
            return false;
        }

        $sql = "SELECT COUNT(*) AS n FROM " . MAIN_DB_PREFIX . "contrat WHERE fk_soc = " . ((int) $thirdpartyId);
        $resql = $this->db->query($sql);
        if (!$resql) {
            return false;
        }
        $obj = $this->db->fetch_object($resql);
        if (!$obj) {
            return false;
        }
        return ((int) $obj->n) === 0;
    }

    /**
     * Password policy. Delegates to the shared PasswordPolicy, which honours
     * the rules configured in Dolibarr (Home > Setup > Security); when none is
     * configured it falls back to the historical baseline (at least 12 chars
     * mixing upper/lower/digit). Single source of truth shared with the reset
     * and change-password flows.
     *
     * @param string $password
     * @return bool
     */
    public static function isPasswordStrongEnough(string $password): bool
    {
        return \SmartAuth\Api\PasswordPolicy::validate($password)['valid'];
    }

    /**
     * Returns true if the given email already belongs to a Dolibarr user
     * (active or not) or to a contact.
     *
     * @param string $email
     * @return bool
     */
    public function emailAlreadyKnown(string $email): bool
    {
        $escaped = $this->db->escape(strtolower($email));

        // Restrict the lookup to entities the current registration context
        // can legitimately see. Without this filter, the registration flow
        // would leak user existence across tenants.
        $userEntity = getEntity('user');
        $contactEntity = getEntity('socpeople');

        $sql = "SELECT 1 FROM " . MAIN_DB_PREFIX . "user"
            . " WHERE LOWER(email) = '" . $escaped . "'"
            . " AND entity IN (" . $userEntity . ")"
            . " LIMIT 1";
        $resql = $this->db->query($sql);
        if ($resql && $this->db->fetch_object($resql)) {
            return true;
        }

        $sql = "SELECT 1 FROM " . MAIN_DB_PREFIX . "socpeople"
            . " WHERE LOWER(email) = '" . $escaped . "'"
            . " AND entity IN (" . $contactEntity . ")"
            . " LIMIT 1";
        $resql = $this->db->query($sql);
        if ($resql && $this->db->fetch_object($resql)) {
            return true;
        }

        // Portal accounts (llx_societe_account): the new self-service accounts
        // live here, with login = email (the table has no email column).
        // Only the sites SmartAuth authenticates on (and its own): an account
        // of another website is another identity, it cannot sign in here.
        $accountEntity = getEntity('societe_account');
        $sites = array();
        foreach (array_unique(array_merge(array('smartauth'), (new SubjectAuthenticator($this->db))->authSites())) as $site) {
            $sites[] = "'" . $this->db->escape($site) . "'";
        }
        $sql = "SELECT 1 FROM " . MAIN_DB_PREFIX . "societe_account"
            . " WHERE LOWER(login) = '" . $escaped . "'"
            . " AND site IN (" . implode(',', $sites) . ")"
            . " AND entity IN (" . $accountEntity . ")"
            . " LIMIT 1";
        $resql = $this->db->query($sql);
        if ($resql && $this->db->fetch_object($resql)) {
            return true;
        }

        return false;
    }

    /**
     * Create a Dolibarr thirdparty in prospect mode (client=0, prospect=1).
     *
     * @param string      $email
     * @param string|null $firstname
     * @param string|null $lastname
     * @return int Thirdparty rowid, or <= 0 on failure
     */
    private function createProspect(string $email, ?string $firstname, ?string $lastname): int
    {
        if (!class_exists('Societe')) {
            require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
        }
        if (!class_exists('User')) {
            require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
        }

        $admin = $this->getSystemUser();
        if ($admin === null) {
            dol_syslog('[SmartAuth] RegistrationService: no system user available for prospect creation', LOG_ERR);
            return -1;
        }

        $societe = new \Societe($this->db);
        $societe->name = trim(($firstname ?? '') . ' ' . ($lastname ?? ''));
        if ($societe->name === '') {
            $societe->name = $email;
        }
        $societe->email = $email;
        // Dolibarr encodes client/prospect in a single column:
        //   0=neither, 1=customer, 2=prospect, 3=customer+prospect
        $societe->client = 2;
        $societe->prospect = 1;
        $societe->status = 1;
        // Dolibarr reads this loosely ($code_client == -1), the string keeps
        // the same meaning while matching the declared type of the property.
        $societe->code_client = '-1';

        $result = $societe->create($admin);
        if ($result <= 0) {
            dol_syslog('[SmartAuth] RegistrationService: thirdparty create failed: ' . implode(',', (array) ($societe->errors ?? [])) . ' / ' . ($societe->error ?? ''), LOG_ERR);
            return -1;
        }
        return (int) $societe->id;
    }

    /**
     * Create a contact attached to the thirdparty.
     *
     * @param int         $thirdpartyId
     * @param string      $email
     * @param string|null $firstname
     * @param string|null $lastname
     * @return int Contact rowid, or <= 0 on failure
     */
    private function createContact(int $thirdpartyId, string $email, ?string $firstname, ?string $lastname): int
    {
        if (!class_exists('Contact')) {
            require_once DOL_DOCUMENT_ROOT . '/contact/class/contact.class.php';
        }

        $admin = $this->getSystemUser();
        if ($admin === null) {
            return -1;
        }

        $contact = new \Contact($this->db);
        $contact->socid = $thirdpartyId;
        $contact->firstname = $firstname ?? '';
        $contact->lastname = $lastname ?? '';
        $contact->email = $email;
        $contact->statut = 1;

        $result = $contact->create($admin);
        if ($result <= 0) {
            dol_syslog('[SmartAuth] RegistrationService: contact create failed: ' . ($contact->error ?? ''), LOG_ERR);
            return -1;
        }
        return (int) $contact->id;
    }

    /**
     * Create an inactive portal account (llx_societe_account) attached to the
     * thirdparty/contact. This is the self-service subject base: login = email,
     * site = 'smartauth', status = 0 and no password until the email is
     * confirmed (confirmRegistration() stores the dol_hash of the password
     * chosen there, read back by dol_verifyHash at login).
     *
     * @param int    $thirdpartyId
     * @param int    $contactId
     * @param string $email
     * @return int societe_account rowid, or <= 0 on failure
     */
    private function createInactivePortalAccount(
        int $thirdpartyId,
        int $contactId,
        string $email
    ): int {
        global $conf;

        $admin = $this->getSystemUser();
        if ($admin === null) {
            return -1;
        }

        // The login is the address: a taken one is refused, never suffixed
        // ("address+1" could not be found back from the address, by the
        // password reset for one).
        $login = strtolower(trim($email));
        if ($login === '' || $this->accountLoginExists($login)) {
            dol_syslog('[SmartAuth] RegistrationService: portal login already taken: ' . $login, LOG_WARNING);
            return -1;
        }
        $now = $this->db->idate(dol_now());

        // Note: llx_societe_account has no fk_socpeople column; the contact link
        // lives on the thirdparty side. The account carries fk_soc only.
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "societe_account";
        // No password until the holder of the address chooses one on the
        // confirmation page: the account cannot sign in before.
        $sql .= " (entity, login, pass_encoding, pass_crypted, fk_soc, site, status, fk_user_creat, date_creation)";
        $sql .= " VALUES (" . (int) $conf->entity . ",";
        $sql .= " '" . $this->db->escape($login) . "',";
        $sql .= " NULL,";
        $sql .= " NULL,";
        $sql .= " " . ((int) $thirdpartyId) . ",";
        $sql .= " 'smartauth',";
        $sql .= " 0,";
        $sql .= " " . ((int) $admin->id) . ",";
        $sql .= " '" . $now . "')";

        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] RegistrationService: societe_account insert failed: ' . $this->db->lasterror(), LOG_ERR);
            return -1;
        }

        return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . "societe_account");
    }

    /**
     * Claim an address for the registration in progress (see
     * llx_smartauth_registration_claim). False when another registration
     * holds it. On an install whose table is not created yet (module not
     * re-enabled since the upgrade), the claim is skipped with a warning.
     *
     * @param string $email
     * @return bool
     */
    private function claimAddress(string $email): bool
    {
        global $conf;

        $key = $this->db->escape(strtolower(trim($email)));
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_registration_claim (entity, email_key, datec)";
        $sql .= " VALUES (" . ((int) $conf->entity) . ", '" . $key . "', '" . $this->db->idate(dol_now()) . "')";
        if ($this->db->query($sql)) {
            return true;
        }
        $error = $this->db->lasterror();

        $sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "smartauth_registration_claim";
        $sql .= " WHERE entity = " . ((int) $conf->entity) . " AND email_key = '" . $key . "'";
        $resql = $this->db->query($sql);
        if ($resql && $this->db->fetch_object($resql)) {
            dol_syslog('[SmartAuth] RegistrationService: a registration of ' . $email . ' is already in progress', LOG_WARNING);
            return false;
        }
        dol_syslog('[SmartAuth] RegistrationService: address claim unavailable (' . $error . '), registration goes on unserialised', LOG_WARNING);
        return true;
    }

    /**
     * Release the claim taken by claimAddress().
     *
     * @param string $email
     * @return void
     */
    private function releaseAddress(string $email): void
    {
        global $conf;

        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "smartauth_registration_claim";
        $sql .= " WHERE entity = " . ((int) $conf->entity) . " AND email_key = '" . $this->db->escape(strtolower(trim($email))) . "'";
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] RegistrationService: cannot release the claim on ' . $email . ': ' . $this->db->lasterror(), LOG_WARNING);
        }
    }

    /**
     * Check if a portal-account login is already used (site smartauth, current
     * entity).
     *
     * @param string $login
     * @return bool
     */
    private function accountLoginExists(string $login): bool
    {
        global $conf;

        $sql = "SELECT 1 FROM " . MAIN_DB_PREFIX . "societe_account";
        $sql .= " WHERE login = '" . $this->db->escape($login) . "'";
        $sql .= " AND site = 'smartauth'";
        $sql .= " AND entity = " . (int) $conf->entity;
        $sql .= " LIMIT 1";
        $resql = $this->db->query($sql);
        if ($resql && $this->db->fetch_object($resql)) {
            return true;
        }
        return false;
    }

    /**
     * Resolve a Dolibarr user object usable as the "author" for create() calls.
     * Falls back to user id 1 (admin) when SMARTAUTH_DEFAULT_USER is not set.
     *
     * @return \User|null
     */
    private function getSystemUser(): ?\User
    {
        if (!class_exists('User')) {
            require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';
        }

        $userId = getDolGlobalInt('SMARTAUTH_DEFAULT_USER', 1);
        $user = new \User($this->db);
        $result = $user->fetch($userId);
        if ($result <= 0) {
            dol_syslog('[SmartAuth] RegistrationService: system user (id=' . $userId . ') not found', LOG_ERR);
            return null;
        }
        return $user;
    }

    /**
     * Send the validation email. Branding (issuer, client name) is added in
     * the body. Returns false on send failure so the caller can rollback.
     *
     * @param string      $to
     * @param string      $plainToken
     * @param int|null    $clientPk
     * @param string|null $continueUrl
     * @param string      $trackid     Dolibarr object prefix + id of the registered subject
     * @return bool
     */
    private function sendValidationEmail(string $to, string $plainToken, ?int $clientPk, ?string $continueUrl, string $trackid): bool
    {
        $issuer = OAuthConfig::getIssuer();
        $confirmUrl = $issuer . '/register/confirm?token=' . urlencode($plainToken);

        $clientName = '';
        $clientLogoUrl = '';
        if ($clientPk !== null && $clientPk > 0) {
            $branding = $this->fetchClientBranding($clientPk);
            if ($branding !== null) {
                $clientName = (string) $branding['name'];
                $clientLogoUrl = (string) $branding['logo_url'];
            }
        }

        [$subject, $textBody, $htmlBody] = $this->renderValidationEmail($confirmUrl, $clientName, $clientLogoUrl);

        if ($this->emailSender !== null) {
            return (bool) call_user_func($this->emailSender, $to, $subject, $textBody, $htmlBody);
        }

        return $this->dispatchEmailViaDolibarr($to, $subject, $htmlBody, $trackid, 'SmartAuthRegistration');
    }

    /**
     * Dispatch an email through Dolibarr's CMailFile.
     *
     * The plain-text alternative body is auto-generated by CMailFile from the
     * HTML when msgishtml=1, so no custom text body is passed.
     *
     * @param string $to
     * @param string $subject
     * @param string $htmlBody
     * @param string $trackid  Dolibarr object prefix + id (use12, thi34)
     * @param string $origin   X-Dolibarr-Info value naming the sending flow
     * @return bool
     */
    private function dispatchEmailViaDolibarr(string $to, string $subject, string $htmlBody, string $trackid, string $origin): bool
    {
        if (!class_exists('CMailFile')) {
            require_once DOL_DOCUMENT_ROOT . '/core/class/CMailFile.class.php';
        }

        $from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', '');
        if ($from === '') {
            $from = 'no-reply@' . (parse_url(OAuthConfig::getIssuer(), PHP_URL_HOST) ?: 'localhost');
        }

        $mail = new \CMailFile(
            $subject,
            $to,
            $from,
            $htmlBody,
            [],
            [],
            [],
            '',
            '',
            0,
            1,
            '',
            '',
            $trackid,
            'X-Dolibarr-Info: ' . $origin . "\r\n",
            'mail'
        );

        if (!empty($mail->error)) {
            dol_syslog('[SmartAuth] RegistrationService: CMailFile init failed: ' . $mail->error, LOG_ERR);
            return false;
        }

        $sent = $mail->sendfile();
        if (!$sent) {
            dol_syslog('[SmartAuth] RegistrationService: email sendfile failed: ' . ($mail->error ?? 'unknown error'), LOG_ERR);
            return false;
        }
        return true;
    }

    /**
     * Render the registration validation email (subject + text body + html body).
     *
     * @param string $confirmUrl
     * @param string $clientName
     * @param string $clientLogoUrl
     * @return array{0:string,1:string,2:string}
     */
    private function renderValidationEmail(string $confirmUrl, string $clientName, string $clientLogoUrl): array
    {
        $textTpl = __DIR__ . '/../../tpl/email/register_confirmation.txt.php';
        $htmlTpl = __DIR__ . '/../../tpl/email/register_confirmation.html.php';

        $vars = [
            'confirmUrl' => $confirmUrl,
            'clientName' => $clientName,
            'clientLogoUrl' => $clientLogoUrl,
            'issuer' => OAuthConfig::getIssuer(),
        ];

        $textBody = $this->renderTemplate($textTpl, $vars);
        $htmlBody = $this->renderTemplate($htmlTpl, $vars);

        $subject = $clientName !== ''
            ? 'Confirmez votre adresse e-mail pour ' . $clientName
            : 'Confirmez votre adresse e-mail';

        return [$subject, $textBody, $htmlBody];
    }

    /**
     * Render a simple PHP template into a string.
     *
     * @param string $path
     * @param array  $vars
     * @return string
     */
    private function renderTemplate(string $path, array $vars): string
    {
        if (!file_exists($path)) {
            dol_syslog('[SmartAuth] RegistrationService: missing email template: ' . $path, LOG_ERR);
            return '';
        }
        if (substr($path, -8) === '.txt.php') {
            $vars = PlainTextMail::cleanVars($vars);
        }
        ob_start();
        extract($vars, EXTR_SKIP);
        include $path;
        return (string) ob_get_clean();
    }

    /**
     * Fetch (name, logo_url) for the given client row id.
     *
     * @param int $clientPk
     * @return array{name:string,logo_url:string}|null
     */
    private function fetchClientBranding(int $clientPk): ?array
    {
        $sql = "SELECT name, logo_url FROM " . MAIN_DB_PREFIX . "smartauth_oauth_clients WHERE rowid = " . ((int) $clientPk);
        $resql = $this->db->query($sql);
        if (!$resql) {
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        if (!$obj) {
            return null;
        }
        return [
            'name' => (string) ($obj->name ?? ''),
            'logo_url' => (string) ($obj->logo_url ?? ''),
        ];
    }
}
