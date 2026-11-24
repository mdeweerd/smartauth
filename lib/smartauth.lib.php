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

	$head[$h][0] = dol_buildpath("/smartauth/admin/fieldconfig.php", 1);
	$head[$h][1] = $langs->trans("SmartauthFieldConfig");
	$head[$h][2] = 'fieldconfig';
	$h++;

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
 * Prepare the sub-tabs of the SmartAuth tab of a user card, one per list:
 * logical devices, tokens and API connections of that user.
 *
 * @param User $object User whose card is displayed
 * @return array<int,array<int,string>>
 */
function smartauthUserPrepareHead($object)
{
	global $langs, $conf;

	$langs->load("smartauth@smartauth");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/smartauth/user_tab.php", 1).'?id='.((int) $object->id);
	$head[$h][1] = $langs->trans("SmartAuthUserTabDevices");
	$head[$h][2] = 'devices';
	$h++;

	$head[$h][0] = dol_buildpath("/smartauth/auth_list.php", 1).'?userid='.((int) $object->id);
	$head[$h][1] = $langs->trans("SmartAuthUserTabTokens");
	$head[$h][2] = 'tokens';
	$h++;

	$head[$h][0] = dol_buildpath("/smartauth/logs_list.php", 1).'?userid='.((int) $object->id);
	$head[$h][1] = $langs->trans("SmartAuthUserTabLogs");
	$head[$h][2] = 'logs';
	$h++;

	complete_head_from_modules($conf, $langs, $object, $head, $h, 'smartauthuser@smartauth');

	complete_head_from_modules($conf, $langs, $object, $head, $h, 'smartauthuser@smartauth', 'remove');

	return $head;
}

/**
 * Security checks of the SmartAuth tab of a user card, shared by its sub-tabs
 * (user_tab.php, and auth_list.php / logs_list.php opened with ?userid=): the
 * rules of the Dolibarr user card. Ends the request when the card may not be
 * read.
 *
 * @param User $user         User browsing the card
 * @param int  $targetUserId User whose card is displayed
 * @return bool True when $user may act on the SmartAuth data of that user:
 *              right to edit their own card, or the cards of the other users
 */
function smartauthUserTabCheckAccess($user, $targetUserId)
{
	if ($targetUserId <= 0) {
		accessforbidden();
	}

	restrictedArea($user, 'user', $targetUserId, 'user&user', 'user');

	if ((int) $user->id !== (int) $targetUserId && empty($user->admin) && !$user->hasRight("user", "user", "read")) {
		accessforbidden();
	}

	return (((int) $user->id === (int) $targetUserId) && $user->hasRight("user", "self", "write"))
		|| (((int) $user->id !== (int) $targetUserId) && $user->hasRight("user", "user", "write"));
}

/**
 * Print the header of the SmartAuth tab of a user card (user tabs and banner),
 * then open the sub-tab $active. Same layout as a core list shown in the card
 * of its parent (eventorganization/conferenceorbooth_list.php in a thirdparty
 * card). The caller closes the sub-tab with dol_get_fiche_end().
 *
 * @param User   $user    User browsing the card
 * @param User   $object  User whose card is displayed
 * @param string $active  Sub-tab to open: 'devices', 'tokens' or 'logs'
 * @param string $paramid URL parameter carrying the user id on the page, for
 *                        the previous/next links of the banner
 * @return void
 */
function smartauthPrintUserTabHead($user, $object, $active, $paramid = 'id')
{
	global $langs;

	require_once DOL_DOCUMENT_ROOT.'/core/lib/usergroups.lib.php';

	print dol_get_fiche_head(user_prepare_head($object), 'tabSmartAuth', $langs->trans("User"), -1, 'user');

	$canreaduser = (!empty($user->admin) || $user->hasRight("user", "user", "read"));
	$linkback = '';
	if ($canreaduser) {
		$linkback = '<a href="'.DOL_URL_ROOT.'/user/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';
	}
	dol_banner_tab($object, $paramid, $linkback, ($canreaduser ? 1 : 0), 'rowid', 'ref');
	print '<div class="underbanner clearboth"></div>';

	print dol_get_fiche_end();

	print dol_get_fiche_head(smartauthUserPrepareHead($object), $active, '', -1, '', 0, '', 'reposition');
}

