<?php

/**
 * UserGroupClaims.php
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace SmartAuth\Api\OAuth2;

/**
 * "groups" and "roles" claims of a Dolibarr user, shared by the ID token
 * (TokenService) and the userinfo endpoint.
 */
class UserGroupClaims
{
    /**
     * Add the groups/roles claims the granted scopes allow.
     *
     * @param array      $claims Current claims
     * @param \DoliDB    $db     Database handler
     * @param \User      $user   Dolibarr user (loaded)
     * @param string[]   $scopes Granted scopes
     * @return array             Claims, with groups/roles when granted and not empty
     */
    public static function add(array $claims, $db, \User $user, array $scopes)
    {
        if (in_array('groups', $scopes, true)) {
            $groups = self::groups($db, $user);
            if (!empty($groups)) {
                $claims['groups'] = $groups;
            }
        }
        if (in_array('roles', $scopes, true)) {
            $roles = self::roles($db, $user);
            if (!empty($roles)) {
                $claims['roles'] = $roles;
            }
        }
        return $claims;
    }

    /**
     * Names of the user's Dolibarr groups.
     *
     * @param \DoliDB $db   Database handler
     * @param \User   $user Dolibarr user
     * @return string[]
     */
    public static function groups($db, \User $user)
    {
        global $conf;

        // Read the membership table: core never fills $user->user_group_list
        // (only its REST API does), so relying on it always gave no group.
        $entity = (int) $conf->entity;
        $sql = "SELECT DISTINCT g.nom FROM " . MAIN_DB_PREFIX . "usergroup as g";
        $sql .= " INNER JOIN " . MAIN_DB_PREFIX . "usergroup_user as ug ON ug.fk_usergroup = g.rowid";
        $sql .= " WHERE ug.fk_user = " . (int) $user->id;
        $sql .= " AND g.entity IN (0, " . $entity . ")";
        $sql .= " AND ug.entity IN (0, " . $entity . ")";
        $sql .= " ORDER BY g.nom";
        $resql = $db->query($sql);
        if (!$resql) {
            dol_syslog('[SmartAuth] UserGroupClaims::groups - query failed: ' . $db->lasterror(), LOG_ERR);
            return [];
        }

        $groups = [];
        while ($obj = $db->fetch_object($resql)) {
            $groups[] = $obj->nom;
        }
        $db->free($resql);

        return $groups;
    }

    /**
     * Roles derived from the admin flag and the group mapping.
     *
     * @param \DoliDB $db   Database handler
     * @param \User   $user Dolibarr user
     * @return string[]
     */
    public static function roles($db, \User $user)
    {
        $roles = ['ROLE_USER'];
        if (!empty($user->admin)) {
            $roles[] = 'ROLE_ADMIN';
        }

        $roleMapping = self::roleMapping();
        foreach (self::groups($db, $user) as $group) {
            if (isset($roleMapping[$group])) {
                $roles[] = $roleMapping[$group];
            }
        }

        return array_values(array_unique($roles));
    }

    /**
     * Group name => role, defaults merged with SMARTAUTH_OAUTH_ROLE_MAPPING (JSON).
     *
     * @return array<string,string>
     */
    public static function roleMapping()
    {
        $mapping = [
            'Administrateurs' => 'ROLE_ADMIN',
            'Bureau' => 'ROLE_BUREAU',
            'Membres' => 'ROLE_MEMBER',
        ];

        $customMapping = getDolGlobalString('SMARTAUTH_OAUTH_ROLE_MAPPING', '');
        if (!empty($customMapping)) {
            $decoded = json_decode($customMapping, true);
            if (is_array($decoded)) {
                $mapping = array_merge($mapping, $decoded);
            } else {
                dol_syslog('[SmartAuth] UserGroupClaims::roleMapping - SMARTAUTH_OAUTH_ROLE_MAPPING is not a JSON object, ignored', LOG_WARNING);
            }
        }

        return $mapping;
    }
}
