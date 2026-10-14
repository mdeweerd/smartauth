<?php
/* Copyright (C) 2024 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file        class/smartauthoauthtoken.class.php
 * \ingroup     smartauth
 * \brief       OAuth2 Token management class
 */

require_once DOL_DOCUMENT_ROOT . '/core/class/commonobject.class.php';
dol_include_once('/smartauth/class/smartauthobjecttraits.class.php');

/**
 * Class for OAuth2 Token management
 */
class SmartAuthOAuthToken extends CommonObject
{
    use SmartAuthFetchAllTrait;
    use SmartAuthScopesTrait;

    /**
     * @var string ID of module
     */
    public $module = 'smartauth';

    /**
     * @var string ID to identify managed object
     */
    public $element = 'smartauthoauthtoken';

    /**
     * @var string Name of table without prefix where object is stored
     */
    public $table_element = 'smartauth_oauth_tokens';

    /**
     * @var int Does this object support multicompany module?
     */
    public $ismultientitymanaged = 1;

    /**
     * @var int Does object support extrafields?
     */
    public $isextrafieldmanaged = 0;

    /**
     * @var string String with name of icon
     */
    public $picto = 'fa-key';

    /**
     * Token type constants
     */
    public const TOKEN_TYPE_ACCESS = 'access';
    public const TOKEN_TYPE_REFRESH = 'refresh';

    /** Max ids per IN (...) list in the revocation queries */
    private const SQL_IN_CHUNK = 500;

    /**
     *  Array with all fields and their property
     */
    public $fields = array(
        'rowid' => array('type' => 'integer', 'label' => 'TechnicalID', 'enabled' => 1, 'position' => 1, 'notnull' => 1, 'visible' => 0, 'noteditable' => 1, 'index' => 1, 'comment' => 'Id'),
        'token_hash' => array('type' => 'varchar(255)', 'label' => 'TokenHash', 'enabled' => 1, 'position' => 10, 'notnull' => 1, 'visible' => 0, 'noteditable' => 1, 'index' => 1, 'comment' => 'SHA256 hash of the token'),
        'token_type' => array('type' => 'varchar(20)', 'label' => 'TokenType', 'enabled' => 1, 'position' => 20, 'notnull' => 1, 'visible' => 1, 'index' => 1, 'comment' => 'access or refresh'),
        'fk_client' => array('type' => 'integer', 'label' => 'Client', 'enabled' => 1, 'position' => 30, 'notnull' => 1, 'visible' => 1, 'index' => 1, 'foreignkey' => 'smartauth_oauth_clients.rowid', 'comment' => 'OAuth client'),
        // Plain integer (not an object-link type): an account subject stores
        // the sentinel 0 here, and Dolibarr's createCommon must write 0 as-is
        // rather than nullifying an "empty" object FK (the column is NOT NULL).
        'fk_user' => array('type' => 'integer', 'label' => 'User', 'enabled' => 1, 'position' => 40, 'notnull' => 1, 'default' => 0, 'visible' => 1, 'index' => 1, 'comment' => 'Dolibarr user (0 when subject_type=account)'),
        'subject_type' => array('type' => 'varchar(16)', 'label' => 'SubjectType', 'enabled' => 1, 'position' => 41, 'notnull' => 1, 'visible' => 0, 'default' => 'user', 'comment' => 'Token subject kind: user or account'),
        'fk_societe_account' => array('type' => 'integer', 'label' => 'SocieteAccount', 'enabled' => 1, 'position' => 42, 'notnull' => 0, 'visible' => 0, 'index' => 1, 'comment' => 'Portal account rowid when subject_type=account'),
        'fk_adherent' => array('type' => 'integer', 'label' => 'Adherent', 'enabled' => 1, 'position' => 43, 'notnull' => 0, 'visible' => 0, 'index' => 1, 'comment' => 'Adherent rowid when subject_type=member'),
        'scopes' => array('type' => 'text', 'label' => 'Scopes', 'enabled' => 1, 'position' => 50, 'notnull' => 1, 'visible' => 0, 'comment' => 'JSON array of granted scopes'),
        'jti' => array('type' => 'varchar(64)', 'label' => 'JTI', 'enabled' => 1, 'position' => 60, 'notnull' => 0, 'visible' => 0, 'index' => 1, 'comment' => 'JWT ID for access tokens'),
        'expires_at' => array('type' => 'datetime', 'label' => 'ExpiresAt', 'enabled' => 1, 'position' => 70, 'notnull' => 1, 'visible' => 1, 'index' => 1, 'comment' => 'Expiration time'),
        'revoked_at' => array('type' => 'datetime', 'label' => 'RevokedAt', 'enabled' => 1, 'position' => 80, 'notnull' => 0, 'visible' => 1, 'comment' => 'Revocation time'),
        'fk_parent' => array('type' => 'integer', 'label' => 'Parent', 'enabled' => 1, 'position' => 90, 'notnull' => 0, 'visible' => 0, 'index' => 1, 'comment' => 'Parent token (refresh -> access)'),
        'ip_address' => array('type' => 'varchar(45)', 'label' => 'IPAddress', 'enabled' => 1, 'position' => 100, 'notnull' => 0, 'visible' => 0, 'comment' => 'IP address at creation'),
        'user_agent' => array('type' => 'varchar(512)', 'label' => 'UserAgent', 'enabled' => 1, 'position' => 110, 'notnull' => 0, 'visible' => 0, 'comment' => 'User-Agent at creation'),
        'datec' => array('type' => 'datetime', 'label' => 'DateCreation', 'enabled' => 1, 'position' => 120, 'notnull' => 1, 'visible' => 0, 'comment' => 'Creation date'),
        'entity' => array('type' => 'integer', 'label' => 'Entity', 'enabled' => 1, 'position' => 130, 'notnull' => 1, 'visible' => 0, 'default' => 1, 'index' => 1, 'comment' => 'Multi-company entity'),
    );