/**
 * Rename a device of a user (the phone, llx_smartauth_user_devices) and copy
 * the name on its applications (llx_smartauth_devices, one row per PWA on the
 * phone, the device of each token), as the app does when the user renames it
 * (UserDeviceController): the name of an application is a copy of the name
 * of its phone.
 *
 * @param int    $userDeviceId Device (llx_smartauth_user_devices.rowid)
 * @param int    $ownerId      User owning the device, checked by rename()
 * @param string $newLabel     New name
 * @return bool False when refused: device of another user, empty name or
 *              name of another device of the user
 */
function smartauthRenameUserDevice($userDeviceId, $ownerId, $newLabel)
{
	global $db, $conf;

	dol_include_once('/smartauth/class/smartauthuserdevice.class.php');

	$newLabel = SmartAuthUserDevice::normaliseLabel((string) $newLabel);
	$userDeviceRepo = new SmartAuthUserDevice($db);
	if (!$userDeviceRepo->rename((int) $userDeviceId, (int) $ownerId, $newLabel, (int) $conf->entity)) {
		return false;
	}

	$sql = "UPDATE ".MAIN_DB_PREFIX."smartauth_devices";
	$sql .= " SET label = '".$db->escape($newLabel)."'";
	$sql .= " WHERE fk_user_device = ".((int) $userDeviceId);
	$sql .= " AND fk_user_creat = ".((int) $ownerId);
	$sql .= " AND entity = ".((int) $conf->entity);
	if (!$db->query($sql)) {
		dol_syslog('[SmartAuth] smartauthRenameUserDevice: copy of the name on the applications of device '.((int) $userDeviceId).' failed: '.$db->lasterror(), LOG_ERR);
	}

	return true;
}

/**
 * Whether a user may rename the device of a token of the token list.
 *
 * @param User   $user          User browsing the list
 * @param int    $ownerId       Owner of the token (fk_authid)
 * @param string $authElement   Kind of owner of the token (auth_element)
 * @param int    $cardUserId    User whose card shows the list, 0 in the list of all tokens
 * @param bool   $canManageCard smartauthUserTabCheckAccess() for that card
 * @return bool
 */
function smartauthCanRenameTokenDevice($user, $ownerId, $authElement, $cardUserId, $canManageCard)
{
	if ($cardUserId > 0) {
		return $canManageCard && $authElement === 'user' && (int) $ownerId === (int) $cardUserId;
	}

	return !empty($user->admin) || ($authElement === 'user' && (int) $ownerId === (int) $user->id);
}

/**
 * Filter of a column of the token or log list linked to another object (type
 * "integer:Class:path"), in the sub-tab of a user card. The select printed by
 * smartauthShowSearchInputField() lists every object of the entity, beyond
 * what the reader of the card may see (every device, every user, every
 * token): here a device is searched by its ref or label and a token by its
 * id, in a text field, and the other linked columns are not filtered.
 *
 * @param string $key   Field of the list
 * @param mixed  $value Current search value
 * @return string HTML of the filter, '' for a column not filtered
 */
function smartauthUserTabSearchInputField($key, $value)
{
	if (!in_array($key, array('fk_device_id', 'fk_key'), true)) {
		return '';
	}

	return '<input type="text" class="flat maxwidth100" name="search_'.$key.'" value="'.dol_escape_htmltag((string) $value).'">';
}

/**
 * SQL of the filter printed by smartauthUserTabSearchInputField().
 *
 * @param string $key   Field of the list
 * @param string $value Searched value
 * @param string $alias Alias of the table of the list
 * @return string SQL fragment starting with " AND ", '' when nothing is filtered
 */
