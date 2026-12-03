<?php
/* Copyright (C) 2007-2017 Laurent Destailleur  <eldy@users.sourceforge.net>
 * Copyright (C) 2024 Eric Seigne <eric.seigne@cap-rel.fr>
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
 *   	\file       auth_list.php
 *		\ingroup    smartauth
 *		\brief      List page for auth
 */

//if (! defined('NOREQUIREDB'))              define('NOREQUIREDB', '1');				// Do not create database handler $db
//if (! defined('NOREQUIREUSER'))            define('NOREQUIREUSER', '1');				// Do not load object $user
//if (! defined('NOREQUIRESOC'))             define('NOREQUIRESOC', '1');				// Do not load object $mysoc
//if (! defined('NOREQUIRETRAN'))            define('NOREQUIRETRAN', '1');				// Do not load object $langs
//if (! defined('NOSCANGETFORINJECTION'))    define('NOSCANGETFORINJECTION', '1');		// Do not check injection attack on GET parameters
//if (! defined('NOSCANPOSTFORINJECTION'))   define('NOSCANPOSTFORINJECTION', '1');		// Do not check injection attack on POST parameters
//if (! defined('NOTOKENRENEWAL'))           define('NOTOKENRENEWAL', '1');				// Do not roll the Anti CSRF token (used if MAIN_SECURITY_CSRF_WITH_TOKEN is on)
//if (! defined('NOSTYLECHECK'))             define('NOSTYLECHECK', '1');				// Do not check style html tag into posted data
//if (! defined('NOREQUIREMENU'))            define('NOREQUIREMENU', '1');				// If there is no need to load and show top and left menu
//if (! defined('NOREQUIREHTML'))            define('NOREQUIREHTML', '1');				// If we don't need to load the html.form.class.php
//if (! defined('NOREQUIREAJAX'))            define('NOREQUIREAJAX', '1');       	  	// Do not load ajax.lib.php library
//if (! defined("NOLOGIN"))                  define("NOLOGIN", '1');					// If this page is public (can be called outside logged session). This include the NOIPCHECK too.
//if (! defined('NOIPCHECK'))                define('NOIPCHECK', '1');					// Do not check IP defined into conf $dolibarr_main_restrict_ip
//if (! defined("MAIN_LANG_DEFAULT"))        define('MAIN_LANG_DEFAULT', 'auto');					// Force lang to a particular value
//if (! defined("MAIN_AUTHENTICATION_MODE")) define('MAIN_AUTHENTICATION_MODE', 'aloginmodule');	// Force authentication handler
//if (! defined("MAIN_SECURITY_FORCECSP"))   define('MAIN_SECURITY_FORCECSP', 'none');	// Disable all Content Security Policies
//if (! defined('CSRFCHECK_WITH_TOKEN'))     define('CSRFCHECK_WITH_TOKEN', '1');		// Force use of CSRF protection with tokens even for GET
//if (! defined('NOBROWSERNOTIF'))     		 define('NOBROWSERNOTIF', '1');				// Disable browser notification
//if (! defined('NOSESSION'))                define('NOSESSION', '1');					// On CLI mode, no need to use web sessions

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"] . "/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1)) . "/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1)) . "/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1))) . "/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1))) . "/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT . '/core/class/html.formcompany.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/company.lib.php';

// load module libraries
dol_include_once('/smartauth/class/smartauth.class.php');
dol_include_once('/smartauth/class/smartauthdevices.class.php');
dol_include_once('/smartauth/lib/smartauth.lib.php');
dol_include_once('/smartauth/lib/smartauth_user.lib.php');
dol_include_once('/smartauth/class/smartauthuserdevice.class.php');

// for other modules
//dol_include_once('/othermodule/class/otherobject.class.php');

// Load translation files required by the page
$langs->loadLangs(array("smartauth@smartauth", "other"));

$action     = GETPOST('action', 'aZ09') ? GETPOST('action', 'aZ09') : 'view'; // The action 'create'/'add', 'edit'/'update', 'view', ...
$massaction = GETPOST('massaction', 'alpha'); // The bulk action (combo box choice into lists)
$show_files = GETPOST('show_files', 'int'); // Show files area generated by bulk actions ?
$confirm    = GETPOST('confirm', 'alpha'); // Result of a confirmation
$cancel     = GETPOST('cancel', 'alpha'); // We click on a Cancel button
$toselect   = GETPOST('toselect', 'array'); // Array of ids of elements selected into a list
// User whose card shows this list, in a sub-tab of its SmartAuth tab
// (smartauthUserPrepareHead()): the tokens of that user only.
$userid     = (int) GETPOST('userid', 'int');
$contextpage = GETPOST('contextpage', 'aZ') ? GETPOST('contextpage', 'aZ') : str_replace('_', '', basename(dirname(__FILE__)) . basename(__FILE__, '.php')) . ($userid > 0 ? 'user' : ''); // To manage different context of search
$backtopage = GETPOST('backtopage', 'alpha'); // Go back to a dedicated page
$optioncss  = GETPOST('optioncss', 'aZ'); // Option for the css output (always '' except when 'print')
$mode       = GETPOST('mode', 'aZ'); // The output mode ('list', 'kanban', 'hierarchy', 'calendar', ...)

$id = (int) (GETPOST('id', 'int'));
$ref = GETPOST('ref', 'alpha');

// Load variable for pagination
$limit = (int) (GETPOST('limit', 'int') ? GETPOST('limit', 'int') : $conf->liste_limit);
$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortorder = GETPOST('sortorder', 'aZ09comma');
$page = (int) (GETPOSTISSET('pageplusone') ? ((int) GETPOST('pageplusone') - 1) : GETPOST("page", 'int'));
if (empty($page) || $page < 0 || GETPOST('button_search', 'alpha') || GETPOST('button_removefilter', 'alpha')) {
	// If $page is not defined, or '' or -1 or if we click on clear filters
	$page = 0;
}
$offset = $limit * $page;
$pageprev = $page - 1;
$pagenext = $page + 1;

// Initialize technical objects
$object = new SmartAuth($db);
if ($userid > 0) {
	// Always the user of the card
	$object->fields['fk_authid']['visible'] = 0;
	$object->fields['auth_element']['visible'] = 0;
}
$extrafields = new ExtraFields($db);
$diroutputmassaction = $conf->smartauth->dir_output . '/temp/massgeneration/' . $user->id;
// print "<p>contexte: $contextpage</p>";
$hookmanager->initHooks(array($contextpage)); 	// Note that conf->hooks_modules contains array of activated contexes

// Fetch optionals attributes and labels
$extrafields->fetch_name_optionals_label($object->table_element);
//$extrafields->fetch_name_optionals_label($object->table_element_line);

$search_array_options = $extrafields->getOptionalsFromPost($object->table_element, '', 'search_');