    /**
     * @var int Object ID
     */
    public $id;

    /**
     * @var string SHA256 hash of the token
     */
    public $token_hash;

    /**
     * @var string Token type (access or refresh)
     */
    public $token_type;

    /**
     * @var int OAuth client ID
     */
    public $fk_client;

    /**
     * @var int Dolibarr user ID (0 when subject_type=account)
     */
    public $fk_user;

    /**
     * @var string Token subject kind: 'user', 'account' or 'member'
     */
    public $subject_type = 'user';

    /**
     * @var int|null Portal account rowid (llx_societe_account) when subject_type=account
     */
    public $fk_societe_account = null;

    /**
     * @var int|null Adherent rowid (llx_adherent) when subject_type=member
     */
    public $fk_adherent = null;

    /**
     * @var string|array JSON string as stored, an array is accepted on input
     *                   and normalised by create()/update()
     */
    public $scopes;

    /**
     * @var string|null JWT ID
     */
    public $jti;

    /**
     * @var int|string Expiration time
     */
    public $expires_at;

    /**
     * @var int|string|null Revocation time
     */
    public $revoked_at;

    /**
     * @var int|null Parent token ID
     */
    public $fk_parent;

    /**
     * @var string|null IP address
     */
    public $ip_address;

    /**
     * @var string|null User-Agent
     */
    public $user_agent;

    /**
     * @var int|string Creation date
     */
    public $datec;

    /**
     * @var int Entity
     */
    public $entity;

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct(DoliDB $db)
    {
        global $conf;

        $this->db = $db;

        if (!isModEnabled('multicompany') && isset($this->fields['entity'])) {
            $this->fields['entity']['enabled'] = 0;
        }

        // Unset fields that are disabled
        foreach ($this->fields as $key => $val) {
            if (isset($val['enabled']) && empty($val['enabled'])) {
                unset($this->fields[$key]);
            }
        }
    }

