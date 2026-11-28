<?php

/**
 * smartauthqrpairing.class.php
 *
 * Tiny data-access helper for the llx_smartauth_qr_pairings table.
 *
 * Lifecycle (see sql/llx_smartauth_qr_pairings.sql):
 *   pending -> claimed -> confirmed -> consumed
 *           \-> cancelled
 *           \-> expired
 *
 * The PC side (Dolibarr session) creates pending rows and confirms them.
 * The mobile side (public HTTP) claims and polls a pairing_id, and finally
 * exchanges it for an access+refresh JWT pair when status reaches consumed.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

class SmartAuthQrPairing
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_CLAIMED   = 'claimed';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_CONSUMED  = 'consumed';
    public const STATUS_EXPIRED   = 'expired';
    public const STATUS_CANCELLED = 'cancelled';

    public const PENDING_TTL_SECONDS = 60;   // before a mobile claim
    public const CLAIMED_TTL_SECONDS = 300;  // after claim, until consumed

    /**
     * A pairing made for a user by someone else is kept this long: the trace
     * of who added which device to whose account, and the notice of the
     * devices of the user that have not acknowledged it yet.
     */
    public const PAIRED_BY_SOMEONE_ELSE_RETENTION_SECONDS = 31536000; // a year

    private const TABLE = 'smartauth_qr_pairings';

    private const ACK_TABLE = 'smartauth_qr_pairing_acks';

    /**
     * @var \DoliDB
     */
    private $db;

    /**
     * @param \DoliDB $db Database handle
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Generate a fresh pairing_id (32 hex chars, 128 bits of entropy).
     */
    public static function generatePairingId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Generate a fresh plain claim_token (43 chars base64url, 256 bits entropy).
     */
    public static function generateClaimToken(): string
    {
        $raw = random_bytes(32);
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function hashClaimToken(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * Base address of the PWA a pairing QR code opens, without trailing slash.
     *
     * $app names the module whose application the user wants to connect
     * (?app=captodo on the QR card): its administrator stores the address in
     * the <MODULE>_PWA_URL constant. Then SMARTAUTH_PWA_URL, the address of
     * the default application of the instance. Only an address an
     * administrator stored in a constant is ever used, never one read from
     * the request: a QR code pointing to another site would hand that site
     * the session the user confirms.
     *
     * @param string $app Module name (lowercase), '' for the default application
     * @return string '' when no valid address is set
     */
    public static function pwaBaseUrl(string $app = ''): string
    {
        $constants = array();
        if ($app !== '') {
            if (preg_match('/^[a-z][a-z0-9]{1,31}$/', $app) && isModEnabled($app)) {
                $constants[] = strtoupper($app) . '_PWA_URL';
            } else {
                dol_syslog('[SmartAuth] SmartAuthQrPairing::pwaBaseUrl: app "' . substr($app, 0, 40) . '" is not an enabled module, using the default application', LOG_WARNING);
            }
        }
        $constants[] = 'SMARTAUTH_PWA_URL';

        foreach ($constants as $constant) {
            $url = trim(getDolGlobalString($constant));
            if ($url === '') {
                continue;
            }
            if (!preg_match('~^https?://[^/\s?#]+~i', $url) || preg_match('/\s/', $url)) {
                dol_syslog('[SmartAuth] SmartAuthQrPairing::pwaBaseUrl: ' . $constant . ' is not an http(s) address, ignored', LOG_WARNING);
                continue;
            }
            return rtrim($url, '/');
        }
        return '';
    }

    /**
     * Insert a new pending pairing for a logged-in Dolibarr user.
     *
     * $fkUserInitiator is the Dolibarr user generating the QR when it is not
     * $fkUser himself (an admin with the "pairforothers" permission pairing a
     * device for a user), $initiatorLabel his name and login as shown in the
     * notice: taken now, he cannot change them afterwards. Null, or equal to
     * $fkUser, for a user pairing his own device.
     *
     * @return int rowid, or -1 on database failure
     */
    public function createPending(
        string $pairingId,
        int $fkUser,
        ?string $initiatorIp = null,
        int $entity = 1,
        ?int $fkUserInitiator = null,
        ?string $initiatorLabel = null
    ): int {
        $now = dol_now();
        $expiresAt = $now + self::PENDING_TTL_SECONDS;
        $initiator = ($fkUserInitiator !== null && $fkUserInitiator > 0 && $fkUserInitiator !== $fkUser) ? $fkUserInitiator : null;
        $label = ($initiator !== null && $initiatorLabel !== null && $initiatorLabel !== '') ? dol_trunc($initiatorLabel, 255, 'right', 'UTF-8', 1) : null;

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " (pairing_id, fk_user, status, initiator_ip, expires_at, datec, entity, fk_user_initiator, initiator_label)";
        $sql .= " VALUES ('" . $this->db->escape($pairingId) . "',";
        $sql .= " " . ((int) $fkUser) . ",";
        $sql .= " '" . $this->db->escape(self::STATUS_PENDING) . "',";
        $sql .= " " . ($initiatorIp !== null ? "'" . $this->db->escape($initiatorIp) . "'" : "NULL") . ",";
        $sql .= " '" . $this->db->idate($expiresAt) . "',";
        $sql .= " '" . $this->db->idate($now) . "',";
        $sql .= " " . ((int) $entity) . ",";
        $sql .= " " . ($initiator !== null ? (string) $initiator : "NULL") . ",";
        $sql .= " " . ($label !== null ? "'" . $this->db->escape($label) . "'" : "NULL") . ")";

        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: createPending failed: ' . (method_exists($this->db, 'lasterror') ? $this->db->lasterror() : ''), LOG_ERR);
            return -1;
        }
        return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . self::TABLE);
    }

    /**
     * Whether $initiator may pair a device for $target from the QR code of
     * the target's user card. The device is then logged in as the target
     * without his password, and more quietly than a password change (the old
     * password keeps working): refused unless every condition holds.
     *  - The feature is enabled (SMARTAUTH_QRPAIR_FOR_OTHERS, off by default).
     *    Activating the module gives every admin all its permissions.
     *  - $initiator is an internal user with the "pairforothers" permission
     *    and the one to change the password of other users
     *    (user->user->password, which Dolibarr always gives an admin).
     *  - $target is an active user.
     *  - An admin pairs any user, but a superadmin (entity 0, seen from every
     *    entity) only if he is one himself. A user who is not an admin pairs
     *    only the users he is the superior of in the Dolibarr hierarchy,
     *    directly or not, and never an admin.
     *
     * @param \User $initiator User generating the QR code
     * @param \User $target    User the device would be logged in as
     * @return bool
     */
    public static function canPairForOtherUser($initiator, $target): bool
    {
        if (!getDolGlobalInt('SMARTAUTH_QRPAIR_FOR_OTHERS')) {
            return false;
        }
        if (empty($target->id) || (int) $initiator->id === (int) $target->id) {
            return false;
        }
        if (!empty($initiator->socid) || (int) ($target->statut ?? 0) !== 1) {
            return false;
        }
        if (!$initiator->hasRight('smartauth', 'pairforothers') || !$initiator->hasRight('user', 'user', 'password')) {
            return false;
        }
        $targetIsSuperadmin = !empty($target->admin) && (int) $target->entity === 0;
        if (!empty($initiator->admin)) {
            return !$targetIsSuperadmin || (int) $initiator->entity === 0;
        }
        if (!empty($target->admin)) {
            return false;
        }
        $subordinateIds = array_map('intval', $initiator->getAllChildIds());
        return in_array((int) $target->id, $subordinateIds, true);
    }

    /**
     * Short description of a device from its User-Agent, e.g. "Chrome
     * (Android)": how the notice of a device paired for someone else names it.
     * Only words of the lists below come out, never text from the client.
     * Empty when not recognised.
     *
     * @param string $userAgent User-Agent of the device
     * @return string
     */
    public static function deviceLabelFromUserAgent(string $userAgent): string
    {
        $browsers = array(
            'Edg/' => 'Edge',
            'OPR/' => 'Opera',
            'SamsungBrowser/' => 'Samsung Internet',
            'Firefox/' => 'Firefox',
            'FxiOS/' => 'Firefox',
            'CriOS/' => 'Chrome',
            'Chrome/' => 'Chrome',
            'Safari/' => 'Safari',
        );
        $systems = array(
            'Android' => 'Android',
            'iPhone' => 'iPhone',
            'iPad' => 'iPad',
            'Windows' => 'Windows',
            'Mac OS X' => 'macOS',
            'CrOS' => 'ChromeOS',
            'Linux' => 'Linux',
        );
        $browser = '';
        foreach ($browsers as $needle => $name) {
            if (strpos($userAgent, $needle) !== false) {
                $browser = $name;
                break;
            }
        }
        $system = '';
        foreach ($systems as $needle => $name) {
            if (strpos($userAgent, $needle) !== false) {
                $system = $name;
                break;
            }
        }
        if ($browser !== '' && $system !== '') {
            return $browser . ' (' . $system . ')';
        }
        return $browser . $system;
    }

    /**
     * Returns the most recent pending/claimed pairing for the given user
     * that has not yet expired. Used by user_tab.php to re-display the
     * existing QR after a page refresh instead of generating a fresh one
     * (which would invalidate any in-flight scan).
     *
     * @param int $fkUser          User the device is paired for
     * @param int $entity          Entity
     * @param int $fkUserInitiator The user who generated it for $fkUser (on
     *                             someone else's card); 0 for the pairings
     *                             $fkUser generated himself (his own card)
     * @return array<string,mixed>|null
     */
    public function findActiveForUser(int $fkUser, int $entity = 1, int $fkUserInitiator = 0): ?array
    {
        $sql = "SELECT rowid, pairing_id, claim_token_hash, fk_user, status,";
        $sql .= " device_label, device_uuid_hash, initiator_ip, claim_ip,";
        $sql .= " claim_user_agent, expires_at, datec, confirmed_at, consumed_at, fk_user_initiator, entity";
        $sql .= " FROM " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " WHERE fk_user = " . ((int) $fkUser);
        $sql .= " AND entity = " . ((int) $entity);
        $sql .= " AND " . ($fkUserInitiator > 0 ? "fk_user_initiator = " . ((int) $fkUserInitiator) : "fk_user_initiator IS NULL");
        $sql .= " AND status IN ('" . self::STATUS_PENDING . "','" . self::STATUS_CLAIMED . "')";
        $sql .= " AND expires_at >= '" . $this->db->idate(dol_now()) . "'";
        $sql .= " ORDER BY datec DESC";
        $sql .= " LIMIT 1";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: findActiveForUser failed', LOG_ERR);
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        if (!$obj) {
            return null;
        }
        return [
            'rowid' => (int) $obj->rowid,
            'pairing_id' => (string) $obj->pairing_id,
            'claim_token_hash' => $obj->claim_token_hash !== null ? (string) $obj->claim_token_hash : null,
            'fk_user' => (int) $obj->fk_user,
            'status' => (string) $obj->status,
            'device_label' => $obj->device_label !== null ? (string) $obj->device_label : null,
            'device_uuid_hash' => $obj->device_uuid_hash !== null ? (string) $obj->device_uuid_hash : null,
            'initiator_ip' => $obj->initiator_ip !== null ? (string) $obj->initiator_ip : null,
            'claim_ip' => $obj->claim_ip !== null ? (string) $obj->claim_ip : null,
            'claim_user_agent' => $obj->claim_user_agent !== null ? (string) $obj->claim_user_agent : null,
            'expires_at' => $obj->expires_at,
            'datec' => $obj->datec,
            'confirmed_at' => $obj->confirmed_at,
            'consumed_at' => $obj->consumed_at,
            'fk_user_initiator' => $obj->fk_user_initiator !== null ? (int) $obj->fk_user_initiator : null,
            'entity' => (int) $obj->entity,
        ];
    }

    /**
     * Find a row by pairing_id. Returns null if absent.
     *
     * @return array<string,mixed>|null
     */
    public function findByPairingId(string $pairingId, ?int $entity = null): ?array
    {
        $sql = "SELECT rowid, pairing_id, claim_token_hash, fk_user, status,";
        $sql .= " device_label, device_uuid_hash, initiator_ip, claim_ip,";
        $sql .= " claim_user_agent, expires_at, datec, confirmed_at, consumed_at, fk_user_initiator, entity";
        $sql .= " FROM " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " WHERE pairing_id = '" . $this->db->escape($pairingId) . "'";
        // $entity = null: look the row up ACROSS entities, on the pairing id
        // alone. The mobile side of the QR flow is unauthenticated, so its
        // $conf->entity is always 1 -- scoping the lookup on it made every
        // pairing created from an entity other than 1 impossible to claim, i.e.
        // the whole feature was mono-entity by accident. The pairing id is 32
        // random hex characters minted by an authenticated desk, it carries its
        // own entity, and the caller adopts it (see QrPairController).
        if ($entity !== null) {
            $sql .= " AND entity = " . ((int) $entity);
        }

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: findByPairingId failed', LOG_ERR);
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        if (!$obj) {
            return null;
        }
        return [
            'rowid' => (int) $obj->rowid,
            'pairing_id' => (string) $obj->pairing_id,
            'claim_token_hash' => $obj->claim_token_hash !== null ? (string) $obj->claim_token_hash : null,
            'fk_user' => (int) $obj->fk_user,
            'status' => (string) $obj->status,
            'device_label' => $obj->device_label !== null ? (string) $obj->device_label : null,
            'device_uuid_hash' => $obj->device_uuid_hash !== null ? (string) $obj->device_uuid_hash : null,
            'initiator_ip' => $obj->initiator_ip !== null ? (string) $obj->initiator_ip : null,
            'claim_ip' => $obj->claim_ip !== null ? (string) $obj->claim_ip : null,
            'claim_user_agent' => $obj->claim_user_agent !== null ? (string) $obj->claim_user_agent : null,
            'expires_at' => $obj->expires_at,
            'datec' => $obj->datec,
            'confirmed_at' => $obj->confirmed_at,
            'consumed_at' => $obj->consumed_at,
            'fk_user_initiator' => $obj->fk_user_initiator !== null ? (int) $obj->fk_user_initiator : null,
            'entity' => (int) $obj->entity,
        ];
    }

    /**
     * Mark a pending row as claimed by the mobile that scanned the QR.
     * Atomic update: succeeds only if the row is still pending and not expired.
     *
     * @return bool
     */
    public function markClaimed(
        int $rowid,
        string $claimTokenHash,
        ?string $deviceLabel,
        ?string $deviceUuidHash,
        ?string $claimIp,
        ?string $claimUserAgent
    ): bool {
        $now = dol_now();
        $newExpiresAt = $now + self::CLAIMED_TTL_SECONDS;

        $sql = "UPDATE " . MAIN_DB_PREFIX . self::TABLE . " SET";
        $sql .= " status = '" . $this->db->escape(self::STATUS_CLAIMED) . "',";
        $sql .= " claim_token_hash = '" . $this->db->escape($claimTokenHash) . "',";
        $sql .= " device_label = " . ($deviceLabel !== null ? "'" . $this->db->escape(substr($deviceLabel, 0, 128)) . "'" : "NULL") . ",";
        $sql .= " device_uuid_hash = " . ($deviceUuidHash !== null ? "'" . $this->db->escape($deviceUuidHash) . "'" : "NULL") . ",";
        $sql .= " claim_ip = " . ($claimIp !== null ? "'" . $this->db->escape($claimIp) . "'" : "NULL") . ",";
        $sql .= " claim_user_agent = " . ($claimUserAgent !== null ? "'" . $this->db->escape(substr($claimUserAgent, 0, 255)) . "'" : "NULL") . ",";
        $sql .= " expires_at = '" . $this->db->idate($newExpiresAt) . "'";
        $sql .= " WHERE rowid = " . ((int) $rowid);
        $sql .= " AND status = '" . $this->db->escape(self::STATUS_PENDING) . "'";
        $sql .= " AND expires_at >= '" . $this->db->idate($now) . "'";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: markClaimed failed', LOG_ERR);
            return false;
        }
        return ((int) $this->db->affected_rows($resql)) === 1;
    }

    /**
     * Mark a claimed row as confirmed by the PC user. Atomic.
     *
     * @return bool
     */
    public function markConfirmed(int $rowid, int $expectedFkUser): bool
    {
        $now = dol_now();

        $sql = "UPDATE " . MAIN_DB_PREFIX . self::TABLE . " SET";
        $sql .= " status = '" . $this->db->escape(self::STATUS_CONFIRMED) . "',";
        $sql .= " confirmed_at = '" . $this->db->idate($now) . "'";
        $sql .= " WHERE rowid = " . ((int) $rowid);
        $sql .= " AND fk_user = " . ((int) $expectedFkUser);
        $sql .= " AND status = '" . $this->db->escape(self::STATUS_CLAIMED) . "'";
        $sql .= " AND expires_at >= '" . $this->db->idate($now) . "'";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: markConfirmed failed', LOG_ERR);
            return false;
        }
        return ((int) $this->db->affected_rows($resql)) === 1;
    }

    /**
     * Mark a confirmed row as consumed (single-use) once tokens are issued.
     * Atomic update: succeeds only if the row is still confirmed.
     *
     * @return bool
     */
    public function markConsumed(int $rowid, int $expectedFkUser): bool
    {
        $now = dol_now();

        $sql = "UPDATE " . MAIN_DB_PREFIX . self::TABLE . " SET";
        $sql .= " status = '" . $this->db->escape(self::STATUS_CONSUMED) . "',";
        $sql .= " consumed_at = '" . $this->db->idate($now) . "'";
        $sql .= " WHERE rowid = " . ((int) $rowid);
        $sql .= " AND fk_user = " . ((int) $expectedFkUser);
        $sql .= " AND status = '" . $this->db->escape(self::STATUS_CONFIRMED) . "'";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: markConsumed failed', LOG_ERR);
            return false;
        }
        return ((int) $this->db->affected_rows($resql)) === 1;
    }

    /**
     * Mark a row as cancelled (PC user clicked "refuser") regardless of status.
     *
     * @return bool
     */
    public function markCancelled(int $rowid, int $expectedFkUser): bool
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . self::TABLE . " SET";
        $sql .= " status = '" . $this->db->escape(self::STATUS_CANCELLED) . "'";
        $sql .= " WHERE rowid = " . ((int) $rowid);
        $sql .= " AND fk_user = " . ((int) $expectedFkUser);
        $sql .= " AND status IN ('" . $this->db->escape(self::STATUS_PENDING) . "','" . $this->db->escape(self::STATUS_CLAIMED) . "','" . $this->db->escape(self::STATUS_CONFIRMED) . "')";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: markCancelled failed', LOG_ERR);
            return false;
        }
        return ((int) $this->db->affected_rows($resql)) >= 1;
    }

    /**
     * Returns true when expires_at has passed (ascii datetime comparison
     * works reliably with idate ISO format).
     *
     * @param array<string,mixed> $row
     */
    public static function isExpired(array $row): bool
    {
        $expiresAt = $row['expires_at'] ?? null;
        if ($expiresAt === null || $expiresAt === '') {
            return true;
        }
        $ts = is_numeric($expiresAt) ? (int) $expiresAt : strtotime((string) $expiresAt);
        if ($ts === false) {
            return true;
        }
        return $ts < dol_now();
    }

    /**
     * Delete the pairings older than $maxAgeSeconds, whatever their status,
     * except those made for a user by someone else: they are kept a year
     * (PAIRED_BY_SOMEONE_ELSE_RETENTION_SECONDS), as the trace of who added
     * which device to whose account and the notice of the devices of the user
     * that have not acknowledged it, with their addresses and browser erased
     * past $maxAgeSeconds. One row per such device, so the table stays small.
     *
     * Default retention: 7 days (long enough to investigate any reported
     * pairing issue, short enough to keep the table small).
     *
     * @param int $maxAgeSeconds
     * @return int Number of rows deleted, or -1 on database failure
     */
    public function deleteOld(int $maxAgeSeconds = 604800): int
    {
        if ($maxAgeSeconds <= 0) {
            return 0;
        }
        $cutoff = dol_now() - $maxAgeSeconds;
        $traceCutoff = dol_now() - self::PAIRED_BY_SOMEONE_ELSE_RETENTION_SECONDS;

        $sql = "UPDATE " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " SET initiator_ip = NULL, claim_ip = NULL, claim_user_agent = NULL";
        $sql .= " WHERE datec < '" . $this->db->idate($cutoff) . "'";
        $sql .= " AND " . $this->sqlPairedBySomeoneElse();
        $sql .= " AND (initiator_ip IS NOT NULL OR claim_ip IS NOT NULL OR claim_user_agent IS NOT NULL)";
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: deleteOld could not erase the addresses: ' . (method_exists($this->db, 'lasterror') ? $this->db->lasterror() : ''), LOG_ERR);
        }

        $expired = "(datec < '" . $this->db->idate($cutoff) . "' AND NOT (" . $this->sqlPairedBySomeoneElse() . "))";
        $expired .= " OR (datec < '" . $this->db->idate($traceCutoff) . "' AND " . $this->sqlPairedBySomeoneElse() . ")";

        // The pairings and their acknowledgements go together: a notice must
        // not come back on the devices that acknowledged it.
        $this->db->begin();
        $sql = "DELETE FROM " . MAIN_DB_PREFIX . self::ACK_TABLE;
        $sql .= " WHERE fk_pairing IN (SELECT rowid FROM " . MAIN_DB_PREFIX . self::TABLE . " WHERE " . $expired . ")";
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: deleteOld could not delete the acknowledgements: ' . (method_exists($this->db, 'lasterror') ? $this->db->lasterror() : ''), LOG_ERR);
            $this->db->rollback();
            return -1;
        }

        $sql = "DELETE FROM " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " WHERE " . $expired;
        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: deleteOld failed: ' . (method_exists($this->db, 'lasterror') ? $this->db->lasterror() : ''), LOG_ERR);
            $this->db->rollback();
            return -1;
        }
        $deleted = (int) $this->db->affected_rows($resql);
        $this->db->commit();
        return $deleted;
    }

    /**
     * Remember which device a pairing made by someone else gave a session to:
     * the rowid of its llx_smartauth_devices row, the jwt_device_id of its
     * tokens, from the token issuance and not from a header of the client.
     * That device never sees the notice (see listPendingNotices()).
     * $deviceInfo describes it in the notice: from its browser at the scan,
     * never a name its holder chose.
     *
     * @param int    $rowid      Pairing row
     * @param int    $fkDevice   rowid of the device the tokens were issued for
     * @param string $deviceInfo Browser and system of the device, e.g. "Chrome (Android)"
     * @return bool
     */
    public function recordPairedDevice(int $rowid, int $fkDevice, string $deviceInfo = ''): bool
    {
        if ($fkDevice <= 0) {
            return false;
        }
        $sql = "UPDATE " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " SET fk_device = " . ((int) $fkDevice);
        $sql .= ", device_info = " . ($deviceInfo !== '' ? "'" . $this->db->escape(dol_trunc($deviceInfo, 128, 'right', 'UTF-8', 1)) . "'" : "NULL");
        $sql .= " WHERE rowid = " . ((int) $rowid);
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: recordPairedDevice failed: ' . (method_exists($this->db, 'lasterror') ? $this->db->lasterror() : ''), LOG_ERR);
            return false;
        }
        return true;
    }

    /**
     * Notices of the devices paired for $fkUser by someone else that the
     * asking device ($currentDeviceId) has not acknowledged yet. Each device
     * acknowledges for itself: whoever paired a device, and holds it, cannot
     * clear the notice from the user's other devices. The device paired never
     * sees its own notice. Whatever the entity of the session: the notice is
     * about the account.
     *
     * The device and who paired it are shown as recorded at the pairing
     * (device_info, initiator_label): nothing its holder can choose or change.
     *
     * @param int $fkUser          User the devices were paired for
     * @param int $currentDeviceId jwt_device_id of the asking device
     * @return list<array{id:int, device_label:string, paired_at:mixed, paired_by:string}>
     */
    public function listPendingNotices(int $fkUser, int $currentDeviceId): array
    {
        if ($currentDeviceId <= 0) {
            return [];
        }
        $sql = "SELECT p.rowid, p.device_info, p.initiator_label, p.consumed_at";
        $sql .= " FROM " . MAIN_DB_PREFIX . self::TABLE . " as p";
        $sql .= " WHERE p.fk_user = " . ((int) $fkUser);
        $sql .= " AND " . $this->sqlPairedBySomeoneElse('p.');
        $sql .= " AND (p.fk_device IS NULL OR p.fk_device <> " . ((int) $currentDeviceId) . ")";
        $sql .= " AND NOT EXISTS (SELECT a.rowid FROM " . MAIN_DB_PREFIX . self::ACK_TABLE . " as a";
        $sql .= " WHERE a.fk_pairing = p.rowid AND a.fk_device = " . ((int) $currentDeviceId) . ")";
        $sql .= " ORDER BY p.consumed_at DESC, p.rowid DESC";

        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: listPendingNotices failed: ' . (method_exists($this->db, 'lasterror') ? $this->db->lasterror() : ''), LOG_ERR);
            return [];
        }
        $notices = [];
        while ($obj = $this->db->fetch_object($resql)) {
            $notices[] = [
                'id' => (int) $obj->rowid,
                'device_label' => (string) ($obj->device_info ?? ''),
                'paired_at' => $obj->consumed_at,
                'paired_by' => (string) ($obj->initiator_label ?? ''),
            ];
        }
        return $notices;
    }

    /**
     * The device $currentDeviceId of $fkUser acknowledges a notice of a
     * device paired for him by someone else: the notice disappears from this
     * device only (see listPendingNotices()).
     *
     * @param int $rowid           Pairing row (notice id)
     * @param int $fkUser          User acknowledging: must be the one the device was paired for
     * @param int $currentDeviceId jwt_device_id of the acknowledging device
     * @return bool true when a notice pending on this device was acknowledged
     */
    public function acknowledgeNotice(int $rowid, int $fkUser, int $currentDeviceId): bool
    {
        $pendingIds = array_column($this->listPendingNotices($fkUser, $currentDeviceId), 'id');
        if (!in_array($rowid, $pendingIds, true)) {
            return false;
        }
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . self::ACK_TABLE . " (fk_pairing, fk_device, datec)";
        $sql .= " VALUES (" . ((int) $rowid) . ", " . ((int) $currentDeviceId) . ", '" . $this->db->idate(dol_now()) . "')";
        if (!$this->db->query($sql)) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: acknowledgeNotice failed: ' . (method_exists($this->db, 'lasterror') ? $this->db->lasterror() : ''), LOG_ERR);
            return false;
        }
        return true;
    }

    /**
     * Whether a pairing made by someone else gave $fkUser a session on this
     * device. Such a device keeps its own identity: it neither takes over nor
     * joins one of his existing devices (AuthController::device(),
     * UserDeviceController::link()). Other users of the same browser share
     * the device row and are not concerned.
     *
     * @param int $fkDevice rowid of the device (jwt_device_id)
     * @param int $fkUser   User of the session
     * @return bool
     */
    public function isDevicePairedBySomeoneElse(int $fkDevice, int $fkUser): bool
    {
        if ($fkDevice <= 0) {
            return false;
        }
        $sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . self::TABLE;
        $sql .= " WHERE fk_device = " . ((int) $fkDevice);
        $sql .= " AND fk_user = " . ((int) $fkUser);
        $sql .= " AND " . $this->sqlPairedBySomeoneElse();
        $resql = $this->db->query($sql . $this->db->plimit(1));
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthQrPairing: isDevicePairedBySomeoneElse failed: ' . (method_exists($this->db, 'lasterror') ? $this->db->lasterror() : ''), LOG_ERR);
            return false;
        }
        return (bool) $this->db->fetch_object($resql);
    }

    /**
     * SQL condition matching a consumed pairing generated by someone else
     * than the user the device was paired for (see createPending()): the
     * rows that carry a notice for the user's other devices.
     *
     * @param string $alias Table alias followed by its dot ("p."), "" for none
     * @return string
     */
    private function sqlPairedBySomeoneElse(string $alias = ''): string
    {
        $sql = $alias . "status = '" . $this->db->escape(self::STATUS_CONSUMED) . "'";
        $sql .= " AND " . $alias . "fk_user_initiator IS NOT NULL";
        $sql .= " AND " . $alias . "fk_user_initiator <> " . $alias . "fk_user";
        return $sql;
    }

}