// Default sort order (if not yet defined by previous GETPOST)
if (!$sortfield) {
	reset($object->fields);					// Reset is required to avoid key() to return null.
	$sortfield = "t." . key($object->fields); // Set here default search field. By default 1st field in definition.
}
if (empty($sortorder)) {
	$sortorder = "DESC";
}

// Initialize array of search criterias
$search_all = GETPOST('search_all', 'alphanohtml');
$search = array();
foreach ($object->fields as $key => $val) {
	if (GETPOST('search_' . $key, 'alpha') !== '') {
		$search[$key] = GETPOST('search_' . $key, 'alpha');
	}
	if (preg_match('/^(date|timestamp|datetime)/', $val['type'])) {
		$search[$key . '_dtstart'] = dol_mktime(0, 0, 0, (int) GETPOST('search_' . $key . '_dtstartmonth', 'int'), (int) GETPOST('search_' . $key . '_dtstartday', 'int'), (int) GETPOST('search_' . $key . '_dtstartyear', 'int'));
		$search[$key . '_dtend'] = dol_mktime(23, 59, 59, (int) GETPOST('search_' . $key . '_dtendmonth', 'int'), (int) GETPOST('search_' . $key . '_dtendday', 'int'), (int) GETPOST('search_' . $key . '_dtendyear', 'int'));
	}
}

// List of fields to search into when doing a "search in all"
$fieldstosearchall = array();
foreach ($object->fields as $key => $val) {
	if (!empty($val['searchall'])) {
		$fieldstosearchall['t.'.$key] = $val['label'];
	}
}
$parameters = array('fieldstosearchall'=>$fieldstosearchall);
$reshook = $hookmanager->executeHooks('completeFieldsToSearchAll', $parameters, $object, $action); // Note that $action and $object may have been modified by some hooks
if ($reshook > 0) {
	$fieldstosearchall = empty($hookmanager->resArray['fieldstosearchall']) ? array() : $hookmanager->resArray['fieldstosearchall'];
} elseif ($reshook == 0) {
	$fieldstosearchall = array_merge($fieldstosearchall, empty($hookmanager->resArray['fieldstosearchall']) ? array() : $hookmanager->resArray['fieldstosearchall']);
}

// Definition of array of fields for columns
$arrayfields = array();
foreach ($object->fields as $key => $val) {
	// If $val['visible']==0, then we never show the field
	if (!empty($val['visible'])) {
		$visible = (int) dol_eval((string) $val['visible'], 1);
		$arrayfields['t.' . $key] = array(
			'label' => $val['label'],
			'checked' => (($visible < 0) ? 0 : 1),
			'enabled' => (abs($visible) != 3 && dol_eval((string) $val['enabled'], 1)),
			'position' => $val['position'],
			'help' => isset($val['help']) ? $val['help'] : ''
		);
	}
}
// Extra fields
include DOL_DOCUMENT_ROOT . '/core/tpl/extrafields_list_array_fields.tpl.php';

$object->fields = dol_sort_array($object->fields, 'position');
$arrayfields = dol_sort_array($arrayfields, 'position');

// The module declares a single permission (smartauth->read). A reader manages
// their own tokens only; deleting rows (audit trail of sessions) is for admins.
$permissiontoread = $user->hasRight('smartauth', 'read');
$permissiontoadd = 0;
$permissiontodelete = !empty($user->admin);
// Disabling tokens and renaming their device: a reader acts on their own
// tokens (the selection is filtered below); in a user card, the rules of the
// card (smartauthUserTabCheckAccess()).
$permissiontodisable = $permissiontoread;

// Security check (enable the most restrictive one)
if ($user->socid > 0) accessforbidden();
//if ($user->socid > 0) accessforbidden();
//$socid = 0; if ($user->socid > 0) $socid = $user->socid;
//$isdraft = (($object->status == $object::STATUS_DRAFT) ? 1 : 0);
//restrictedArea($user, $object->module, 0, $object->table_element, $object->element, 'fk_soc', 'rowid', $isdraft);
if (!isModEnabled("smartauth")) {
	accessforbidden('Module smartauth not enabled');
}
$cardUser = new User($db);
if ($userid > 0) {
	// Sub-tab of the user card: readable by whoever may read the card, as
	// the other sub-tabs of its SmartAuth tab.
	$permissiontodisable = smartauthUserTabCheckAccess($user, $userid);
	// The tokens of another user also need the right to read SmartAuth.
	if (!smartauthUserTabCanReadLists($user, $userid)) {
		accessforbidden();
	}
	// Whoever may edit the card deletes its tokens, as the SmartAuth tab of
	// the card always allowed.
	$permissiontodelete = $permissiontodisable;
	if ($cardUser->fetch($userid, '', '', 1) <= 0) {
		accessforbidden();
	}
	$cardUser->getrights(); // Counter of the Permissions tab of the card
} elseif (!$permissiontoread) {
	accessforbidden();
}


/*
 * Actions
 */

if (GETPOST('cancel', 'alpha')) {
	$action = 'list';
	$massaction = '';
}
if (!GETPOST('confirmmassaction', 'alpha') && $massaction != 'presend' && $massaction != 'confirm_presend') {
	$massaction = '';
}

$parameters = array('arrayfields' => &$arrayfields);
$reshook = $hookmanager->executeHooks('doActions', $parameters, $object, $action); // Note that $action and $object may have been modified by some hooks
if ($reshook < 0) {
	setEventMessages($hookmanager->error, $hookmanager->errors, 'errors');
}

