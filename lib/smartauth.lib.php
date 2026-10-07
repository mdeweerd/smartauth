<?php
/* Copyright (C) 2024 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    smartauth/lib/smartauth.lib.php
 * \ingroup smartauth
 * \brief   Library files with common functions for Smartauth
 */

/**
 * Prepare admin pages header
 *
 * @return array
 */
function smartauthAdminPrepareHead()
{
	global $langs, $conf;

	// global $db;
	// $extrafields = new ExtraFields($db);
	// $extrafields->fetch_name_optionals_label('myobject');

	$langs->load("smartauth@smartauth");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/smartauth/admin/setup.php", 1);
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	$head[$h][0] = dol_buildpath("/smartauth/admin/smartauth_oauth_setup.php", 1);
	$head[$h][1] = $langs->trans("SmartAuthOAuthSetup");
	$head[$h][2] = 'oauth';
	$h++;

	$head[$h][0] = dol_buildpath("/smartauth/admin/smartauth_oauth_clients.php", 1);
	$head[$h][1] = $langs->trans("OAuthClients");
	$head[$h][2] = 'oauthclients';
	$h++;

	/*
	$head[$h][0] = dol_buildpath("/smartauth/admin/myobject_extrafields.php", 1);
	$head[$h][1] = $langs->trans("ExtraFields");
	$nbExtrafields = is_countable($extrafields->attributes['myobject']['label']) ? count($extrafields->attributes['myobject']['label']) : 0;
	if ($nbExtrafields > 0) {
		$head[$h][1] .= ' <span class="badge">' . $nbExtrafields . '</span>';
	}
	$head[$h][2] = 'myobject_extrafields';
	$h++;
	*/

	$head[$h][0] = dol_buildpath("/smartauth/admin/geoip.php", 1);
	$head[$h][1] = $langs->trans("SetupGeoIP");
	$head[$h][2] = 'geoip';
	$h++;

	$head[$h][0] = dol_buildpath("/smartauth/admin/about.php", 1);
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	// Show more tabs from modules
	// Entries must be declared in modules descriptor with line
	//$this->tabs = array(
	//	'entity:+tabname:Title:@smartauth:/smartauth/mypage.php?id=__ID__'
	//); // to add new tab
	//$this->tabs = array(
	//	'entity:-tabname:Title:@smartauth:/smartauth/mypage.php?id=__ID__'
	//); // to remove a tab
	complete_head_from_modules($conf, $langs, null, $head, $h, 'smartauth@smartauth');

	complete_head_from_modules($conf, $langs, null, $head, $h, 'smartauth@smartauth', 'remove');

	return $head;
}

/**
 * SQL restriction of llx_smartauth_logs to the rows a user may read.
 *
 * A log row belongs to the token it points at (fk_key), hence to the entity of
 * that token: llx_smartauth_logs.entity is nullable on old rows. A reader sees
 * the logs of their own tokens; an admin those of every token of the visible
 * entities. Rows written before authentication carry no token and no tenant:
 * they belong to the whole instance and only the admins of the main entity see
 * them.
 *
 * @param User   $user  User reading the logs
 * @param string $alias Alias of llx_smartauth_logs in the query
 * @return string SQL fragment starting with " AND "
 */
function smartauthLogsScopeSql($user, $alias = 't')
{
	global $conf;

	$tokens = "SELECT rowid FROM ".MAIN_DB_PREFIX."smartauth_auth WHERE entity IN (".getEntity('auth').")";
	if (empty($user->admin)) {
		return " AND ".$alias.".fk_key IN (".$tokens." AND fk_authid = ".((int) $user->id).")";
	}

	$sql = " AND (".$alias.".fk_key IN (".$tokens.")";
	if ((int) $conf->entity === 1) {
		$sql .= " OR ((".$alias.".fk_key IS NULL OR ".$alias.".fk_key = 0)";
		$sql .= " AND (".$alias.".entity IS NULL OR ".$alias.".entity IN (0, 1)))";
	}
	$sql .= ")";

	return $sql;
}