    /**
     * Generate a new refresh token
     *
     * @return string Plain text token (format: smartauth_rt_XXXX)
     */
    public static function generateRefreshToken()
    {
        return 'smartauth_rt_' . bin2hex(random_bytes(32));
    }

    /**
     * Generate a unique JWT ID
     *
     * @return string JWT ID
     */
    public static function generateJti()
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Hash a token for storage
     *
     * @param string $token Plain text token
     * @return string SHA256 hash of the token
     */
    public static function hashToken($token)
    {
        return hash('sha256', $token);
    }

    /**
     * Create object into database
     *
     * @param User $user      User that creates
     * @param bool $notrigger false=launch triggers after, true=disable triggers
     * @return int            <0 if KO, Id of created object if OK
     */
    public function create(User $user, $notrigger = false)
    {
        global $conf;

        if (empty($this->datec)) {
            $this->datec = dol_now();
        }
        if (empty($this->entity)) {
            $this->entity = $conf->entity;
        }

        // Ensure scopes is JSON
        if (is_array($this->scopes)) {
            $this->scopes = json_encode($this->scopes);
        }

        // Capture IP and User-Agent if not set
        if (empty($this->ip_address) && !empty($_SERVER['REMOTE_ADDR'])) {
            $this->ip_address = $_SERVER['REMOTE_ADDR'];
        }
        if (empty($this->user_agent) && !empty($_SERVER['HTTP_USER_AGENT'])) {
            $this->user_agent = substr($_SERVER['HTTP_USER_AGENT'], 0, 512);
        }

        return $this->createCommon($user, (int) $notrigger);
    }

    /**
     * Load object in memory from the database by ID
     *
     * @param int    $id  Id object
     * @param string $ref Ref (not used)
     * @return int        <0 if KO, 0 if not found, >0 if OK
     */
    public function fetch($id, $ref = null)
    {
        return $this->fetchCommon($id, $ref);
    }