if (empty($reshook)) {
	// Selection of new fields
	include DOL_DOCUMENT_ROOT . '/core/actions_changeselectedfields.inc.php';

	// Purge search criteria
	if (GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha')) { // All tests are required to be compatible with all browsers
		foreach ($object->fields as $key => $val) {
			$search[$key] = '';
			if (preg_match('/^(date|timestamp|datetime)/', $val['type'])) {
				$search[$key . '_dtstart'] = '';
				$search[$key . '_dtend'] = '';
			}
		}
		$toselect = array();
		$search_array_options = array();
	}
	if (
		GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha')
		|| GETPOST('button_search_x', 'alpha') || GETPOST('button_search.x', 'alpha') || GETPOST('button_search', 'alpha')
	) {
		$massaction = ''; // Protection to avoid mass action if we force a new search during a mass action confirmation
	}

	// A selection is posted by the browser and can be forged: keep only the
	// tokens of the visible entities, and of the caller unless admin (of the
	// user of the card in a user card).
	dol_include_once('/smartauth/class/smartauthusertokenadmin.class.php');
	$tokenAdmin = new SmartAuthUserTokenAdmin($db);
	if (!empty($toselect)) {
		if ($userid > 0) {
			$actionableTokens = ($permissiontodisable || $permissiontodelete) ? $tokenAdmin->filterActionable($toselect, getEntity('auth'), $userid, 'user') : array();
		} else {
			$actionableTokens = $tokenAdmin->filterActionable($toselect, getEntity('auth'), empty($user->admin) ? (int) $user->id : 0);
		}
		$toselect = array_keys($actionableTokens);
	}

	// Mass actions
	$objectclass = 'SmartAuth';
	$objectlabel = 'SmartAuth';
	$uploaddir = $conf->smartauth->dir_output;
	include DOL_DOCUMENT_ROOT . '/core/actions_massactions.inc.php';

	// You can add more action here
	// if ($action == 'xxx' && $permissiontoxxx) ...
	if ($massaction == 'disable' && !empty($actionableTokens) && $permissiontodisable) {
		smartauthRequireCsrfToken($massaction);
		// revoke() also revokes the token family, so the session cannot
		// come back through /refresh.
		$nbDisabledTokens = 0;
		foreach ($actionableTokens as $tokenToDisable => $tokenOwner) {
			if ($tokenAdmin->revoke((int) $tokenToDisable, (int) $tokenOwner) !== SmartAuthUserTokenAdmin::RES_OK) {
				dol_syslog("[SmartAuth] error on disable token id #" . $tokenToDisable, LOG_ERR);
			} else {
				$nbDisabledTokens++;
			}
		}
		setEventMessages($langs->trans('TokensMassRevoked', (string) $nbDisabledTokens), null, 'mesgs');
	}

	// Deletion confirmed in a user card (see the confirmation below).
	if ($userid > 0 && $action == 'deletetokens' && $confirm == 'yes' && $permissiontodelete && !empty($actionableTokens)) {
		smartauthRequireCsrfToken($action);
		$nbDeletedTokens = 0;
		foreach ($actionableTokens as $tokenToDelete => $tokenOwner) {
			if ($tokenAdmin->delete((int) $tokenToDelete, (int) $tokenOwner) === SmartAuthUserTokenAdmin::RES_OK) {
				$nbDeletedTokens++;
			}
		}
		setEventMessages($langs->trans('TokensMassDeleted', (string) $nbDeletedTokens), null, 'mesgs');
	}

	// Rename the device of a token, from the dialog opened by the pencil of
	// its row. The application of the token (llx_smartauth_devices) belongs
	// to a phone (llx_smartauth_user_devices) whose name it copies: the phone
	// is renamed, as from the devices sub-tab. An older application with no
	// phone has its own name only. The list is then shown again with the
	// filters, sort and page carried by the dialog.
	if ($action == 'confirm_renamedevice' && $confirm == 'yes') {
		smartauthRequireCsrfToken($action);
		$tokenId = (int) GETPOST('token_id', 'int');
		$deviceLabel = dol_trunc(trim((string) GETPOST('device_label', 'alphanohtml')), 255, 'right', 'UTF-8', 1);

		$sql = "SELECT t.fk_authid, t.auth_element, t.fk_device_id, d.fk_user_device FROM " . MAIN_DB_PREFIX . "smartauth_auth as t";
		$sql .= " INNER JOIN " . MAIN_DB_PREFIX . "smartauth_devices as d ON d.rowid = t.fk_device_id";
		$sql .= " WHERE t.rowid = " . $tokenId . " AND t.entity IN (" . getEntity('auth') . ")";
		$resql = $db->query($sql);
		$tokenToRename = $resql ? $db->fetch_object($resql) : null;
		$tokenOwnerId = $tokenToRename ? (int) $tokenToRename->fk_authid : 0;
		if (!$tokenToRename || $deviceLabel === ''
			|| !smartauthCanRenameTokenDevice($user, $tokenOwnerId, (string) $tokenToRename->auth_element, $userid, $permissiontodisable)) {
			dol_syslog('[SmartAuth] auth_list: rename refused on token #' . $tokenId . ' for user ' . ((int) $user->id), LOG_WARNING);
			setEventMessages($langs->trans("TokenNotFound"), null, 'errors');
		} elseif (!empty($tokenToRename->fk_user_device)) {
			$userDeviceRepo = new SmartAuthUserDevice($db);
			if ($userDeviceRepo->rename((int) $tokenToRename->fk_user_device, $tokenOwnerId, $deviceLabel, (int) $conf->entity)) {
				setEventMessages($langs->trans("DeviceRenamed"), null, 'mesgs');
			} else {
				setEventMessages($langs->trans("SmartAuthUserDeviceRenameRefused"), null, 'errors');
			}
		} elseif ($db->query("UPDATE " . MAIN_DB_PREFIX . "smartauth_devices SET label = '" . $db->escape($deviceLabel) . "' WHERE rowid = " . ((int) $tokenToRename->fk_device_id))) {
			setEventMessages($langs->trans("DeviceRenamed"), null, 'mesgs');
		} else {
			dol_syslog('[SmartAuth] auth_list: rename failed on token #' . $tokenId . ': ' . $db->lasterror(), LOG_ERR);
			setEventMessages($langs->trans("Error") . ' ' . $db->lasterror(), null, 'errors');
		}
	}
}



/*
 * View
 */

$form = new Form($db);

$now = dol_now();

$title = $langs->trans("SmartauthArea");
//$help_url = "EN:Module_Auth|FR:Module_Auth_FR|ES:Módulo_Auth";
$help_url = '';
$morejs = array();
$morecss = array();


// Build and execute select
// --------------------------------------------------------------------
$sql = 'SELECT ';
$sql .= $object->getFieldList('t');
// Name of the device of the token (the name of its phone when it belongs to
// one): the rendering of the list shows it after the opaque ref of the device
// ("SMAUTHD-0003").
$sql .= ', d.ref AS device_ref_db, COALESCE(ud.label, d.label) AS device_label_db, d.fk_user_creat AS device_owner_db';
// Add fields from extrafields
if (!empty($extrafields->attributes[$object->table_element]['label'])) {
	foreach ($extrafields->attributes[$object->table_element]['label'] as $key => $val) {
		$sql .= ($extrafields->attributes[$object->table_element]['type'][$key] != 'separate' ? ", ef." . $key . " as options_" . $key : '');
	}
}
// Add fields from hooks
$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldListSelect', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$sql .= $hookmanager->resPrint;
$sql = preg_replace('/,\s*$/', '', $sql);

$sqlfields = $sql; // $sql fields to remove for count total

$sql .= " FROM " . MAIN_DB_PREFIX . $object->table_element . " as t";
$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "smartauth_devices as d ON d.rowid = t.fk_device_id";
$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "smartauth_user_devices as ud ON ud.rowid = d.fk_user_device";
if (isset($extrafields->attributes[$object->table_element]['label']) && is_array($extrafields->attributes[$object->table_element]['label']) && count($extrafields->attributes[$object->table_element]['label'])) {
	$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . $object->table_element . "_extrafields as ef on (t.rowid = ef.fk_object)";
}
// Add table from hooks
$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldListFrom', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$sql .= $hookmanager->resPrint;
if ($object->ismultientitymanaged == 1) {
	$sql .= " WHERE t.entity IN (" . getEntity($object->element, (GETPOST('search_current_entity', 'int') ? 0 : 1)) . ")";
} else {
	// llx_smartauth_auth HAS an entity column, but SmartAuth::$ismultientitymanaged
	// is 0 (class/smartauth.class.php l.61), so the branch above never runs and
	// the list used to degrade to "WHERE 1 = 1" -- every tenant's tokens.
	// The owner filter below limits an ordinary user to their own rows, so the
	// leak was an ADMIN one: a tenant admin saw the token rows of every other
	// entity, salt column included. Scope explicitly rather than flip
	// $ismultientitymanaged, which would change fetch()/fetchAll() for the whole
	// API surface that uses this class.
	$sql .= " WHERE t.entity IN (" . getEntity('smartauth', 1) . ")";
}

