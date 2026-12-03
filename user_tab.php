<?php
/* Copyright (C) 2002-2007 Rodolphe Quiedeville <rodolphe@quiedeville.org>
 * Copyright (C) 2004-2017 Laurent Destailleur  <eldy@users.sourceforge.net>
 * Copyright (C) 2005-2015 Regis Houssin        <regis.houssin@inodbox.com>
 * Copyright (C) 2010      Juanjo Menent        <jmenent@2byte.es>
 * Copyright (C) 2013      Cédric Salvador      <csalvador@gpcsolutions.fr>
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
 *  \file       smartauth/user_tab.php
 *  \brief      Tab for user's smartAuth details
 *  \ingroup    user
 */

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
/**
 * The main.inc.php has been included so the following variable are now defined:
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */

require_once DOL_DOCUMENT_ROOT . '/core/lib/usergroups.lib.php';

// load module libraries
dol_include_once('/smartauth/class/smartauthqrpairing.class.php');
dol_include_once('/smartauth/class/smartauthuserdevice.class.php');
dol_include_once('/smartauth/class/smartauthdevices.class.php');
dol_include_once('/smartauth/api/RouteController.php');
dol_include_once('/smartauth/api/ModulePathHelper.php');
dol_include_once('/smartauth/lib/smartauth.lib.php');
dol_include_once('/smartauth/lib/smartauth_user.lib.php');

// Load translation files required by page
$langs->loadLangs(array('users', 'other', 'smartauth@smartauth'));

$action     = GETPOST('action', 'aZ09');
$massaction = GETPOST('massaction', 'alpha'); // The bulk action (combo box choice into lists)
$confirm    = GETPOST('confirm', 'alpha'); // Result of a confirmation
$toselect   = GETPOST('toselect', 'array'); // Array of ids of elements selected into a list
$contextpage = GETPOST('contextpage', 'aZ') ? GETPOST('contextpage', 'aZ') : 'smartauthuserdevices'; // To manage different context of search
$optioncss  = GETPOST('optioncss', 'aZ'); // Option for the css output (always '' except when 'print')
$id = (int) ((GETPOST('userid', 'int') ? GETPOST('userid', 'int') : GETPOST('id', 'int')));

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

// Definition of array of fields for columns of the list of the devices
$arrayfields = array(
	'ud.label' => array('label' => 'SmartAuthUserDeviceLabel', 'checked' => '1', 'position' => 10),
	'session_count' => array('label' => 'SmartAuthUserDeviceSessions', 'checked' => '1', 'position' => 20),
	'ud.install_mode' => array('label' => 'SmartAuthUserDeviceInstalled', 'checked' => '1', 'position' => 30),
	'ud.date_lastseen' => array('label' => 'SmartAuthUserDeviceLastSeen', 'checked' => '1', 'position' => 40),
	'ud.date_creation' => array('label' => 'DateCreation', 'checked' => '0', 'position' => 500),
);

// Default sort order (if not yet defined by previous GETPOST)
if (!array_key_exists($sortfield, $arrayfields)) {
	$sortfield = 'ud.date_lastseen';
}
if (empty($sortorder)) {
	$sortorder = 'DESC';
}

// Initialize array of search criterias
$search_label = GETPOST('search_label', 'alpha');
$search_install_mode = GETPOST('search_install_mode', 'aZ09');
if (!in_array($search_install_mode, array(SmartAuthUserDevice::INSTALL_STANDALONE, SmartAuthUserDevice::INSTALL_BROWSER, 'unknown'), true)) {
	$search_install_mode = '';
}
$search_date_lastseen_dtstart = dol_mktime(0, 0, 0, (int) GETPOST('search_date_lastseen_dtstartmonth', 'int'), (int) GETPOST('search_date_lastseen_dtstartday', 'int'), (int) GETPOST('search_date_lastseen_dtstartyear', 'int'));
$search_date_lastseen_dtend = dol_mktime(23, 59, 59, (int) GETPOST('search_date_lastseen_dtendmonth', 'int'), (int) GETPOST('search_date_lastseen_dtendday', 'int'), (int) GETPOST('search_date_lastseen_dtendyear', 'int'));
$search_date_creation_dtstart = dol_mktime(0, 0, 0, (int) GETPOST('search_date_creation_dtstartmonth', 'int'), (int) GETPOST('search_date_creation_dtstartday', 'int'), (int) GETPOST('search_date_creation_dtstartyear', 'int'));
$search_date_creation_dtend = dol_mktime(23, 59, 59, (int) GETPOST('search_date_creation_dtendmonth', 'int'), (int) GETPOST('search_date_creation_dtendday', 'int'), (int) GETPOST('search_date_creation_dtendyear', 'int'));

// Security check: the rules of the user card
if (!isModEnabled('smartauth')) {
	accessforbidden('Module smartauth not enabled');
}
// Renaming a device follows the rules of the card, as everywhere in the
// SmartAuth tab; revoking or deleting it stays with its owner.
$canEditCard = smartauthUserTabCheckAccess($user, $id);

// QR pairing: a user pairs his own devices; an admin equipping technicians who
// have neither password nor e-mail may also pair a device for the user of this
// card, when SmartAuthQrPairing::canPairForOtherUser() allows it (feature
// enabled, "pairforothers" and password permissions, admin targets for admins
// only). The pairing is made in the name of the displayed user ($id) and
// records who generated it; the user's other devices are then told about it
// (account/device-notices).
$qrIsForOtherUser = ((int) $user->id !== (int) $id);
$qrTargetUser = null;
$qrCanPair = !$qrIsForOtherUser;
if ($qrIsForOtherUser) {
	$qrTargetUser = new User($db);
	$qrCanPair = $qrTargetUser->fetch((int) $id) > 0 && SmartAuthQrPairing::canPairForOtherUser($user, $qrTargetUser);
}

// The devices of another user also need the right to read SmartAuth, as
// their tokens and API connections (smartauthUserTabCanReadLists()).
// Pairing a device for him needs it as well: Dolibarr grants the read right
// of a module with any other of its rights.
if (!smartauthUserTabCanReadLists($user, $id)) {
	accessforbidden();
}

$object = new User($db);
$result = $object->fetch($id, '', '', 1);
$object->getrights();

// Initialize technical object to manage hooks of page. Note that conf->hooks_modules contains array of hook context
$hookmanager->initHooks(array('usercard', 'userdoc', 'globalcard', $contextpage));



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

$parameters = array('id' => $id, 'arrayfields' => &$arrayfields);
$reshook = $hookmanager->executeHooks('doActions', $parameters, $object, $action); // Note that $action and $object may have been modified by some hooks
if ($reshook < 0) {
	setEventMessages($hookmanager->error, $hookmanager->errors, 'errors');
}