function smartauthUserTabSearchSql($key, $value, $alias = 't')
{
	if ($value === '') {
		return '';
	}
	if ($key === 'fk_device_id') {
		// The name shown is the one of the phone of the device when it has one
		$sql = " AND ".$alias.".fk_device_id IN (SELECT d.rowid FROM ".MAIN_DB_PREFIX."smartauth_devices as d";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."smartauth_user_devices as ud ON ud.rowid = d.fk_user_device";
		$sql .= " WHERE 1 = 1".natural_search(array('d.ref', 'd.label', 'ud.label'), $value).")";
		return $sql;
	}
	if ($key === 'fk_key') {
		return natural_search($alias.".fk_key", $value, 1);
	}

	return '';
}

/**
 * SQL restriction of llx_smartauth_logs to the logs of the tokens of a user,
 * for the sub-tab of their card. A log row belongs to the entity of the token
 * it points at: llx_smartauth_logs.entity is nullable on old rows.
 *
 * @param int    $userId User whose card is displayed
 * @param string $alias  Alias of llx_smartauth_logs in the query
 * @return string SQL fragment starting with " AND "
 */
function smartauthLogsOfUserSql($userId, $alias = 't')
{
	$sql = " AND ".$alias.".fk_key IN (SELECT rowid FROM ".MAIN_DB_PREFIX."smartauth_auth";
	$sql .= " WHERE fk_authid = ".((int) $userId)." AND auth_element = 'user'";
	$sql .= " AND entity IN (".getEntity('auth')."))";

	return $sql;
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

/**
 * Print the search filter of a list column built on $object->fields.
 *
 * A field linked to a SmartAuth class (type 'integer:SmartAuthDevices:smartauth/...')
 * cannot go through showInputField() on Dolibarr 19 to 21: those versions resolve
 * the link from "<element>@<module>:<field>", and the element of our classes
 * ('auth', 'logs') does not match any class file, so selectForForms() falls back to
 * the bare class name, has no path to include and prints
 * "selectForForms: Error bad setup of field". Handing selectForForms() the full
 * "Class:path" description takes the path that works from Dolibarr 18 to develop.
 * Links to core classes keep showInputField(), which enables the ajax search mode
 * on Dolibarr 22 and later.
 *
 * @param Form         $form    Form helper of the page
 * @param CommonObject $object  Object whose fields describe the columns
 * @param array<string,mixed> $val Field definition
 * @param string       $key     Field name
 * @param mixed        $value   Current search value
 * @param string       $morecss CSS classes of the input
 * @return string HTML of the filter
 */
function smartauthShowSearchInputField($form, $object, $val, $key, $value, $morecss)
{
	$reg = array();
	if (preg_match('/^integer:([^:]+):(smartauth\/[^:]+)/', (string) $val['type'], $reg)) {
		return $form->selectForForms($reg[1].':'.$reg[2], 'search_'.$key, (int) $value, '1', '', '', $morecss);
	}

	return $object->showInputField($val, $key, $value, '', '', 'search_', $morecss, 1);
}

/**
 * Refuse the request unless it carries the CSRF token of the session.
 *
 * For state-changing actions triggered by a GET link: main.inc.php only
 * checks the token of actions named after its own list (add, del, set,
 * update...), so a page must check the others itself.
 *
 * @param string $action Action being run, for the log
 * @return void
 */
function smartauthRequireCsrfToken($action)
{
	$token = (string) GETPOST('token', 'alpha');
	if ($token === '' || !hash_equals((string) currentToken(), $token)) {
		global $user;
		dol_syslog('[SmartAuth] action '.$action.' refused on '.basename($_SERVER['PHP_SELF'] ?? '').': missing or invalid CSRF token (user '.((int) $user->id).')', LOG_WARNING);
		accessforbidden('Bad value for CSRF token');
	}
}