if ($userid > 0) {
	// Sub-tab of a user card: the tokens of that user, whoever is browsing.
	$sql .= " AND t.fk_authid = " . $userid . " AND t.auth_element = 'user'";
} elseif (! $user->admin) {
	$sql .= " AND t.fk_authid=" . (int) $user->id;
}

foreach ($search as $key => $val) {
	if (array_key_exists($key, $object->fields)) {
		if ($key == 'status') {
			// "Expired" is not a stored status: see SmartAuth::sqlSearchStatus().
			$sql .= $object->sqlSearchStatus($search[$key]);
			continue;
		}
		if ($userid > 0 && strpos($object->fields[$key]['type'], 'integer:') === 0) {
			$sql .= smartauthUserTabSqlFilterOnLinkedField($key, (string) $search[$key]);
			continue;
		}
		$mode_search = (($object->isInt($object->fields[$key]) || $object->isFloat($object->fields[$key])) ? 1 : 0);
		if ((strpos($object->fields[$key]['type'], 'integer:') === 0) || (strpos($object->fields[$key]['type'], 'sellist:') === 0) || !empty($object->fields[$key]['arrayofkeyval'])) {
			if ($search[$key] == '-1' || ($search[$key] === '0' && (empty($object->fields[$key]['arrayofkeyval']) || !array_key_exists('0', $object->fields[$key]['arrayofkeyval'])))) {
				$search[$key] = '';
			}
			$mode_search = 2;
		}
		if ($search[$key] != '') {
			$sql .= natural_search("t." . $db->escape($key), $search[$key], (($key == 'status') ? 2 : $mode_search));
		}
	} else {
		if (preg_match('/(_dtstart|_dtend)$/', $key) && $search[$key] != '') {
			$columnName = preg_replace('/(_dtstart|_dtend)$/', '', $key);
			if (preg_match('/^(date|timestamp|datetime)/', $object->fields[$columnName]['type'])) {
				if (preg_match('/_dtstart$/', $key)) {
					$sql .= " AND t." . $db->escape($columnName) . " >= '" . $db->idate($search[$key]) . "'";
				}
				if (preg_match('/_dtend$/', $key)) {
					$sql .= " AND t." . $db->escape($columnName) . " <= '" . $db->idate($search[$key]) . "'";
				}
			}
		}
	}
}
if ($search_all && !empty($fieldstosearchall)) {
	$sql .= natural_search(array_keys($fieldstosearchall), $search_all);
}
//$sql.= dolSqlDateFilter("t.field", $search_xxxday, $search_xxxmonth, $search_xxxyear);
// Add where from extra fields
include DOL_DOCUMENT_ROOT . '/core/tpl/extrafields_list_search_sql.tpl.php';
// Add where from hooks
$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldListWhere', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$sql .= $hookmanager->resPrint;

/* If a group by is required
$sql .= " GROUP BY ";
foreach($object->fields as $key => $val) {
	$sql .= "t.".$db->escape($key).", ";
}
// Add fields from extrafields
if (!empty($extrafields->attributes[$object->table_element]['label'])) {
	foreach ($extrafields->attributes[$object->table_element]['label'] as $key => $val) {
		$sql .= ($extrafields->attributes[$object->table_element]['type'][$key] != 'separate' ? "ef.".$key.', ' : '');
	}
}
// Add groupby from hooks
$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldListGroupBy', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$sql .= $hookmanager->resPrint;
$sql = preg_replace('/,\s*$/', '', $sql);
*/

// Add HAVING from hooks
/*
$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldListHaving', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$sql .= empty($hookmanager->resPrint) ? "" : " HAVING 1=1 ".$hookmanager->resPrint;
*/

// Count total nb of records
$nbtotalofrecords = '';
if (!getDolGlobalInt('MAIN_DISABLE_FULL_SCANLIST')) {
	/* The fast and low memory method to get and count full list converts the sql into a sql count */
	$sqlforcount = preg_replace('/^' . preg_quote($sqlfields, '/') . '/', 'SELECT COUNT(*) as nbtotalofrecords', $sql);
	$sqlforcount = preg_replace('/GROUP BY .*$/', '', $sqlforcount);

	$resql = $db->query($sqlforcount);
	if ($resql) {
		$objforcount = $db->fetch_object($resql);
		$nbtotalofrecords = $objforcount->nbtotalofrecords;
	} else {
		dol_print_error($db);
	}

	if (($page * $limit) > $nbtotalofrecords) {	// if total resultset is smaller than the paging size (filtering), goto and load page 0
		$page = 0;
		$offset = 0;
	}
	$db->free($resql);
}

// Complete request and execute it with limit
$sql .= $db->order($sortfield, $sortorder);
if ($limit) {
	$sql .= $db->plimit($limit + 1, $offset);
}
// print $sql;

$resql = $db->query($sql);
if (!$resql) {
	dol_print_error($db);
	exit;
}

$num = $db->num_rows($resql);


// Direct jump if only one record found
if ($num == 1 && getDolGlobalInt('MAIN_SEARCH_DIRECT_OPEN_IF_ONLY_ONE') && $search_all && !$page) {
	$obj = $db->fetch_object($resql);
	$id = $obj->rowid;
	header("Location: " . dol_buildpath('/smartauth/auth_card.php', 1) . '?id=' . ((int) $id));
	exit;
}


// Output page
// --------------------------------------------------------------------

if ($userid > 0) {
	$title = $langs->trans("SmartAuthUserTabTokens");
}

llxHeader('', $title, $help_url, '', 0, 0, $morejs, $morecss, '', 'bodyforlist mod-smartauth page-auth_list');	// Can use also classforhorizontalscrolloftabs instead of bodyforlist for no horizontal scroll

if ($userid > 0) {
	smartauthPrintUserTabHead($user, $cardUser, 'tokens', 'userid');
}

// Example : Adding jquery code
// print '<script type="text/javascript">
// jQuery(document).ready(function() {
// 	function init_myfunc()
// 	{
// 		jQuery("#myid").removeAttr(\'disabled\');
// 		jQuery("#myid").attr(\'disabled\',\'disabled\');
// 	}
// 	init_myfunc();
// 	jQuery("#mybutton").click(function() {
// 		init_myfunc();
// 	});
// });
// </script>';