// =====================================================================
// QR-pair AJAX handlers (cross-device pairing).
// These return JSON and exit early; no page chrome is involved. Only the
// user's own card may drive these, or a user with the "pairforothers"
// permission ($qrCanPair): without it, an admin viewing someone else's card
// cannot create or confirm pairings on their behalf.
// =====================================================================
$qrpairAction = (string) $action;
if (in_array($qrpairAction, array('qrpairstatus', 'qrpairconfirm', 'qrpaircancel'), true)) {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');

	if (!$qrCanPair) {
		http_response_code(403);
		echo json_encode(array('error' => 'forbidden_not_self'));
		exit;
	}

	$qrPairingId = strtolower(trim((string) GETPOST('pairing_id', 'alpha')));
	if ($qrPairingId === '' || !preg_match('/^[0-9a-f]{32}$/', $qrPairingId)) {
		http_response_code(400);
		echo json_encode(array('error' => 'invalid_pairing_id'));
		exit;
	}

	$qrEntity = (int) $conf->entity;
	$qrRepo = new SmartAuthQrPairing($db);
	$qrRow = $qrRepo->findByPairingId($qrPairingId, $qrEntity);
	if ($qrRow === null) {
		http_response_code(404);
		echo json_encode(array('error' => 'pairing_not_found'));
		exit;
	}
	if ((int) $qrRow['fk_user'] !== (int) $id) {
		// The pairing exists but belongs to someone else than the user of
		// this card: never leak this across users. Refuse with a generic 403.
		dol_syslog('[SmartAuth] user_tab.php: cross-user qrpair access by user_id=' . $user->id . ' on pairing fk_user=' . $qrRow['fk_user'], LOG_WARNING);
		http_response_code(403);
		echo json_encode(array('error' => 'forbidden'));
		exit;
	}
	if ((int) ($qrRow['fk_user_initiator'] ?? 0) !== ($qrIsForOtherUser ? (int) $user->id : 0)) {
		// Each card drives only its own pairings: on someone else's card,
		// those this user generated; on one's own card, those generated there
		// (no initiator). One the user of the card launched himself has no
		// initiator: confirming it on his card would log a device in without
		// any notice. One an admin launched for him is the admin's to confirm.
		dol_syslog('[SmartAuth] user_tab.php: user_id=' . $user->id . ' refused on a pairing of user_id=' . $id . ' he did not generate', LOG_WARNING);
		http_response_code(403);
		echo json_encode(array('error' => 'forbidden'));
		exit;
	}

	if ($qrpairAction === 'qrpairconfirm') {
		// CSRF: Dolibarr's newToken() returns the canonical session token.
		if (newToken() !== (string) GETPOST('token', 'alpha')) {
			http_response_code(403);
			echo json_encode(array('error' => 'csrf'));
			exit;
		}
		$qrOk = $qrRepo->markConfirmed((int) $qrRow['rowid'], (int) $id);
		if ($qrOk && $qrIsForOtherUser) {
			dol_syslog('[SmartAuth] user_tab.php: user_id=' . $user->id . ' confirmed the pairing of device "' . ($qrRow['device_label'] ?? '') . '" for user_id=' . $id, LOG_NOTICE);
		}
		echo json_encode(array(
			'ok' => $qrOk,
			'status' => $qrOk ? SmartAuthQrPairing::STATUS_CONFIRMED : $qrRow['status'],
		));
		exit;
	}

	if ($qrpairAction === 'qrpaircancel') {
		if (newToken() !== (string) GETPOST('token', 'alpha')) {
			http_response_code(403);
			echo json_encode(array('error' => 'csrf'));
			exit;
		}
		$qrRepo->markCancelled((int) $qrRow['rowid'], (int) $id);
		echo json_encode(array('ok' => true, 'status' => SmartAuthQrPairing::STATUS_CANCELLED));
		exit;
	}

	// qrpairstatus (GET)
	$qrEffectiveStatus = (string) $qrRow['status'];
	if (
		in_array($qrEffectiveStatus, array(SmartAuthQrPairing::STATUS_PENDING, SmartAuthQrPairing::STATUS_CLAIMED), true)
		&& SmartAuthQrPairing::isExpired($qrRow)
	) {
		$qrEffectiveStatus = SmartAuthQrPairing::STATUS_EXPIRED;
	}
	echo json_encode(array(
		'status' => $qrEffectiveStatus,
		'device_label' => $qrRow['device_label'] !== null ? (string) $qrRow['device_label'] : '',
		'claim_ip' => $qrRow['claim_ip'] !== null ? (string) $qrRow['claim_ip'] : '',
		'claim_user_agent' => $qrRow['claim_user_agent'] !== null ? (string) $qrRow['claim_user_agent'] : '',
	));
	exit;
}

// =====================================================================
// QR-pair generate handler (Post-Redirect-Get).
// Triggered by the explicit "Générer un QR code" button on the card.
// On purpose we do NOT generate a fresh pairing on every page load --
// that would mean a real, scannable QR is exposed as soon as somebody
// merely opens this page, with the obvious "shoulder surfing" risk.
// Instead the page loads as a blurred decoy and the user has to click
// a button to spawn the real pairing.
// =====================================================================
// Application the QR code opens (?app=<module>, its <MODULE>_PWA_URL), kept
// across the generate round trip. See SmartAuthQrPairing::pwaBaseUrl().
$qrApp = strtolower((string) GETPOST('app', 'aZ09'));
$qrAppParam = ($qrApp !== '' ? '&app=' . urlencode($qrApp) : '');

