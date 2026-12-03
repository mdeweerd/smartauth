<?php
/* Copyright (C) 2026 Solauv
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
 * \file    smartauth/lib/smartauth_user.lib.php
 * \ingroup smartauth
 * \brief   SmartAuth tab of a user card: its sub-tabs (devices, tokens, API
 *          connections), their header, access rules and list filters.
 */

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
 * Whether a user may read the lists of the SmartAuth tab of a user card
 * (devices, tokens, API connections), once the card itself may be read
 * (smartauthUserTabCheckAccess()).
 *
 * The lists show the sessions of the user: IP addresses, browsers, dates.
 * Reading the other users is not enough to see them, as in the token list of
 * the menu, which shows a reader their own tokens only: on the card of
 * another user, the right to read SmartAuth objects is needed too. Everyone
 * reads the lists of their own card.
 *
 * @param User $user         User browsing the card
 * @param int  $targetUserId User whose card is displayed
 * @return bool
 */
function smartauthUserTabCanReadLists($user, $targetUserId)
{
	if ((int) $user->id === (int) $targetUserId || !empty($user->admin)) {
		return true;
	}

	return (bool) $user->hasRight('smartauth', 'read');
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
function smartauthUserTabSearchInputOnLinkedField($key, $value)
{
	if (!in_array($key, array('fk_device_id', 'fk_key'), true)) {
		return '';
	}

	return '<input type="text" class="flat maxwidth100" name="search_'.$key.'" value="'.dol_escape_htmltag((string) $value).'">';
}

/**
 * SQL of the filter printed by smartauthUserTabSearchInputOnLinkedField().
 *
 * @param string $key   Field of the list
 * @param string $value Searched value
 * @param string $alias Alias of the table of the list
 * @return string SQL fragment starting with " AND ", '' when nothing is filtered
 */
function smartauthUserTabSqlFilterOnLinkedField($key, $value, $alias = 't')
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
function smartauthSqlFilterLogsOfUserTokens($userId, $alias = 't')
{
	$sql = " AND ".$alias.".fk_key IN (SELECT rowid FROM ".MAIN_DB_PREFIX."smartauth_auth";
	$sql .= " WHERE fk_authid = ".((int) $userId)." AND auth_element = 'user'";
	$sql .= " AND entity IN (".getEntity('auth')."))";

	return $sql;
}