$arrayofselected = is_array($toselect) ? $toselect : array();

$param = '';
if ($userid > 0) {
	$param .= '&userid=' . $userid;
}
if (!empty($mode)) {
	$param .= '&mode=' . urlencode($mode);
}
if (!empty($contextpage) && $contextpage != $_SERVER["PHP_SELF"]) {
	$param .= '&contextpage=' . urlencode($contextpage);
}
if ($limit > 0 && $limit != $conf->liste_limit) {
	$param .= '&limit=' . ((int) $limit);
}
if ($optioncss != '') {
	$param .= '&optioncss=' . urlencode($optioncss);
}
foreach ($search as $key => $val) {
	if (is_array($search[$key])) {
		foreach ($search[$key] as $skey) {
			if ($skey != '') {
				$param .= '&search_' . $key . '[]=' . urlencode($skey);
			}
		}
	} elseif (preg_match('/(_dtstart|_dtend)$/', $key) && !empty($val)) {
		$param .= '&search_' . $key . 'month=' . ((int) GETPOST('search_' . $key . 'month', 'int'));
		$param .= '&search_' . $key . 'day=' . ((int) GETPOST('search_' . $key . 'day', 'int'));
		$param .= '&search_' . $key . 'year=' . ((int) GETPOST('search_' . $key . 'year', 'int'));
	} elseif ($search[$key] != '') {
		$param .= '&search_' . $key . '=' . urlencode($search[$key]);
	}
}
// Add $param from extra fields
include DOL_DOCUMENT_ROOT . '/core/tpl/extrafields_list_search_param.tpl.php';
// Add $param from hooks
$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldListSearchParam', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$param .= $hookmanager->resPrint;

// Rename dialog of the device of a token, opened by the pencil of its row.
if ($action == 'editdevicelabel') {
	$tokenId = (int) GETPOST('token_id', 'int');
	$sqlTokenToRename = "SELECT t.fk_authid, t.auth_element, d.label, ud.label as phone_label FROM " . MAIN_DB_PREFIX . "smartauth_auth as t";
	$sqlTokenToRename .= " INNER JOIN " . MAIN_DB_PREFIX . "smartauth_devices as d ON d.rowid = t.fk_device_id";
	$sqlTokenToRename .= " LEFT JOIN " . MAIN_DB_PREFIX . "smartauth_user_devices as ud ON ud.rowid = d.fk_user_device";
	$sqlTokenToRename .= " WHERE t.rowid = " . $tokenId . " AND t.entity IN (" . getEntity('auth') . ")";
	$resqlTokenToRename = $db->query($sqlTokenToRename);
	$tokenToRename = $resqlTokenToRename ? $db->fetch_object($resqlTokenToRename) : null;
	if ($tokenToRename && smartauthCanRenameTokenDevice($user, (int) $tokenToRename->fk_authid, (string) $tokenToRename->auth_element, $userid, $permissiontodisable)) {
		$formquestion = array(
			array('type' => 'text', 'name' => 'device_label', 'label' => $langs->trans('SmartAuthUserDeviceLabel'), 'value' => dol_escape_htmltag((string) ($tokenToRename->phone_label ?? $tokenToRename->label)), 'values' => array(), 'default' => '', 'size' => '', 'morecss' => 'minwidth200', 'moreattr' => '', 'style' => ''),
		);
		print $form->formconfirm($_SERVER["PHP_SELF"] . '?token_id=' . $tokenId . $param . '&sortfield=' . urlencode($sortfield) . '&sortorder=' . urlencode($sortorder) . '&page=' . ((int) $page), $langs->trans('RenameDevice'), '', 'confirm_renamedevice', $formquestion, '', 1);
	}
}

// List of mass actions available
$arrayofmassactions = array(
	//'validate'=>img_picto('', 'check', 'class="pictofixedwidth"').$langs->trans("Validate"),
	//'generate_doc'=>img_picto('', 'pdf', 'class="pictofixedwidth"').$langs->trans("ReGeneratePDF"),
	//'builddoc'=>img_picto('', 'pdf', 'class="pictofixedwidth"').$langs->trans("PDFMerge"),
	//'presend'=>img_picto('', 'email', 'class="pictofixedwidth"').$langs->trans("SendByMail"),
);
if (!empty($permissiontodisable)) {
	$arrayofmassactions['disable'] = img_picto('', 'sign-out', 'class="pictofixedwidth"') . $langs->trans("Disable");
}
if (!empty($permissiontodelete)) {
	$arrayofmassactions['predelete'] = img_picto('', 'delete', 'class="pictofixedwidth"') . $langs->trans("Delete");
}
if (GETPOST('nomassaction', 'int') || in_array($massaction, array('presend', 'predelete'))) {
	$arrayofmassactions = array();
}
$massactionbutton = $form->selectMassAction('', $arrayofmassactions);

print '<form method="POST" id="searchFormList" action="' . $_SERVER["PHP_SELF"] . ($userid > 0 ? '?userid=' . $userid : '') . '">' . "\n";
if ($optioncss != '') {
	print '<input type="hidden" name="optioncss" value="' . $optioncss . '">';
}
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="formfilteraction" id="formfilteraction" value="list">';
print '<input type="hidden" name="action" value="list">';
print '<input type="hidden" name="sortfield" value="' . $sortfield . '">';
print '<input type="hidden" name="sortorder" value="' . $sortorder . '">';
print '<input type="hidden" name="page" value="' . $page . '">';
print '<input type="hidden" name="contextpage" value="' . $contextpage . '">';
print '<input type="hidden" name="page_y" value="">';
print '<input type="hidden" name="mode" value="' . $mode . '">';
if ($userid > 0) {
	print '<input type="hidden" name="userid" value="' . $userid . '">';
}


$newcardbutton = '';
// $newcardbutton .= dolGetButtonTitle($langs->trans('ViewList'), '', 'fa fa-bars imgforviewmode', $_SERVER["PHP_SELF"].'?mode=common'.preg_replace('/(&|\?)*mode=[^&]+/', '', $param), '', ((empty($mode) || $mode == 'common') ? 2 : 1), array('morecss'=>'reposition'));
// $newcardbutton .= dolGetButtonTitle($langs->trans('ViewKanban'), '', 'fa fa-th-list imgforviewmode', $_SERVER["PHP_SELF"].'?mode=kanban'.preg_replace('/(&|\?)*mode=[^&]+/', '', $param), '', ($mode == 'kanban' ? 2 : 1), array('morecss'=>'reposition'));
// $newcardbutton .= dolGetButtonTitleSeparator();
// $newcardbutton .= dolGetButtonTitle($langs->trans('New'), '', 'fa fa-plus-circle', dol_buildpath('/smartauth/auth_card.php', 1).'?action=create&backtopage='.urlencode($_SERVER['PHP_SELF']), '', $permissiontoadd);