if ($qrpairAction === 'qrpairgenerate' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
	if (!$qrCanPair) {
		accessforbidden();
	}
	if (newToken() !== (string) GETPOST('token', 'alpha')) {
		accessforbidden();
	}

	$qrEntity = (int) $conf->entity;
	$qrRepo = new SmartAuthQrPairing($db);

	// Cancel any pairing the user already has in flight (multi-tab, earlier
	// "Générer" click) so only one QR can be valid at any given time.
	//
	// CONFIRMED is part of that list, and it is the one that mattered: a
	// pairing the user had already authorised but whose mobile had not polled
	// yet stayed alive across a regeneration. Generating a new QR is an
	// explicit statement that the previous one is void -- if the old row
	// survived, a mobile that scanned it minutes earlier could still collect a
	// session afterwards.
	$cleanupSql = "UPDATE " . MAIN_DB_PREFIX . "smartauth_qr_pairings"
		. " SET status = '" . $db->escape(SmartAuthQrPairing::STATUS_CANCELLED) . "'"
		. " WHERE fk_user = " . ((int) $id)
		. " AND entity = " . $qrEntity
		// Only the pairings of this initiator: generating on one's own card
		// must not cancel the one an admin is running for us, nor two admins
		// each other's.
		. " AND " . ($qrIsForOtherUser ? "fk_user_initiator = " . ((int) $user->id) : "fk_user_initiator IS NULL")
		. " AND status IN ('" . SmartAuthQrPairing::STATUS_PENDING
		. "','" . SmartAuthQrPairing::STATUS_CLAIMED
		. "','" . SmartAuthQrPairing::STATUS_CONFIRMED . "')";
	if (!$db->query($cleanupSql)) {
		dol_syslog('[SmartAuth] user_tab: could not cancel the previous pairings of user ' . ((int) $id) . ': ' . $db->lasterror(), LOG_ERR);
	}

	$qrNewPairingId = SmartAuthQrPairing::generatePairingId();
	$qrInitiatorIp = \SmartAuth\Api\RouteController::get_client_ip();
	// Who generated it, as the notice will show it: his name and login now,
	// which he cannot change afterwards.
	$qrInitiatorLabel = trim($user->getFullName($langs) . ' (' . $user->login . ')');
	$qrRepo->createPending($qrNewPairingId, (int) $id, $qrInitiatorIp, $qrEntity, (int) $user->id, $qrInitiatorLabel);
	if ($qrIsForOtherUser) {
		dol_syslog('[SmartAuth] user_tab.php: user_id=' . $user->id . ' generated a pairing QR for user_id=' . $id, LOG_NOTICE);
	}

	header('Location: ' . $_SERVER['PHP_SELF'] . '?id=' . ((int) $id) . $qrAppParam, true, 303);
	exit;
}

// =====================================================================
// Logical user-device actions. Only the owner of the devices revokes or
// deletes them, whoever may edit the card renames them: other requests get a
// hard accessforbidden(), and revoke(), delete() and rename() check the
// owner of the device again, so a forged id is a no-op. Each action ends
// with a 303 redirect, so a refresh does not run it again.
//   - mass action "revoke": run at once, like the "disable" mass action of
//     the core user list;
//   - mass action "predelete": confirmation, which sends "deletedevices"
//     (not "delete": restrictedArea() reads it as the deletion of the user
//     of the card, and requires the right to delete users);
//   - pencil of a row: "editlabel" opens the rename dialog, which sends
//     "confirm_rename" with the new label.
// =====================================================================
$userDeviceEntity = (int) $conf->entity;
$userDeviceRepo = new SmartAuthUserDevice($db);
$isDeviceOwner = ((int) $user->id === (int) $id);

if (empty($reshook)) {
	// Selection of new fields
	include DOL_DOCUMENT_ROOT . '/core/actions_changeselectedfields.inc.php';

	// Purge search criteria
	if (GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha')) { // All tests are required to be compatible with all browsers
		$search_label = '';
		$search_install_mode = '';
		$search_date_lastseen_dtstart = '';
		$search_date_lastseen_dtend = '';
		$search_date_creation_dtstart = '';
		$search_date_creation_dtend = '';
		$toselect = array();
	}
	if (
		GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha')
		|| GETPOST('button_search_x', 'alpha') || GETPOST('button_search.x', 'alpha') || GETPOST('button_search', 'alpha')
	) {
		$massaction = ''; // Protection to avoid mass action if we force a new search during a mass action confirmation
	}
}