    /**
     * Load object by token hash
     *
     * @param string $tokenHash SHA256 hash of the token
     * @return int              <0 if KO, 0 if not found, >0 if OK
     */
    public function fetchByTokenHash($tokenHash)
    {
        $sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . $this->table_element;
        $sql .= " WHERE token_hash = '" . $this->db->escape($tokenHash) . "'";
        $sql .= " AND entity IN (" . getEntity($this->element) . ")";

        $resql = $this->db->query($sql);
        if ($resql) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            if ($obj) {
                return $this->fetch($obj->rowid);
            }
            return 0;
        }
        dol_syslog("[SmartAuth] SmartAuthOAuthToken::fetchByTokenHash - query failed: " . $this->db->lasterror(), LOG_ERR);
        return -1;
    }

    /**
     * Load object by plain text token
     *
     * @param string $token Plain text token
     * @return int          <0 if KO, 0 if not found, >0 if OK
     */
    public function fetchByToken($token)
    {
        return $this->fetchByTokenHash(self::hashToken($token));
    }

    /**
     * Load object by JTI
     *
     * @param string $jti JWT ID
     * @return int        <0 if KO, 0 if not found, >0 if OK
     */
    public function fetchByJti($jti)
    {
        $sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . $this->table_element;
        $sql .= " WHERE jti = '" . $this->db->escape($jti) . "'";
        $sql .= " AND entity IN (" . getEntity($this->element) . ")";

        $resql = $this->db->query($sql);
        if ($resql) {
            $obj = $this->db->fetch_object($resql);
            $this->db->free($resql);
            if ($obj) {
                return $this->fetch($obj->rowid);
            }
            return 0;
        }
        dol_syslog("[SmartAuth] SmartAuthOAuthToken::fetchByJti - query failed: " . $this->db->lasterror(), LOG_ERR);
        return -1;
    }

    /**
     * Update object into database
     *
     * @param User $user      User that modifies
     * @param bool $notrigger false=launch triggers after, true=disable triggers
     * @return int            <0 if KO, >0 if OK
     */
    public function update(User $user, $notrigger = false)
    {
        // Ensure scopes is JSON
        if (is_array($this->scopes)) {
            $this->scopes = json_encode($this->scopes);
        }

        return $this->updateCommon($user, (int) $notrigger);
    }

    /**
     * Delete object in database
     *
     * @param User $user      User that deletes
     * @param bool $notrigger false=launch triggers, true=disable triggers
     * @return int            <0 if KO, >0 if OK
     */
    public function delete(User $user, $notrigger = false)
    {
        return $this->deleteCommon($user, (int) $notrigger);
    }

    /**
     * Revoke this token. An access token is published on the revoked-jti list.
     *
     * @param string $reason Short label stored with the published jti
     * @return int <0 if KO, >0 if OK
     */
    public function revoke($reason = 'revoked')
    {
        if (self::revokeAndPublish($this->db, array((int) $this->id), $reason) < 0) {
            $this->error = $this->db->lasterror();
            dol_syslog("[SmartAuth] SmartAuthOAuthToken::revoke - revoking token " . ((int) $this->id) . " failed", LOG_ERR);
            return -1;
        }
        $this->revoked_at = dol_now();
        return 1;
    }

    /**
     * Revoke this token and all its children (cascade revocation)
     *
     * @param string $reason Short label stored with the published jti
     * @return int Number of revoked tokens or -1 if error
     */
    public function revokeWithChildren($reason = 'revoked')
    {
        $count = 0;

        // First revoke children
        $childCount = $this->revokeChildren($reason);
        if ($childCount < 0) {
            dol_syslog("[SmartAuth] SmartAuthOAuthToken::revokeWithChildren - revoking the child tokens of " . ((int) $this->id) . " failed", LOG_ERR);
            return -1;
        }
        $count += $childCount;

        // Then revoke self
        $result = $this->revoke($reason);
        if ($result > 0) {
            $count++;
        } else {
            dol_syslog("[SmartAuth] SmartAuthOAuthToken::revokeWithChildren - revoking token " . ((int) $this->id) . " failed", LOG_ERR);
            return -1;
        }

        return $count;
    }

    /**
     * Revoke every descendant of this token, at any depth.
     *
     * A rotation parents the new refresh token on the old one, so a family is
     * a chain R0 -> R1 -> R2 with one access token under each refresh token.
     * Stopping at the direct children would leave the live end of the chain
     * valid.
     *
     * @param string $reason Short label stored with the published jti
     * @return int Number of revoked tokens or -1 if error
     */
    public function revokeChildren($reason = 'revoked')
    {
        $ids = self::collectDescendantIds($this->db, array((int) $this->id));
        if ($ids === null) {
            $this->error = $this->db->lasterror();
            dol_syslog("[SmartAuth] SmartAuthOAuthToken::revokeChildren - descendant lookup failed for token " . ((int) $this->id), LOG_ERR);
            return -1;
        }

        $count = self::revokeAndPublish($this->db, $ids, $reason);
        if ($count < 0) {
            $this->error = $this->db->lasterror();
            dol_syslog("[SmartAuth] SmartAuthOAuthToken::revokeChildren - revoking the descendants of token " . ((int) $this->id) . " failed", LOG_ERR);
        }
        return $count;
    }

    /**
     * Collect the rowids of every descendant of the given tokens (fk_parent
     * chain, any depth), revoked or not: a revoked intermediate token can
     * still have live descendants.
     *
     * @param DoliDB    $db
     * @param int[]     $parentIds
     * @return int[]|null Descendant rowids, null on SQL error
     */
    private static function collectDescendantIds(DoliDB $db, array $parentIds)
    {
        $found = array();
        $frontier = array_values(array_filter(array_map('intval', $parentIds)));
        $seen = array_flip($frontier);

        while (!empty($frontier)) {
            $next = array();
            foreach (array_chunk($frontier, self::SQL_IN_CHUNK) as $chunk) {
                $sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "smartauth_oauth_tokens";
                $sql .= " WHERE fk_parent IN (" . implode(',', $chunk) . ")";
                $resql = $db->query($sql);
                if (!$resql) {
                    dol_syslog("[SmartAuth] SmartAuthOAuthToken::collectDescendantIds - query failed: " . $db->lasterror(), LOG_ERR);
                    return null;
                }
                while ($obj = $db->fetch_object($resql)) {
                    $id = (int) $obj->rowid;
                    if (!isset($seen[$id])) {
                        $seen[$id] = true;
                        $found[] = $id;
                        $next[] = $id;
                    }
                }
                $db->free($resql);
            }
            $frontier = $next;
        }

        return $found;
    }

    /**
     * Stamp revoked_at on the given token rows that are not revoked yet.
     *
     * @param DoliDB $db
     * @param int[]  $ids
     * @return int Number of revoked tokens or -1 if error
     */
    private static function revokeRowIds(DoliDB $db, array $ids)
    {
        $count = 0;
        $now = $db->idate(dol_now());
        foreach (array_chunk(array_map('intval', $ids), self::SQL_IN_CHUNK) as $chunk) {
            $sql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_oauth_tokens";
            $sql .= " SET revoked_at = '" . $now . "'";
            $sql .= " WHERE rowid IN (" . implode(',', $chunk) . ")";
            $sql .= " AND revoked_at IS NULL";
            $resql = $db->query($sql);
            if (!$resql) {
                dol_syslog("[SmartAuth] SmartAuthOAuthToken::revokeRowIds - query failed: " . $db->lasterror(), LOG_ERR);
                return -1;
            }
            $count += $db->affected_rows($resql);
        }
        return $count;
    }

    /**
     * Publish the jti of the given rows on the revoked-jti list, then revoke
     * them.
     *
     * Resource servers validate the JWT locally and only learn about a
     * revocation through GET /oauth/revoked-jti (PERFS.md §3.4): a revoked_at
     * without a published jti leaves the access token usable until its exp.
     * A publication failure does not stop the revocation itself (a token
     * revoked here still fails introspection and refresh), but it is logged
     * and reported as an error to the caller.
     *
     * @param DoliDB $db
     * @param int[]  $ids    Token rowids, frozen before the call so a token
     *                       issued meanwhile is neither revoked nor published
     * @param string $reason Short label stored with the published jti
     * @return int Number of revoked tokens or -1 if error
     */
    private static function revokeAndPublish(DoliDB $db, array $ids, $reason)
    {
        if (empty($ids)) {
            return 0;
        }

        $published = self::publishAccessJti($db, $ids, $reason);
        $count = self::revokeRowIds($db, $ids);
        if ($published < 0) {
            dol_syslog("[SmartAuth] SmartAuthOAuthToken::revokeAndPublish - tokens revoked but their jti not published (reason=" . $reason . ")", LOG_ERR);
            return -1;
        }
        return $count;
    }

    /**
     * Publish the jti of the access tokens among the given rows that are still
     * usable (not revoked, not expired). Refresh tokens are never published:
     * resource servers never see them.
     *
     * @param DoliDB $db
     * @param int[]  $ids
     * @param string $reason
     * @return int Number of newly published jti or -1 if error
     */
    private static function publishAccessJti(DoliDB $db, array $ids, $reason)
    {
        $published = 0;
        $now = $db->idate(dol_now());
        foreach (array_chunk(array_map('intval', $ids), self::SQL_IN_CHUNK) as $chunk) {
            $sql = "SELECT jti, expires_at FROM " . MAIN_DB_PREFIX . "smartauth_oauth_tokens";
            $sql .= " WHERE rowid IN (" . implode(',', $chunk) . ")";
            $sql .= " AND token_type = '" . self::TOKEN_TYPE_ACCESS . "'";
            $sql .= " AND revoked_at IS NULL";
            $sql .= " AND expires_at > '" . $now . "'";
            $sql .= " AND jti IS NOT NULL AND jti <> ''";
            $resql = $db->query($sql);
            if (!$resql) {
                dol_syslog("[SmartAuth] SmartAuthOAuthToken::publishAccessJti - query failed: " . $db->lasterror(), LOG_ERR);
                return -1;
            }
            $rows = array();
            while ($obj = $db->fetch_object($resql)) {
                $rows[] = $obj;
            }
            $db->free($resql);

            foreach ($rows as $obj) {
                $expiresAt = is_numeric($obj->expires_at) ? (int) $obj->expires_at : (int) $db->jdate($obj->expires_at);
                $res = self::addRevokedJti($db, (string) $obj->jti, $expiresAt, $reason);
                if ($res < 0) {
                    dol_syslog("[SmartAuth] SmartAuthOAuthToken::publishAccessJti - publishing jti " . $obj->jti . " failed", LOG_ERR);
                    return -1;
                }
                $published += $res;
            }
        }
        return $published;
    }

    /**
     * Add a jti to the published revocation list (llx_smartauth_revoked_jti).
     *
     * Idempotent: re-adding an already-known jti is a no-op. Resource servers
     * poll GET /oauth/revoked-jti and reject any access token whose jti is in
     * the list until its original exp.
     *
     * @param DoliDB $db
     * @param string $jti       JWT ID of the access token
     * @param int    $expiresAt Original exp claim (unix ts); the row is purged past it
     * @param string $reason    Short label kept for audit
     * @return int 1 if inserted, 0 if already listed, -1 on error
     */
    public static function addRevokedJti(DoliDB $db, $jti, $expiresAt, $reason)
    {
        global $conf;

        $jti = trim((string) $jti);
        if ($jti === '' || (int) $expiresAt <= 0) {
            dol_syslog('[SmartAuth] SmartAuthOAuthToken::addRevokedJti rejected empty jti or non-positive expiresAt', LOG_WARNING);
            return -1;
        }

        $sql = "SELECT jti FROM " . MAIN_DB_PREFIX . "smartauth_revoked_jti"
            . " WHERE jti = '" . $db->escape($jti) . "'"
            . " AND entity IN (" . getEntity('smartauthrevokedjti') . ")";
        $resql = $db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] SmartAuthOAuthToken::addRevokedJti SELECT failed: ' . $db->lasterror(), LOG_ERR);
            return -1;
        }
        $exists = ($db->num_rows($resql) > 0);
        $db->free($resql);
        if ($exists) {
            return 0;
        }

        $entity = isset($conf->entity) ? (int) $conf->entity : 1;
        $reason = substr((string) $reason, 0, 64);

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "smartauth_revoked_jti"
            . " (jti, revoked_at, expires_at, reason, entity)"
            . " VALUES ("
            . "'" . $db->escape($jti) . "',"
            . "'" . $db->idate(dol_now()) . "',"
            . "'" . $db->idate((int) $expiresAt) . "',"
            . "'" . $db->escape($reason) . "',"
            . $entity
            . ")";
        if (!$db->query($sql)) {
            dol_syslog('[SmartAuth] SmartAuthOAuthToken::addRevokedJti INSERT failed for jti=' . $jti . ': ' . $db->lasterror(), LOG_ERR);
            return -1;
        }
        dol_syslog('[SmartAuth] SmartAuthOAuthToken: jti revoked (jti=' . $jti . ', reason=' . $reason . ')', LOG_INFO);
        return 1;
    }

    /**
     * Rowids of the not-yet-revoked tokens matching a WHERE fragment, scoped
     * to the visible entities.
     *
     * @param DoliDB $db
     * @param string $where SQL fragment beginning with " AND ..."
     * @return int[]|null Null on SQL error
     */
    private static function selectActiveIds(DoliDB $db, $where)
    {
        $sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "smartauth_oauth_tokens";
        $sql .= " WHERE revoked_at IS NULL";
        $sql .= $where;
        $sql .= " AND entity IN (" . getEntity('smartauthoauthtoken') . ")";
        $resql = $db->query($sql);
        if (!$resql) {
            dol_syslog("[SmartAuth] SmartAuthOAuthToken::selectActiveIds - query failed: " . $db->lasterror(), LOG_ERR);
            return null;
        }
        $ids = array();
        while ($obj = $db->fetch_object($resql)) {
            $ids[] = (int) $obj->rowid;
        }
        $db->free($resql);
        return $ids;
    }

    /**
     * Revoke (and publish) the not-yet-revoked tokens matching a WHERE fragment.
     *
     * @param DoliDB $db
     * @param string $where  SQL fragment beginning with " AND ..."
     * @param string $reason Short label stored with the published jti
     * @param string $caller Method name for the log
     * @return int Number of revoked tokens or -1 if error
     */
    private static function revokeMatching(DoliDB $db, $where, $reason, $caller)
    {
        $ids = self::selectActiveIds($db, $where);
        if ($ids === null) {
            dol_syslog("[SmartAuth] SmartAuthOAuthToken::" . $caller . " - token lookup failed", LOG_ERR);
            return -1;
        }
        $count = self::revokeAndPublish($db, $ids, $reason);
        if ($count < 0) {
            dol_syslog("[SmartAuth] SmartAuthOAuthToken::" . $caller . " - revocation failed", LOG_ERR);
        }
        return $count;
    }

    /**
     * Check if token is revoked
     *
     * @return bool True if revoked
     */
    public function isRevoked()
    {
        return !empty($this->revoked_at);
    }

    /**
     * Check if token is expired
     *
     * @return bool True if expired
     */
    public function isExpired()
    {
        if (empty($this->expires_at)) {
            return true;
        }
        $expiresAt = is_numeric($this->expires_at) ? $this->expires_at : strtotime($this->expires_at);
        return $expiresAt < dol_now();
    }

    /**
     * Check if token is valid (not expired and not revoked)
     *
     * @return bool True if valid
     */
    public function isValid()
    {
        return !$this->isExpired() && !$this->isRevoked();
    }

    /**
     * Check if this is an access token
     *
     * @return bool True if access token
     */
    public function isAccessToken()
    {
        return $this->token_type === self::TOKEN_TYPE_ACCESS;
    }

    /**
     * Check if this is a refresh token
     *
     * @return bool True if refresh token
     */
    public function isRefreshToken()
    {
        return $this->token_type === self::TOKEN_TYPE_REFRESH;
    }

    /**
     * Revoke all tokens for a specific user and client
     *
     * @param DoliDB $db       Database handler
     * @param int    $userId   User ID
     * @param int    $clientId Client ID
     * @param string $reason Short label stored with the published jti
     * @return int             Number of revoked tokens or -1 if error
     */
    public static function revokeAllForUserAndClient(DoliDB $db, $userId, $clientId, $reason = 'revoked')
    {
        return self::revokeMatching($db, " AND fk_user = " . ((int) $userId) . " AND fk_client = " . ((int) $clientId), $reason, 'revokeAllForUserAndClient');
    }

    /**
     * Revoke all tokens for a specific user.
     *
     * Multi-tenant safe: scoped to the entities the caller can see via
     * getEntity('smartauthoauthtoken'). Without this filter, a logout in
     * entity A could ripple to revoke tokens issued in entity B for the
     * same Dolibarr user.
     *
     * @param DoliDB $db     Database handler
     * @param int    $userId User ID
     * @param string $reason Short label stored with the published jti
     * @return int           Number of revoked tokens or -1 if error
     */
    public static function revokeAllForUser(DoliDB $db, $userId, $reason = 'revoked')
    {
        return self::revokeMatching($db, " AND fk_user = " . ((int) $userId), $reason, 'revokeAllForUser');
    }

    /**
     * Build the WHERE predicate selecting the tokens of one subject.
     *
     * The subject id-space depends on subject_type, so a bare `fk_user = X`
     * filter is wrong for external subjects (account/member carry fk_user = 0,
     * the sentinel). This routes to the right column and pins subject_type so
     * the sentinel 0 never collapses account and member rows together.
     *
     * @param DoliDB $db
     * @param string $subjectType 'account' | 'member' | 'user'
     * @param int    $subjectId   rowid in the table matching $subjectType
     * @return string SQL fragment beginning with " AND ..."
     */
    private static function subjectWhereClause(DoliDB $db, $subjectType, $subjectId)
    {
        if ($subjectType === 'account') {
            return " AND subject_type = 'account' AND fk_societe_account = " . ((int) $subjectId);
        }
        if ($subjectType === 'member') {
            return " AND subject_type = 'member' AND fk_adherent = " . ((int) $subjectId);
        }
        return " AND subject_type = 'user' AND fk_user = " . ((int) $subjectId);
    }

    /**
     * Revoke all active tokens for a subject (account/member/user). Multi-tenant
     * safe like revokeAllForUser. Prefer this over revokeAllForUser when the
     * subject may be external (account/member), to avoid the fk_user = 0
     * sentinel matching every external token.
     *
     * @param DoliDB $db
     * @param string $subjectType 'account' | 'member' | 'user'
     * @param int    $subjectId
     * @param string $reason Short label stored with the published jti
     * @return int Number of revoked tokens or -1 on error
     */
    public static function revokeAllForSubject(DoliDB $db, $subjectType, $subjectId, $reason = 'revoked')
    {
        return self::revokeMatching($db, self::subjectWhereClause($db, $subjectType, $subjectId), $reason, 'revokeAllForSubject');
    }

    /**
     * Revoke all active tokens for a subject and a specific client.
     *
     * @param DoliDB $db
     * @param string $subjectType 'account' | 'member' | 'user'
     * @param int    $subjectId
     * @param int    $clientId
     * @param string $reason Short label stored with the published jti
     * @return int Number of revoked tokens or -1 on error
     */
    public static function revokeAllForSubjectAndClient(DoliDB $db, $subjectType, $subjectId, $clientId, $reason = 'revoked')
    {
        return self::revokeMatching($db, " AND fk_client = " . ((int) $clientId) . self::subjectWhereClause($db, $subjectType, $subjectId), $reason, 'revokeAllForSubjectAndClient');
    }

    /**
     * Delete all expired and revoked tokens older than specified time
     *
     * @param DoliDB $db      Database handler
     * @param int    $seconds Minimum age in seconds (default 7 days)
     * @return int            Number of deleted tokens or -1 if error
     */
    public static function deleteExpired(DoliDB $db, $seconds = 604800)
    {
        $cutoff = dol_now() - $seconds;

        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "smartauth_oauth_tokens";
        $sql .= " WHERE (expires_at < '" . $db->idate(dol_now()) . "'";
        $sql .= " OR revoked_at IS NOT NULL)";
        $sql .= " AND datec < '" . $db->idate($cutoff) . "'";

        $resql = $db->query($sql);
        if ($resql) {
            return $db->affected_rows($resql);
        }

        dol_syslog("[SmartAuth] SmartAuthOAuthToken::deleteExpired - query failed: " . $db->lasterror(), LOG_ERR);
        return -1;
    }

    /**
     * Initialise object with example values
     *
     * @return void
     */
    public function initAsSpecimen()
    {
        $this->initAsSpecimenCommon();
        $this->token_hash = self::hashToken('specimen-token-12345');
        $this->token_type = self::TOKEN_TYPE_ACCESS;
        $this->fk_client = 1;
        $this->fk_user = 1;
        $this->scopes = json_encode(array('openid', 'profile'));
        $this->jti = self::generateJti();
        $this->expires_at = dol_now() + 3600;
    }
}