print_barre_liste($title, $page, $_SERVER["PHP_SELF"], $param, $sortfield, $sortorder, $massactionbutton, $num, $nbtotalofrecords, 'object_' . $object->picto, 0, $newcardbutton, '', $limit, 0, 0, 1);

// Add code for pre mass action (confirmation or email presend form)
$topicmail = "SendAuthRef";
$modelmail = "auth";
$objecttmp = new SmartAuth($db);
$trackid = 'xxxx' . $object->id;
if ($userid > 0) {
	// Confirmation of the deletion, as massactions_pre.tpl.php asks it but for
	// the action "deletetokens": restrictedArea(), which checks the access to
	// the user card, reads "delete" as the deletion of that user and requires
	// the right to delete users.
	if ($massaction == 'predelete') {
		print $form->formconfirm($_SERVER["PHP_SELF"] . '?userid=' . $userid, $langs->trans("ConfirmMassDeletion"), $langs->trans("ConfirmMassDeletionQuestion", count($toselect)), "deletetokens", '', '', 0, 200, 500, 1);
	}
} else {
	include DOL_DOCUMENT_ROOT . '/core/tpl/massactions_pre.tpl.php';
}

if ($search_all) {
	$setupstring = '';
	foreach ($fieldstosearchall as $key => $val) {
		$fieldstosearchall[$key] = $langs->trans($val);
		$setupstring .= $key . "=" . $val . ";";
	}
	print '<!-- Search done like if MYOBJECT_QUICKSEARCH_ON_FIELDS = ' . $setupstring . ' -->' . "\n";
	print '<div class="divsearchfieldfilter">' . $langs->trans("FilterOnInto", $search_all) . join(', ', $fieldstosearchall) . '</div>' . "\n";
}

$moreforfilter = '';

$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldPreListTitle', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
if (empty($reshook)) {
	$moreforfilter .= $hookmanager->resPrint;
} else {
	$moreforfilter = $hookmanager->resPrint;
}