// Parameters of the list in its links, kept by the actions below
$param = '&id=' . ((int) $id);
if ($contextpage != $_SERVER["PHP_SELF"]) {
	$param .= '&contextpage=' . urlencode($contextpage);
}
if ($limit > 0 && $limit != $conf->liste_limit) {
	$param .= '&limit=' . ((int) $limit);
}
if ($optioncss != '') {
	$param .= '&optioncss=' . urlencode($optioncss);
}
if ($search_label !== '') {
	$param .= '&search_label=' . urlencode($search_label);
}
if ($search_install_mode !== '') {
	$param .= '&search_install_mode=' . urlencode($search_install_mode);
}
$searchDates = array(
	'search_date_lastseen_dtstart' => $search_date_lastseen_dtstart,
	'search_date_lastseen_dtend' => $search_date_lastseen_dtend,
	'search_date_creation_dtstart' => $search_date_creation_dtstart,
	'search_date_creation_dtend' => $search_date_creation_dtend,
);
foreach ($searchDates as $searchDateName => $searchDate) {
	if (!empty($searchDate)) {
		$param .= '&' . $searchDateName . 'day=' . ((int) dol_print_date($searchDate, '%d'));
		$param .= '&' . $searchDateName . 'month=' . ((int) dol_print_date($searchDate, '%m'));
		$param .= '&' . $searchDateName . 'year=' . ((int) dol_print_date($searchDate, '%Y'));
	}
}
// Add $param from hooks. Its result is not kept: $reshook still holds the
// one of doActions, read by the actions below.
$parameters = array();
$hookmanager->executeHooks('printFieldListSearchParam', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$param .= $hookmanager->resPrint;

// The list as it is shown: filters, sort and page
$listUrl = $_SERVER['PHP_SELF'] . '?' . ltrim($param, '&') . '&sortfield=' . urlencode($sortfield) . '&sortorder=' . urlencode($sortorder) . '&page=' . ((int) $page);

if (empty($reshook)) {
	if ($massaction === 'revoke' || ($action === 'deletedevices' && $confirm === 'yes') || ($action === 'confirm_rename' && $confirm === 'yes')) {
		if ($action === 'confirm_rename' ? !$canEditCard : !$isDeviceOwner) {
			accessforbidden();
		}
		smartauthRequireCsrfToken($massaction === 'revoke' ? $massaction : $action);

		if ($action === 'confirm_rename') {
			$userDeviceId = (int) GETPOST('user_device_id', 'int');
			if ($userDeviceId > 0 && $userDeviceRepo->rename($userDeviceId, $id, (string) GETPOST('new_label', 'alphanohtml'), $userDeviceEntity)) {
				setEventMessages($langs->trans('DeviceRenamed'), null, 'mesgs');
			} else {
				setEventMessages($langs->trans('SmartAuthUserDeviceRenameRefused'), null, 'errors');
			}
		} else {
			$nbDevicesDone = 0;
			foreach ((array) $toselect as $selectedDeviceId) {
				$selectedDeviceId = (int) $selectedDeviceId;
				if ($selectedDeviceId <= 0) {
					continue;
				}
				if ($action === 'deletedevices') {
					// Real removal of the logical device, not a revoke.
					if ($userDeviceRepo->delete($selectedDeviceId, (int) $user->id, $userDeviceEntity)) {
						$nbDevicesDone++;
					}
				} else {
					// revoke() answers the number of sessions cut, 0 as well for a
					// device that is not the caller's or already revoked: count the
					// devices that were really revocable.
					$selectedDevice = $userDeviceRepo->findById($selectedDeviceId, $userDeviceEntity);
					$isRevocable = $selectedDevice !== null && (int) $selectedDevice['fk_user'] === (int) $user->id
						&& (int) $selectedDevice['status'] !== SmartAuthUserDevice::STATUS_REVOKED;
					$userDeviceRepo->revoke($selectedDeviceId, (int) $user->id, $userDeviceEntity);
					if ($isRevocable) {
						$nbDevicesDone++;
					}
				}
			}
			setEventMessages($langs->trans($action === 'deletedevices' ? 'SmartAuthUserDeviceMassDeleted' : 'SmartAuthUserDeviceMassRevoked', (string) $nbDevicesDone), null, 'mesgs');
		}

		header('Location: ' . $listUrl, true, 303);
		exit;
	}
}

//========================

/*
 * View
 */

$form = new Form($db);

// The hooks take $object by reference: it is still the user of the card.
/** @var User $object */
$person_name = !empty($object->firstname) ? $object->lastname . ", " . $object->firstname : $object->lastname;
$title = $person_name . " - " . $langs->trans('SmartAuth');
$help_url = '';

// Build and execute select of the devices of the user. One logical row per
// physical device the user declared: several PWAs on the same phone collapse
// into a single line, and revoking the device cuts every session attached to
// it in one shot. Revoked devices are not listed.
// --------------------------------------------------------------------
$sql = "SELECT ud.rowid, ud.label, ud.icon, ud.install_mode, ud.date_installed, ud.date_creation, ud.date_lastseen,";
// Applications still connected through the device (its technical devices)
$sql .= " (SELECT COUNT(*) FROM " . MAIN_DB_PREFIX . "smartauth_devices as d WHERE d.fk_user_device = ud.rowid AND d.status <> " . SmartAuthDevices::STATUS_CANCELED . ") as session_count";
// Add fields from hooks
$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldListSelect', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$sql .= $hookmanager->resPrint;
$sql = preg_replace('/,\s*$/', '', $sql);

$sqlfields = $sql; // $sql fields to remove for count total

$sql .= " FROM " . MAIN_DB_PREFIX . "smartauth_user_devices as ud";
// Add table from hooks
$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldListFrom', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$sql .= $hookmanager->resPrint;
$sql .= " WHERE ud.fk_user = " . ((int) $id);
$sql .= " AND ud.entity IN (" . getEntity('smartauthuserdevice') . ")";
$sql .= " AND ud.status = " . SmartAuthUserDevice::STATUS_ACTIVE;
if ($search_label !== '') {
	$sql .= natural_search('ud.label', $search_label);
}
if ($search_install_mode === 'unknown') {
	// The application never reported its install state
	$sql .= " AND ud.install_mode IS NULL";
} elseif ($search_install_mode !== '') {
	$sql .= " AND ud.install_mode = '" . $db->escape($search_install_mode) . "'";
}
if (!empty($search_date_lastseen_dtstart)) {
	$sql .= " AND ud.date_lastseen >= '" . $db->idate($search_date_lastseen_dtstart) . "'";
}
if (!empty($search_date_lastseen_dtend)) {
	$sql .= " AND ud.date_lastseen <= '" . $db->idate($search_date_lastseen_dtend) . "'";
}
if (!empty($search_date_creation_dtstart)) {
	$sql .= " AND ud.date_creation >= '" . $db->idate($search_date_creation_dtstart) . "'";
}
if (!empty($search_date_creation_dtend)) {
	$sql .= " AND ud.date_creation <= '" . $db->idate($search_date_creation_dtend) . "'";
}
// Add where from hooks
$parameters = array();
$reshook = $hookmanager->executeHooks('printFieldListWhere', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
$sql .= $hookmanager->resPrint;

// Count total nb of records
$nbtotalofrecords = '';
if (!getDolGlobalInt('MAIN_DISABLE_FULL_SCANLIST')) {
	/* The fast and low memory method to get and count full list converts the sql into a sql count */
	$sqlforcount = preg_replace('/^' . preg_quote($sqlfields, '/') . '/', 'SELECT COUNT(*) as nbtotalofrecords', $sql);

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

$resql = $db->query($sql);
if (!$resql) {
	dol_print_error($db);
	exit;
}

$num = $db->num_rows($resql);


// Output page
// --------------------------------------------------------------------

llxHeader('', $title, $help_url, '', 0, 0, '', '', '', 'bodyforlist mod-smartauth page-user_tab');

if ($object->id) {
	/*
	 * Affichage onglets
	 */
	if (isModEnabled('notification')) {
		$langs->load("mails");
	}
	smartauthPrintUserTabHead($user, $object, 'devices');

	// Rename dialog of a device, opened by the pencil of its row.
	if ($action === 'editlabel' && $canEditCard) {
		$userDeviceId = (int) GETPOST('user_device_id', 'int');
		$deviceToRename = $userDeviceRepo->findById($userDeviceId, $userDeviceEntity);
		if ($deviceToRename !== null && (int) $deviceToRename['fk_user'] === (int) $id) {
			$formquestion = array(
				array('type' => 'text', 'name' => 'new_label', 'label' => $langs->trans('SmartAuthUserDeviceLabel'), 'value' => dol_escape_htmltag((string) $deviceToRename['label']), 'values' => array(), 'default' => '', 'size' => '', 'morecss' => 'minwidth200', 'moreattr' => '', 'style' => ''),
			);
			print $form->formconfirm($listUrl . '&user_device_id=' . $userDeviceId, $langs->trans('RenameDevice'), '', 'confirm_rename', $formquestion, '', 1);
		}
	}

	// =====================================================================
	// QR-pair card (cross-device pairing). Rendered as the right column of
	// a flex container that wraps the existing device-list block. The
	// previous attempt at float:right did not work because the device list
	// uses Dolibarr's `div-table-responsive` which sets overflow-x:auto
	// and therefore creates a new block-formatting context that ignores
	// outside floats. Flexbox sidesteps the problem entirely.
	// $object has been reassigned later in the page so we compare against
	// $id (URL parameter, validated by restrictedArea above) to detect
	// "own card". AJAX handlers (qrpairstatus / qrpairconfirm /
	// qrpaircancel) sit near the top of this file. The mobile side flow
	// lives in api/QrPairController.php (claim + poll).
	// =====================================================================
	$qrCardHtml = '';
	if ($qrCanPair) {
		$qrEntity = (int) $conf->entity;
		$qrRepoUI = new SmartAuthQrPairing($db);

		// Two render modes:
		//   - REAL  : an active pending/claimed pairing exists (just
		//             generated via the qrpairgenerate POST handler, or
		//             still alive after a page refresh during a scan).
		//             The QR is rendered clear, polling JS is enabled.
		//   - DECOY : no active pairing yet. We render a *random* QR
		//             (32 hex bytes that match nothing in DB) blurred
		//             behind a "Générer un QR code" button, so a stray
		//             screenshot of the page does not yield a scannable
		//             QR.
		// The page never spawns a real pairing on plain GET -- only the
		// explicit "Générer" form POST creates one (PRG handler above).
		// Only a pairing generated on this card by this user (see the AJAX
		// handlers above).
		$qrExisting = $qrRepoUI->findActiveForUser((int) $id, $qrEntity, $qrIsForOtherUser ? (int) $user->id : 0);
		$qrIsDecoy = ($qrExisting === null);
		$qrPairingId = $qrIsDecoy
			? SmartAuthQrPairing::generatePairingId() // unrelated to any DB row
			: (string) $qrExisting['pairing_id'];

		// Build the public mobile URL embedded in the QR code. Prefer the
		// configured PWA base URL, fall back to the current host's
		// /custom/smartauth/public path.
		$qrBaseUrl = SmartAuthQrPairing::pwaBaseUrl($qrApp);
		if ($qrBaseUrl === '') {
			$qrScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
			$qrHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
			$qrBaseUrl = $qrScheme . '://' . $qrHost . \SmartAuth\Api\ModulePathHelper::moduleUrlPrefix('smartauth') . '/public';
		}
		$qrPayload = $qrBaseUrl . '/qr-pair/' . $qrPairingId;

		// Inline overlay/QR styles toggled depending on the mode.
		$qrInitialFilter = $qrIsDecoy ? 'filter:blur(4px) opacity(0.45);' : '';
		$qrOverlayDisplay = $qrIsDecoy ? 'flex' : 'none';
		$qrStatusInitialDisplay = $qrIsDecoy ? 'none' : 'block';

		// Capture the card markup into a buffer; it is emitted later as
		// the right-hand flex item once the left column is closed.
		// The body is wrapped in #smartauth-qrpair-body so JS can collapse
		// it (accordion) on narrow screens where the card sits above the
		// device list and would otherwise hide it from view.
		ob_start();
		echo '<div id="smartauth-qrpair-card" class="info-box" data-decoy="' . ($qrIsDecoy ? '1' : '0') . '" style="background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:18px;box-shadow:0 1px 3px rgba(0,0,0,0.08);">';
		echo '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;">';
		echo '  <h3 style="margin:0;font-size:16px;">' . dol_escape_htmltag($langs->trans('QrPairCardTitle')) . '</h3>';
		echo '  <button type="button" id="smartauth-qrpair-toggle" aria-expanded="true" aria-controls="smartauth-qrpair-body" title="' . dol_escape_htmltag($langs->trans('QrPairToggle')) . '" style="display:none;background:none;border:none;cursor:pointer;font-size:18px;padding:4px 8px;color:#6b7280;line-height:1;">';
		echo '    <span id="smartauth-qrpair-toggle-icon" aria-hidden="true">&#9650;</span>';
		echo '  </button>';
		echo '</div>';
		echo '<div id="smartauth-qrpair-body">';
		echo '<p style="margin:0 0 14px 0;color:#4b5563;font-size:13px;line-height:1.4;">' . dol_escape_htmltag($langs->trans('QrPairCardLegend')) . '</p>';
		// Where the QR code leads: the user checks it before scanning
		$qrTargetHost = (string) parse_url($qrBaseUrl, PHP_URL_HOST);
		if ($qrTargetHost !== '') {
			echo '<p id="smartauth-qrpair-target" style="margin:-8px 0 14px 0;color:#6b7280;font-size:12px;">' . dol_escape_htmltag($langs->trans('QrPairTargetApp', $qrTargetHost)) . '</p>';
		}
		if ($qrIsForOtherUser) {
			// Pairing for the user of this card: say in whose name the device
			// will be logged in, and that he will be told on his other devices.
			echo '<p id="smartauth-qrpair-for-other" style="margin:0 0 14px 0;padding:8px 10px;background:#fff7ed;border:1px solid #fed7aa;border-radius:6px;color:#9a3412;font-size:13px;line-height:1.4;">' . dol_escape_htmltag($langs->trans('QrPairForOtherUser', $qrTargetUser->getFullName($langs))) . '</p>';
		}

		// Hidden form used by both the placeholder "Générer" button and
		// the JS regenerate path (terminal state). One CSRF-protected
		// POST endpoint, two ways to trigger it.
		echo '<form id="smartauth-qrpair-genform" method="POST" action="' . dol_escape_htmltag($_SERVER['PHP_SELF'] . '?id=' . ((int) $id) . $qrAppParam) . '" style="display:none;">';
		echo '  <input type="hidden" name="action" value="qrpairgenerate">';
		echo '  <input type="hidden" name="id" value="' . ((int) $id) . '">';
		echo '  <input type="hidden" name="token" value="' . dol_escape_htmltag(newToken()) . '">';
		echo '</form>';

		require_once DOL_DOCUMENT_ROOT . '/includes/tecnickcom/tcpdf/tcpdf_barcodes_2d.php';
		$qrBarcode = new TCPDF2DBarcode($qrPayload, 'QRCODE,M');
		$qrSvg = $qrBarcode->getBarcodeSVGcode(5, 5, 'black');
		// The wrapper is position:relative so the JS can drop a refresh
		// overlay on top of the QR when it reaches a terminal state, and
		// it is also pre-applied for the decoy initial render.
		echo '<div id="smartauth-qrpair-wrap" style="position:relative;margin:0 auto 10px;max-width:260px;">';
		echo '  <div id="smartauth-qrpair-qr" style="text-align:center;transition:filter 0.2s;' . $qrInitialFilter . '">' . $qrSvg . '</div>';
		echo '  <div id="smartauth-qrpair-overlay" style="display:' . $qrOverlayDisplay . ';position:absolute;inset:0;align-items:center;justify-content:center;">';
		echo '    <button type="button" id="smartauth-qrpair-refresh" class="butAction" style="font-size:13px;">' . dol_escape_htmltag($langs->trans('QrPairRegenerate')) . '</button>';
		echo '  </div>';
		echo '</div>';

		echo '<div id="smartauth-qrpair-status" data-pairing-id="' . dol_escape_htmltag($qrIsDecoy ? '' : $qrPairingId) . '" style="display:' . $qrStatusInitialDisplay . ';">';
		echo '  <p id="smartauth-qrpair-msg" style="margin:0;color:#6b7280;font-size:13px;text-align:center;">' . dol_escape_htmltag($langs->trans('QrPairWaitingScan')) . '</p>';
		echo '  <div id="smartauth-qrpair-claim-info" style="display:none;background:#f9fafb;padding:10px;border-radius:6px;margin:10px 0;font-size:12px;">';
		echo '    <p style="margin:4px 0;"><strong>' . dol_escape_htmltag($langs->trans('QrPairDeviceLabel')) . ':</strong> <span id="smartauth-qrpair-device"></span></p>';
		echo '    <p style="margin:4px 0;"><strong>' . dol_escape_htmltag($langs->trans('QrPairClaimIp')) . ':</strong> <span id="smartauth-qrpair-ip"></span></p>';
		echo '    <p style="margin:4px 0;"><strong>' . dol_escape_htmltag($langs->trans('QrPairUserAgent')) . ':</strong> <span id="smartauth-qrpair-ua" style="word-break:break-all;"></span></p>';
		echo '  </div>';
		echo '  <div id="smartauth-qrpair-actions" style="display:none;margin-top:10px;text-align:center;">';
		echo '    <button type="button" id="smartauth-qrpair-confirm" class="butAction">' . dol_escape_htmltag($langs->trans('QrPairConfirm')) . '</button>';
		echo '    <button type="button" id="smartauth-qrpair-cancel" class="butActionDelete">' . dol_escape_htmltag($langs->trans('QrPairCancel')) . '</button>';
		echo '  </div>';
		echo '</div>'; // close #smartauth-qrpair-status
		echo '</div>'; // close #smartauth-qrpair-body
		echo '</div>'; // close #smartauth-qrpair-card
		// Inline CSS: only show the toggle button when the right column has
		// wrapped under the table (single-column stack). 920px is a
		// reasonable breakpoint -- below that, our 340px QR + 16px gap +
		// table padding leaves the table too narrow to be useful.
		echo '<style>'
			. '@media (max-width: 920px) { #smartauth-qrpair-toggle { display: inline-block !important; } }'
			. '#smartauth-qrpair-card.collapsed #smartauth-qrpair-body { display: none; }'
			. '</style>';
		$qrCardHtml = (string) ob_get_clean();
	}

	// Open the two-column flex layout. Left column gets `min-width:0` so
	// the inner div-table-responsive can shrink horizontally; without
	// it, flex defaults to min-width:auto and keeps the table at its
	// content's natural width, ignoring the right column.
	if ($qrCardHtml !== '') {
		print '<div style="display:flex;gap:16px;align-items:flex-start;">';
		print '<div style="flex:1;min-width:0;">';
	}

	print '<div class="fichecenter">';

	// ------------------------------------------------------------------------------------------------------------ LOGICAL DEVICES
	$arrayofselected = is_array($toselect) ? $toselect : array();

	// List of mass actions available: only the owner manages their devices.
	$arrayofmassactions = array();
	if ($isDeviceOwner) {
		$arrayofmassactions['revoke'] = img_picto('', 'fa-ban', 'class="pictofixedwidth"') . $langs->trans("SmartAuthUserDeviceMassRevoke");
		$arrayofmassactions['predelete'] = img_picto('', 'delete', 'class="pictofixedwidth"') . $langs->trans("Delete");
	}
	if (GETPOST('nomassaction', 'int') || in_array($massaction, array('presend', 'predelete'))) {
		$arrayofmassactions = array();
	}
	$massactionbutton = $form->selectMassAction('', $arrayofmassactions);

	print '<form method="POST" id="searchFormList" action="' . $_SERVER["PHP_SELF"] . '?id=' . ((int) $id) . '">' . "\n";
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

	print_barre_liste($langs->trans("SmartAuthUserTabDevices"), $page, $_SERVER["PHP_SELF"], $param, $sortfield, $sortorder, $massactionbutton, $num, $nbtotalofrecords, 'fa-mobile-alt', 0, '', '', $limit, 0, 0, 1);

	// Confirmation of the deletion, as massactions_pre.tpl.php asks it but for
	// the action "deletedevices" (see the actions above).
	if ($massaction == 'predelete') {
		print $form->formconfirm($_SERVER["PHP_SELF"] . '?id=' . ((int) $id), $langs->trans("ConfirmMassDeletion"), $langs->trans("ConfirmMassDeletionQuestion", count($toselect)), "deletedevices", '', '', 0, 200, 500, 1);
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
		print '</div>';
	}

	$selectedfields = $form->multiSelectArrayWithCheckbox('selectedfields', $arrayfields, $contextpage, getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN', '')); // This also change content of $arrayfields
	$selectedfields .= (count($arrayofmassactions) ? $form->showCheckAddButtons('checkforselect', 1) : '');

	print '<div class="div-table-responsive">'; // You can use div-table-responsive-no-min if you dont need reserved height for your table
	print '<table class="tagtable nobottomiftotal liste' . ($moreforfilter ? " listwithfilterbefore" : "") . '">' . "\n";

	// Fields title search
	// --------------------------------------------------------------------
	print '<tr class="liste_titre_filter">';
	// Action column
	if (getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
		print '<td class="liste_titre center maxwidthsearch">' . $form->showFilterButtons('left') . '</td>';
	}
	if (!empty($arrayfields['ud.label']['checked'])) {
		print '<td class="liste_titre"><input type="text" class="flat maxwidth150" name="search_label" value="' . dol_escape_htmltag($search_label) . '"></td>';
	}
	if (!empty($arrayfields['session_count']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	if (!empty($arrayfields['ud.install_mode']['checked'])) {
		$installStates = array(
			SmartAuthUserDevice::INSTALL_STANDALONE => $langs->trans('SmartAuthUserDeviceInstalledYesNoDate'),
			SmartAuthUserDevice::INSTALL_BROWSER => $langs->trans('SmartAuthUserDeviceInstalledNo'),
			'unknown' => $langs->trans('SmartAuthUserDeviceInstalledUnknown'),
		);
		print '<td class="liste_titre center">' . $form->selectarray('search_install_mode', $installStates, $search_install_mode, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth200') . '</td>';
	}
	foreach (array('ud.date_lastseen' => 'search_date_lastseen', 'ud.date_creation' => 'search_date_creation') as $dateField => $searchDateName) {
		if (!empty($arrayfields[$dateField]['checked'])) {
			print '<td class="liste_titre center">';
			print '<div class="nowrap">' . $form->selectDate($searchDates[$searchDateName . '_dtstart'] ? $searchDates[$searchDateName . '_dtstart'] : '', $searchDateName . '_dtstart', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('From')) . '</div>';
			print '<div class="nowrap">' . $form->selectDate($searchDates[$searchDateName . '_dtend'] ? $searchDates[$searchDateName . '_dtend'] : '', $searchDateName . '_dtend', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans('to')) . '</div>';
			print '</td>';
		}
	}
	// Fields from hook
	$parameters = array('arrayfields' => $arrayfields);
	$reshook = $hookmanager->executeHooks('printFieldListOption', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
	print $hookmanager->resPrint;
	// Action column
	if (!getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
		print '<td class="liste_titre center maxwidthsearch">' . $form->showFilterButtons() . '</td>';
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
	foreach ($arrayfields as $fieldKey => $field) {
		if (!empty($field['checked'])) {
			print getTitleFieldOfList($field['label'], 0, $_SERVER["PHP_SELF"], $fieldKey, '', $param, '', $sortfield, $sortorder, ($fieldKey === 'ud.label' ? '' : 'center ')) . "\n";
			$totalarray['nbfield']++;
		}
	}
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

	// Loop on record
	// --------------------------------------------------------------------
	$deviceIcons = array(
		SmartAuthUserDevice::ICON_PHONE => 'fa-mobile-alt',
		SmartAuthUserDevice::ICON_TABLET => 'fa-tablet-alt',
		SmartAuthUserDevice::ICON_LAPTOP => 'fa-laptop',
		SmartAuthUserDevice::ICON_DESKTOP => 'fa-desktop',
	);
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
		$deviceRowId = (int) $obj->rowid;

		// Selection box of the mass actions
		$selectBox = '';
		if ($massactionbutton || $massaction) { // If we are in select mode (massactionbutton defined) or if we have already selected and sent an action ($massaction) defined
			$selectBox = '<input id="cb' . $deviceRowId . '" class="flat checkforselect" type="checkbox" name="toselect[]" value="' . $deviceRowId . '"' . (in_array($deviceRowId, $arrayofselected) ? ' checked="checked"' : '') . '>';
		}

		print '<tr data-rowid="' . $deviceRowId . '" class="oddeven">';
		// Action column
		if (getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
			print '<td class="nowrap center">' . $selectBox . '</td>';
			if (!$i) {
				$totalarray['nbfield']++;
			}
		}
		if (!empty($arrayfields['ud.label']['checked'])) {
			print '<td class="tdoverflowmax300">';
			print '<i class="fas ' . ($deviceIcons[$obj->icon] ?? 'fa-mobile-alt') . ' pictofixedwidth" aria-hidden="true"></i>';
			print dol_escape_htmltag((string) $obj->label);
			if ($canEditCard) {
				print '<a class="editfielda marginleftonly" href="' . $listUrl . '&action=editlabel&user_device_id=' . $deviceRowId . '&token=' . newToken() . '">' . img_edit($langs->transnoentitiesnoconv('RenameDevice')) . '</a>';
			}
			print '</td>';
			if (!$i) {
				$totalarray['nbfield']++;
			}
		}
		if (!empty($arrayfields['session_count']['checked'])) {
			print '<td class="center">' . ((int) $obj->session_count) . '</td>';
			if (!$i) {
				$totalarray['nbfield']++;
			}
		}
		if (!empty($arrayfields['ud.install_mode']['checked'])) {
			// Install state. NULL means the app never reported (old PWA
			// build, or the device predates the feature) and must not be
			// shown as "no": we simply do not know. A device seen once
			// running from the home screen stays "yes" forever, a later
			// browser visit does not remove the icon from the phone.
			print '<td class="center">';
			if ($obj->install_mode === SmartAuthUserDevice::INSTALL_STANDALONE) {
				if (!empty($obj->date_installed)) {
					print dol_escape_htmltag($langs->trans('SmartAuthUserDeviceInstalledYes', dol_print_date($db->jdate($obj->date_installed), 'day')));
				} else {
					print dol_escape_htmltag($langs->trans('SmartAuthUserDeviceInstalledYesNoDate'));
				}
			} elseif ($obj->install_mode === SmartAuthUserDevice::INSTALL_BROWSER) {
				print '<span class="opacitymedium">' . dol_escape_htmltag($langs->trans('SmartAuthUserDeviceInstalledNo')) . '</span>';
			} else {
				print '<span class="opacitymedium">' . dol_escape_htmltag($langs->trans('SmartAuthUserDeviceInstalledUnknown')) . '</span>';
			}
			print '</td>';
			if (!$i) {
				$totalarray['nbfield']++;
			}
		}
		if (!empty($arrayfields['ud.date_lastseen']['checked'])) {
			print '<td class="center nowraponall">' . dol_print_date($db->jdate($obj->date_lastseen), 'dayhour') . '</td>';
			if (!$i) {
				$totalarray['nbfield']++;
			}
		}
		if (!empty($arrayfields['ud.date_creation']['checked'])) {
			print '<td class="center nowraponall">' . dol_print_date($db->jdate($obj->date_creation), 'dayhour') . '</td>';
			if (!$i) {
				$totalarray['nbfield']++;
			}
		}
		// Fields from hook
		$parameters = array('arrayfields' => $arrayfields, 'obj' => $obj, 'i' => $i, 'totalarray' => &$totalarray);
		$reshook = $hookmanager->executeHooks('printFieldListValue', $parameters, $object, $action); // Note that $action and $object may have been modified by hook
		print $hookmanager->resPrint;
		// Action column
		if (!getDolGlobalString('MAIN_CHECKBOX_LEFT_COLUMN')) {
			print '<td class="nowrap center">' . $selectBox . '</td>';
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
		foreach ($arrayfields as $field) {
			if (!empty($field['checked'])) {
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
	print '</div>';

	// Close the left flex column and emit the QR card as the right one.
	if ($qrCardHtml !== '') {
		print '</div>'; // close flex:1 left column
		print '<div style="width:340px;flex-shrink:0;">';
		print $qrCardHtml;
		print '</div>'; // close right flex item
		print '</div>'; // close flex container
	}

	print dol_get_fiche_end();

} else {
	accessforbidden('', 0, 1);
}

?>

<script type="text/javascript">
// =====================================================================
// QR-pair polling (cross-device pairing). Only runs when the section has
// been rendered AND the QR is real (decoy mode = data-pairing-id empty).
// In decoy mode we still wire the "Générer un QR code" button so the
// user can submit the form to spawn a real pairing.
// =====================================================================
(function () {
	var cardEl = document.getElementById('smartauth-qrpair-card');
	if (!cardEl) { return; }
	var genForm = document.getElementById('smartauth-qrpair-genform');
	var refreshBtn = document.getElementById('smartauth-qrpair-refresh');
	if (refreshBtn && genForm) {
		// Single behaviour for the "Générer" button regardless of why the
		// overlay is visible (decoy default, expired, cancelled): submit
		// the CSRF-protected form so the server creates the pairing and
		// redirects back to a clean URL (PRG).
		refreshBtn.addEventListener('click', function () {
			refreshBtn.disabled = true;
			genForm.submit();
		});
	}

	// Accordion toggle is independent of decoy/real state -- wire it up
	// even when polling is skipped below.
	var toggleBtn = document.getElementById('smartauth-qrpair-toggle');
	var toggleIcon = document.getElementById('smartauth-qrpair-toggle-icon');
	if (toggleBtn) {
		toggleBtn.addEventListener('click', function () {
			var collapsed = cardEl.classList.toggle('collapsed');
			toggleBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
			if (toggleIcon) {
				toggleIcon.innerHTML = collapsed ? '&#9660;' : '&#9650;';
			}
		});
	}

	var statusEl = document.getElementById('smartauth-qrpair-status');
	if (!statusEl) { return; }
	var pairingId = statusEl.getAttribute('data-pairing-id') || '';
	if (!pairingId) {
		// Decoy mode: nothing to poll, the user has not generated a real
		// pairing yet. The refresh button (above) is the only interaction.
		return;
	}

	var csrfToken = <?php echo json_encode(newToken()); ?>;
	var userId    = <?php echo (int) $id; ?>;
	var i18n = {
		waitingScan:    <?php echo json_encode($langs->transnoentities('QrPairWaitingScan')); ?>,
		waitingConfirm: <?php echo json_encode($langs->transnoentities('QrPairWaitingConfirm')); ?>,
		confirmed:      <?php echo json_encode($langs->transnoentities('QrPairConfirmed')); ?>,
		cancelled:      <?php echo json_encode($langs->transnoentities('QrPairCancelled')); ?>,
		expired:        <?php echo json_encode($langs->transnoentities('QrPairExpired')); ?>,
		consumed:       <?php echo json_encode($langs->transnoentities('QrPairConsumed')); ?>
	};

	var msgEl = document.getElementById('smartauth-qrpair-msg');
	var infoEl = document.getElementById('smartauth-qrpair-claim-info');
	var deviceEl = document.getElementById('smartauth-qrpair-device');
	var ipEl = document.getElementById('smartauth-qrpair-ip');
	var uaEl = document.getElementById('smartauth-qrpair-ua');
	var actionsEl = document.getElementById('smartauth-qrpair-actions');
	var confirmBtn = document.getElementById('smartauth-qrpair-confirm');
	var cancelBtn = document.getElementById('smartauth-qrpair-cancel');
	var qrEl = document.getElementById('smartauth-qrpair-qr');
	var overlayEl = document.getElementById('smartauth-qrpair-overlay');
	var pollHandle = null;

	function stopPolling() {
		if (pollHandle) { clearTimeout(pollHandle); pollHandle = null; }
	}
	function setTerminal(text, showRefresh) {
		stopPolling();
		msgEl.textContent = text;
		infoEl.style.display = 'none';
		actionsEl.style.display = 'none';
		// On expired/cancelled/consumed the QR is no longer usable; blur it
		// and reveal the "regenerate" button on top so the user can request
		// a fresh pairing without leaving the tab. Form submit (the
		// button click handler set up above) handles the actual reload.
		if (showRefresh && qrEl && overlayEl) {
			qrEl.style.filter = 'blur(4px) opacity(0.45)';
			overlayEl.style.display = 'flex';
		}
	}

	// (The accordion toggle and the refresh-button handler are wired up
	// above, before the early "decoy" return -- they need to work both
	// in real and decoy modes.)

	function poll() {
		// From Dolibarr 24, main.inc.php refuses by default any GET action
		// outside a short list when it carries no token.
		var url = window.location.pathname + '?action=qrpairstatus&id=' + userId
			+ '&pairing_id=' + encodeURIComponent(pairingId)
			+ '&token=' + encodeURIComponent(csrfToken);
		fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
			.then(function (r) { return r.json(); })
			.then(function (data) {
				if (!data || !data.status) {
					pollHandle = setTimeout(poll, 2000);
					return;
				}
				switch (data.status) {
					case 'pending':
					case 'claimed':
						if (data.device_label || data.claim_ip) {
							deviceEl.textContent = data.device_label || '(unknown)';
							ipEl.textContent = data.claim_ip || '';
							uaEl.textContent = data.claim_user_agent || '';
							infoEl.style.display = 'block';
							actionsEl.style.display = 'block';
							msgEl.textContent = i18n.waitingConfirm;
						} else {
							msgEl.textContent = i18n.waitingScan;
							infoEl.style.display = 'none';
							actionsEl.style.display = 'none';
						}
						pollHandle = setTimeout(poll, 2000);
						break;
					case 'confirmed':
						// Local PC has confirmed; mobile will fetch tokens
						// on its next /poll. Keep watching for 'consumed'.
						msgEl.textContent = i18n.confirmed;
						infoEl.style.display = 'none';
						actionsEl.style.display = 'none';
						pollHandle = setTimeout(poll, 2000);
						break;
					case 'consumed':
						// Pairing successfully used by the mobile. The QR
						// used to stay sharp on screen with no way to get
						// a new one but reloading the page: scanned again,
						// for a second device or after a logout, it only
						// got "already used" in the app. Blur it and offer
						// a new one, as on expired or cancelled.
						setTerminal(i18n.confirmed, true);
						break;
					case 'cancelled':
						setTerminal(i18n.cancelled, true);
						break;
					case 'expired':
						setTerminal(i18n.expired, true);
						break;
					default:
						pollHandle = setTimeout(poll, 2000);
				}
			})
			.catch(function () { pollHandle = setTimeout(poll, 4000); });
	}

	function postQrAction(action) {
		return fetch(window.location.pathname, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({
				action: action,
				id: String(userId),
				pairing_id: pairingId,
				token: csrfToken
			}),
			headers: { 'Accept': 'application/json' }
		}).then(function (r) { return r.json(); });
	}

	if (confirmBtn) {
		confirmBtn.addEventListener('click', function () {
			confirmBtn.disabled = true;
			cancelBtn.disabled = true;
			postQrAction('qrpairconfirm').then(function (data) {
				if (data && data.ok) {
					msgEl.textContent = i18n.confirmed;
					infoEl.style.display = 'none';
					actionsEl.style.display = 'none';
					if (!pollHandle) { pollHandle = setTimeout(poll, 2000); }
				} else {
					confirmBtn.disabled = false;
					cancelBtn.disabled = false;
				}
			});
		});
	}
	if (cancelBtn) {
		cancelBtn.addEventListener('click', function () {
			confirmBtn.disabled = true;
			cancelBtn.disabled = true;
			postQrAction('qrpaircancel').then(function () { setTerminal(i18n.cancelled, true); });
		});
	}

	pollHandle = setTimeout(poll, 1500);
})();
</script>


<?php

// End of page
llxFooter();
$db->close();
