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
 * Print the sortable column titles of a list built on $object->fields, for
 * the columns checked in $arrayfields (same rendering as the ModuleBuilder
 * lists).
 *
 * @param CommonObject $object     Object whose fields describe the columns
 * @param array        $arrayfields Columns definition, keyed 't.<field>'
 * @param string       $param      Extra URL parameters of the sort links
 * @param string       $sortfield  Current sort field
 * @param string       $sortorder  Current sort order
 * @param array        $totalarray Totals of the list, 'nbfield' is incremented
 * @return void
 */
function smartauthPrintListFieldTitles($object, $arrayfields, $param, $sortfield, $sortorder, &$totalarray)
{
	foreach ($object->fields as $key => $val) {
		if (empty($arrayfields['t.'.$key]['checked'])) {
			continue;
		}
		$cssforfield = (empty($val['csslist']) ? (empty($val['css']) ? '' : $val['css']) : $val['csslist']);
		if ($key == 'status') {
			$cssforfield .= ($cssforfield ? ' ' : '').'center';
		} elseif (in_array($val['type'], array('date', 'datetime', 'timestamp'))) {
			$cssforfield .= ($cssforfield ? ' ' : '').'center';
		} elseif (in_array($val['type'], array('double(24,8)', 'double(6,3)', 'integer', 'real', 'price')) && !in_array($key, array('id', 'rowid', 'ref', 'status')) && $val['label'] != 'TechnicalID' && empty($val['arrayofkeyval'])) {
			$cssforfield .= ($cssforfield ? ' ' : '').'right';
		}
		// The 'small' css must not be used for a title label
		$cssforfield = preg_replace('/small\s*/', '', $cssforfield);
		print getTitleFieldOfList($arrayfields['t.'.$key]['label'], 0, $_SERVER['PHP_SELF'], 't.'.$key, '', $param, ($cssforfield ? 'class="'.$cssforfield.'"' : ''), $sortfield, $sortorder, ($cssforfield ? $cssforfield.' ' : ''), 0, (empty($val['helplist']) ? '' : $val['helplist']))."\n";
		$totalarray['nbfield']++;
	}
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