if (!empty($moreforfilter)) {
	print '<div class="liste_titre liste_titre_bydiv centpercent">';
	print $moreforfilter;
	$parameters = array();
	$reshook = $hookmanager->executeHooks('printFieldPreListTitle', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
	print $hookmanager->resPrint;
	print '</div>';
}

$varpage = empty($contextpage) ? $_SERVER["PHP_SELF"] : $contextpage;
$selectedfields = ($mode != 'kanban' ? $form->multiSelectArrayWithCheckbox('selectedfields', $arrayfields, $varpage, getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN', '')) : ''); // This also change content of $arrayfields
$selectedfields .= (count($arrayofmassactions) ? $form->showCheckAddButtons('checkforselect', 1) : '');

print '<div class="div-table-responsive">'; // You can use div-table-responsive-no-min if you dont need reserved height for your table
print '<table class="tagtable nobottomiftotal liste' . ($moreforfilter ? " listwithfilterbefore" : "") . '">' . "\n";

// Fields title search
// --------------------------------------------------------------------
print '<tr class="liste_titre_filter">';
// Action column
if (getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
	print '<td class="liste_titre center maxwidthsearch">';
	$searchpicto = $form->showFilterButtons('left');
	print $searchpicto;
	print '</td>';
}
foreach ($object->fields as $key => $val) {
	$searchkey = empty($search[$key]) ? '' : $search[$key];
	$cssforfield = (empty($val['csslist']) ? (empty($val['css']) ? '' : $val['css']) : $val['csslist']);
	if ($key == 'status') {
		$cssforfield .= ($cssforfield ? ' ' : '') . 'center';
	} elseif (in_array($val['type'], array('date', 'datetime', 'timestamp'))) {
		$cssforfield .= ($cssforfield ? ' ' : '') . 'center';
	} elseif (in_array($val['type'], array('timestamp'))) {
		$cssforfield .= ($cssforfield ? ' ' : '') . 'nowrap';
	} elseif (in_array($val['type'], array('double(24,8)', 'double(6,3)', 'integer', 'real', 'price')) && !in_array($key, array('id', 'rowid', 'ref', 'status')) && $val['label'] != 'TechnicalID' && empty($val['arrayofkeyval'])) {
		$cssforfield .= ($cssforfield ? ' ' : '') . 'right';
	}
	if (!empty($arrayfields['t.' . $key]['checked'])) {
		print '<td class="liste_titre' . ($cssforfield ? ' ' . $cssforfield : '') . ($key == 'status' ? ' parentonrightofpage' : '') . '">';
		if (!empty($val['arrayofkeyval']) && is_array($val['arrayofkeyval'])) {
			$searchoptions = ($key == 'status' ? $object->searchStatusOptions() : $val['arrayofkeyval']);
			print $form->selectarray('search_' . $key, $searchoptions, (isset($search[$key]) ? $search[$key] : ''), $val['notnull'], 0, 0, '', 1, 0, 0, '', 'maxwidth100' . ($key == 'status' ? ' search_status width100 onrightofpage' : ''), 1);
		} elseif ($userid > 0 && strpos($val['type'], 'integer:') === 0) {
			print smartauthUserTabSearchInputOnLinkedField($key, (isset($search[$key]) ? $search[$key] : ''));
		} elseif ((strpos($val['type'], 'integer:') === 0) || (strpos($val['type'], 'sellist:') === 0)) {
			print smartauthShowSearchInputField($form, $object, $val, $key, (isset($search[$key]) ? $search[$key] : ''), $cssforfield . ' maxwidth250');
		} elseif (preg_match('/^(date|timestamp|datetime)/', $val['type'])) {
			print '<div class="nowrap">';
			print $form->selectDate($search[$key . '_dtstart'] ? $search[$key . '_dtstart'] : '', "search_" . $key . "_dtstart", 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('From'));
			print '</div>';
			print '<div class="nowrap">';
			print $form->selectDate($search[$key . '_dtend'] ? $search[$key . '_dtend'] : '', "search_" . $key . "_dtend", 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('to'));
			print '</div>';
		} elseif ($key == 'lang') {
			require_once DOL_DOCUMENT_ROOT . '/core/class/html.formadmin.class.php';
			$formadmin = new FormAdmin($db);
			print $formadmin->select_language($search[$key], 'search_lang', 0, array(), 1, 0, 0, 'minwidth150 maxwidth200', 2);
		} else {
			print '<input type="text" class="flat maxwidth75" name="search_' . $key . '" value="' . dol_escape_htmltag(isset($search[$key]) ? $search[$key] : '') . '">';
		}
		print '</td>';
	}
}
// Extra fields
include DOL_DOCUMENT_ROOT . '/core/tpl/extrafields_list_search_input.tpl.php';

// Fields from hook
$parameters = array('arrayfields' => $arrayfields);
$reshook = $hookmanager->executeHooks('printFieldListOption', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
print $hookmanager->resPrint;
/*if (!empty($arrayfields['anotherfield']['checked'])) {
	print '<td class="liste_titre"></td>';
}*/
// Action column
if (!getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
	print '<td class="liste_titre center maxwidthsearch">';
	$searchpicto = $form->showFilterButtons();
	print $searchpicto;
	print '</td>';
}
print '</tr>' . "\n";

$totalarray = array();
$totalarray['nbfield'] = 0;

// Fields title label
// --------------------------------------------------------------------
print '<tr class="liste_titre">';
// Action column
if (getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
	print getTitleFieldOfList($selectedfields, 0, $_SERVER["PHP_SELF"], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ') . "\n";
	$totalarray['nbfield']++;
}
foreach ($object->fields as $key => $val) {
	$cssforfield = (empty($val['csslist']) ? (empty($val['css']) ? '' : $val['css']) : $val['csslist']);
	if ($key == 'status') {
		$cssforfield .= ($cssforfield ? ' ' : '') . 'center';
	} elseif (in_array($val['type'], array('date', 'datetime', 'timestamp'))) {
		$cssforfield .= ($cssforfield ? ' ' : '') . 'center';
	} elseif (in_array($val['type'], array('timestamp'))) {
		$cssforfield .= ($cssforfield ? ' ' : '') . 'nowrap';
	} elseif (in_array($val['type'], array('double(24,8)', 'double(6,3)', 'integer', 'real', 'price')) && !in_array($key, array('id', 'rowid', 'ref', 'status')) && $val['label'] != 'TechnicalID' && empty($val['arrayofkeyval'])) {
		$cssforfield .= ($cssforfield ? ' ' : '') . 'right';
	}
	$cssforfield = preg_replace('/small\s*/', '', $cssforfield);	// the 'small' css must not be used for the title label
	if (!empty($arrayfields['t.' . $key]['checked'])) {
		print getTitleFieldOfList($arrayfields['t.' . $key]['label'], 0, $_SERVER['PHP_SELF'], 't.' . $key, '', $param, ($cssforfield ? 'class="' . $cssforfield . '"' : ''), $sortfield, $sortorder, ($cssforfield ? $cssforfield . ' ' : ''), 0, (empty($val['helplist']) ? '' : $val['helplist'])) . "\n";
		$totalarray['nbfield']++;
	}
}
// Extra fields
include DOL_DOCUMENT_ROOT . '/core/tpl/extrafields_list_search_title.tpl.php';
// Hook fields
$parameters = array('arrayfields' => $arrayfields, 'param' => $param, 'sortfield' => $sortfield, 'sortorder' => $sortorder, 'totalarray' => &$totalarray);
$reshook = $hookmanager->executeHooks('printFieldListTitle', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
print $hookmanager->resPrint;
// Action column
if (!getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
	print getTitleFieldOfList($selectedfields, 0, $_SERVER["PHP_SELF"], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ') . "\n";
	$totalarray['nbfield']++;
}
print '</tr>' . "\n";

// Detect if we need a fetch on each output line
$needToFetchEachLine = 0;
if (isset($extrafields->attributes[$object->table_element]['computed']) && is_array($extrafields->attributes[$object->table_element]['computed']) && count($extrafields->attributes[$object->table_element]['computed']) > 0) {
	foreach ($extrafields->attributes[$object->table_element]['computed'] as $key => $val) {
		if (!is_null($val) && preg_match('/\$object/', $val)) {
			$needToFetchEachLine++; // There is at least one compute field that use $object
		}
	}
}


// Loop on record
// --------------------------------------------------------------------
$deviceStatic = new SmartAuthDevices($db);
$i = 0;
$savnbfield = $totalarray['nbfield'];
$totalarray = array();
$totalarray['nbfield'] = 0;
$imaxinloop = ($limit ? min($num, $limit) : $num);
while ($i < $imaxinloop) {
	$obj = $db->fetch_object($resql);
	if (empty($obj)) {
		break; // Should not happen
	}

	// Store properties in $object
	$object->setVarsFromFetchObj($obj);

	// Rename the device of the token, and see its history (the API connections made with it)
	$rowActions = '';
	$rowTokenId = (int) $obj->rowid;
	$rowOwnerId = (int) $obj->fk_authid;
	$rowAuthElement = (string) $obj->auth_element;
	if (!empty($obj->fk_device_id) && smartauthCanRenameTokenDevice($user, $rowOwnerId, $rowAuthElement, $userid, $permissiontodisable)) {
		$rowActions .= '<a class="editfielda marginrightonly" href="' . $_SERVER["PHP_SELF"] . '?action=editdevicelabel&token_id=' . $rowTokenId . $param . '&sortfield=' . urlencode($sortfield) . '&sortorder=' . urlencode($sortorder) . '&page=' . ((int) $page) . '&token=' . newToken() . '">' . img_edit($langs->transnoentitiesnoconv('RenameDevice')) . '</a>';
	}
	$rowActions .= '<a class="marginrightonly" href="' . dol_buildpath('/smartauth/logs_list.php', 1) . '?search_fk_key=' . $rowTokenId . ($userid > 0 ? '&userid=' . $userid : '') . '">' . img_picto($langs->trans('ViewHistory'), 'fa-history') . '</a>';

	//erics
	// $object->appuid = $object->getModuleName($object->appuid);

	/*
	$object->thirdparty = null;
	if ($obj->fk_soc > 0) {
		if (!empty($conf->cache['thirdparty'][$obj->fk_soc])) {
			$companyobj = $conf->cache['thirdparty'][$obj->fk_soc];
		} else {
			$companyobj = new Societe($db);
			$companyobj->fetch($obj->fk_soc);
			$conf->cache['thirdparty'][$obj->fk_soc] = $companyobj;
		}

		$object->thirdparty = $companyobj;
	}*/

	// Show line of result
	$j = 0;
	print '<tr data-rowid="' . $object->id . '" class="oddeven">';

	// Action column
	if (getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
		print '<td class="nowrap center">';
		print $rowActions;
		if ($massactionbutton || $massaction) { // If we are in select mode (massactionbutton defined) or if we have already selected and sent an action ($massaction) defined
			$selected = 0;
			if (in_array($object->id, $arrayofselected)) {
				$selected = 1;
			}
			print '<input id="cb' . $object->id . '" class="flat checkforselect" type="checkbox" name="toselect[]" value="' . $object->id . '"' . ($selected ? ' checked="checked"' : '') . '>';
		}
		print '</td>';
		if (!$i) {
			$totalarray['nbfield']++;
		}
	}
	foreach ($object->fields as $key => $val) {
		$cssforfield = (empty($val['csslist']) ? (empty($val['css']) ? '' : $val['css']) : $val['csslist']);
		if (in_array($val['type'], array('date', 'datetime', 'timestamp'))) {
			$cssforfield .= ($cssforfield ? ' ' : '') . 'center';
		} elseif ($key == 'status') {
			$cssforfield .= ($cssforfield ? ' ' : '') . 'center';
		}

		if (in_array($val['type'], array('timestamp'))) {
			$cssforfield .= ($cssforfield ? ' ' : '') . 'nowraponall';
		} elseif ($key == 'ref') {
			$cssforfield .= ($cssforfield ? ' ' : '') . 'nowraponall';
		}

		if (in_array($val['type'], array('double(24,8)', 'double(6,3)', 'integer', 'real', 'price')) && !in_array($key, array('id', 'rowid', 'ref', 'status')) && empty($val['arrayofkeyval'])) {
			$cssforfield .= ($cssforfield ? ' ' : '') . 'right';
		}
		//if (in_array($key, array('fk_soc', 'fk_user', 'fk_warehouse'))) $cssforfield = 'tdoverflowmax100';

		if ($key == 'fk_authid') {
			$userOrSoc = "";
			if ($obj->auth_element == 'user') {
				$localuser = new User($db);
				$res = $localuser->fetch($obj->fk_authid);
				if ($res > 0) {
					$userOrSoc = $localuser->getNomUrl(1);
				} else {
					// Owner gone: the cell stays, empty, or the row shifts left.
					dol_syslog('[SmartAuth] auth_list: token '.((int) $obj->rowid).' points to missing user '.((int) $obj->fk_authid), LOG_WARNING);
				}
			} elseif ($obj->auth_element == 'societe_account') {
				$authSoc = new Societe($db);
				$res = $authSoc->fetch($obj->fk_authid);
				if ($res > 0) {
					$userOrSoc = $authSoc->getNomUrl(1);
				} else {
					dol_syslog('[SmartAuth] auth_list: token '.((int) $obj->rowid).' points to missing thirdparty '.((int) $obj->fk_authid), LOG_WARNING);
				}
			}
			$object->$key = $userOrSoc;
		}

		if (!empty($arrayfields['t.' . $key]['checked'])) {
			print '<td' . ($cssforfield ? ' class="' . $cssforfield . (preg_match('/tdoverflow/', $cssforfield) ? ' classfortooltip' : '') . '"' : '');
			if (preg_match('/tdoverflow/', $cssforfield) && !is_numeric($object->$key)) {
				print ' title="' . dol_escape_htmltag($object->$key) . '"';
			}
			print '>';
			if ($key == 'status') {
				print $object->getLibStatut(5);
			} elseif ($key == 'fk_device_id') {
				// The device, then its label: its ref alone ("SMAUTHD-0003")
				// does not tell which device it is.
				if ((int) $obj->fk_device_id > 0) {
					$deviceStatic->id = (int) $obj->fk_device_id;
					$deviceStatic->ref = (string) $obj->device_ref_db;
					$deviceStatic->label = (string) $obj->device_label_db;
					$canOpenDevice = $permissiontoread && (!empty($user->admin) || (int) $obj->device_owner_db === (int) $user->id);
					print $deviceStatic->getNomUrl(1, $canOpenDevice ? '' : 'nolink');
					if ($deviceStatic->label !== '') {
						print ' - ' . dol_escape_htmltag($deviceStatic->label);
					}
				}
			} elseif ($key == 'rowid') {
				print $object->showOutputField($val, $key, $object->id, '');
			} else {
				print $object->showOutputField($val, $key, $object->$key, '');
			}
			print '</td>';
			if (!$i) {
				$totalarray['nbfield']++;
			}
			if (!empty($val['isameasure']) && $val['isameasure'] == 1) {
				if (!$i) {
					$totalarray['pos'][$totalarray['nbfield']] = 't.' . $key;
				}
				if (!isset($totalarray['val'])) {
					$totalarray['val'] = array();
				}
				if (!isset($totalarray['val']['t.' . $key])) {
					$totalarray['val']['t.' . $key] = 0;
				}
				$totalarray['val']['t.' . $key] += $object->$key;
			}
		}
	}
	// Extra fields
	include DOL_DOCUMENT_ROOT . '/core/tpl/extrafields_list_print_fields.tpl.php';
	// Fields from hook
	$parameters = array('arrayfields' => $arrayfields, 'object' => $object, 'obj' => $obj, 'i' => $i, 'totalarray' => &$totalarray);
	$reshook = $hookmanager->executeHooks('printFieldListValue', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
	print $hookmanager->resPrint;

	/*if (!empty($arrayfields['anotherfield']['checked'])) {
			print '<td class="right">'.$obj->anotherfield.'</td>';
		}*/

	// Action column
	if (!getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
		print '<td class="nowrap center">';
		print $rowActions;
		if ($massactionbutton || $massaction) { // If we are in select mode (massactionbutton defined) or if we have already selected and sent an action ($massaction) defined
			$selected = 0;
			if (in_array($object->id, $arrayofselected)) {
				$selected = 1;
			}
			print '<input id="cb' . $object->id . '" class="flat checkforselect" type="checkbox" name="toselect[]" value="' . $object->id . '"' . ($selected ? ' checked="checked"' : '') . '>';
		}
		print '</td>';
		if (!$i) {
			$totalarray['nbfield']++;
		}
	}

	print '</tr>' . "\n";

	$i++;
}

// Show total line
include DOL_DOCUMENT_ROOT . '/core/tpl/list_print_total.tpl.php';

// If no record found
if ($num == 0) {
	$colspan = 1;
	foreach ($arrayfields as $key => $val) {
		if (!empty($val['checked'])) {
			$colspan++;
		}
	}
	print '<tr><td colspan="' . $colspan . '"><span class="opacitymedium">' . $langs->trans("NoRecordFound") . '</span></td></tr>';
}


$db->free($resql);

$parameters = array('arrayfields' => $arrayfields, 'sql' => $sql);
$reshook = $hookmanager->executeHooks('printFieldListFooter', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
print $hookmanager->resPrint;

print '</table>' . "\n";
print '</div>' . "\n";

print '</form>' . "\n";

if (in_array('builddoc', array_keys($arrayofmassactions)) && ($nbtotalofrecords === '' || $nbtotalofrecords)) {
	$hidegeneratedfilelistifempty = 1;
	if ($massaction == 'builddoc' || $action == 'remove_file' || $show_files) {
		$hidegeneratedfilelistifempty = 0;
	}

	require_once DOL_DOCUMENT_ROOT . '/core/class/html.formfile.class.php';
	$formfile = new FormFile($db);

	// Show list of available documents
	$urlsource = $_SERVER['PHP_SELF'] . '?sortfield=' . $sortfield . '&sortorder=' . $sortorder;
	$urlsource .= str_replace('&amp;', '&', $param);

	$filedir = $diroutputmassaction;
	$genallowed = $permissiontoread;
	$delallowed = $permissiontoadd;

	print $formfile->showdocuments('massfilesarea_' . $object->module, '', $filedir, $urlsource, 0, $delallowed, '', 1, 1, 0, 48, 1, $param, $title, '', '', '', null, $hidegeneratedfilelistifempty);
}

if ($userid > 0) {
	print dol_get_fiche_end();
}

// End of page
llxFooter();
$db->close();
