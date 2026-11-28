<?php
/* Copyright (C) 2004-2017 Laurent Destailleur  <eldy@users.sourceforge.net>
 * Copyright (C) 2024 Eric Seigne <eric.seigne@cap-rel.fr>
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
 * \file    smartauth/admin/setup.php
 * \ingroup smartauth
 * \brief   Smartauth setup page.
 */

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME']; $tmp2 = realpath(__FILE__); $i = strlen($tmp) - 1; $j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--; $j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $langs, $user;

// Libraries
require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
dol_include_once('/smartauth/lib/smartauth.lib.php');
//require_once "../class/myclass.class.php";

// Translations
$langs->loadLangs(array("admin", "smartauth@smartauth"));

// Initialize technical object to manage hooks of page. Note that conf->hooks_modules contains array of hook context
$hookmanager->initHooks(array('smartauthsetup', 'globalsetup'));

// Access control
if (!$user->admin) {
	accessforbidden();
}

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');
$modulepart = GETPOST('modulepart', 'aZ09');	// Used by actions_setmoduleoptions.inc.php

$value = GETPOST('value', 'alpha');
$label = GETPOST('label', 'alpha');
$scandir = GETPOST('scan_dir', 'alpha');
$type = 'myobject';


$error = 0;
$setupnotempty = 0;

// Set this to 1 to use the factory to manage constants. Warning, the generated module will be compatible with version v15+ only
$useFormSetup = 1;

if (!class_exists('FormSetup')) {
	// FormSetup ships with the core since Dolibarr 15, well below the 18.0 baseline.
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formsetup.class.php';
}

$formSetup = new FormSetup($db);

$days = [
	'10' => '10',
	'20' => '20',
	'30' => '30',
	'90' => '90',
];


$item = $formSetup->newItem('SMARTAUTH_TOKEN_EOL_DAYS')->setAsSelect($days);
$item->defaultFieldValue = '30';

$item = $formSetup->newItem('SMARTAUTH_DEFAULT_USER')->setAsSelectUser();

$item = $formSetup->newItem('SMARTAUTH_DEBUG')->setAsYesNo();

$item = $formSetup->newItem('SMARTAUTH_COLLECT_LOGS')->setAsYesNo();

$item = $formSetup->newItem('SMARTAUTH_CLEAN_LOGS')->setAsYesNo();

// Public self-service portal: allow visitors to create their own account.
// When disabled, the /register* endpoints answer 404 and the landing page
// hides the "create an account" card.
$item = $formSetup->newItem('SMARTAUTH_REGISTRATION_ENABLED')->setAsYesNo();
$item->defaultFieldValue = '0';
$item->helpText = $langs->transnoentities('SMARTAUTH_REGISTRATION_ENABLEDTooltip');

// Authentication sources. Three independent on/off toggles decide which login
// bases are tried, in the fixed priority order account > adherent > user.
// Until at least one of these is saved, the legacy SMARTAUTH_AUTH_SOURCE enum
// is read for backward compatibility (see SubjectAuthenticator).
$item = $formSetup->newItem('SMARTAUTH_AUTH_SOURCE_ACCOUNT')->setAsYesNo();
$item->defaultFieldValue = '1';
$item->helpText = $langs->transnoentities('SMARTAUTH_AUTH_SOURCE_ACCOUNTTooltip');

$item = $formSetup->newItem('SMARTAUTH_AUTH_SOURCE_ADHERENT')->setAsYesNo();
$item->defaultFieldValue = '0';
$item->helpText = $langs->transnoentities('SMARTAUTH_AUTH_SOURCE_ADHERENTTooltip');

$item = $formSetup->newItem('SMARTAUTH_AUTH_SOURCE_USER')->setAsYesNo();
$item->defaultFieldValue = '1';
$item->helpText = $langs->transnoentities('SMARTAUTH_AUTH_SOURCE_USERTooltip');

$item = $formSetup->newItem('SMARTAUTH_AUTH_SITES');
$item->cssClass = 'minwidth400';
$item->helpText = $langs->transnoentities('SMARTAUTH_AUTH_SITESTooltip');


$days = [
	'10' => '10',
	'20' => '20',
	'30' => '30',
	'90' => '90',
	'180' => '180',
	'365' => '365',
];

$item = $formSetup->newItem('SMARTAUTH_LAST_LOGS')->setAsSelect($days);

// New-login email alert (Google-style "new sign-in" notification).
$item = $formSetup->newItem('SMARTAUTH_NEW_LOGIN_NOTIFY')->setAsYesNo();
$item->helpText = $langs->transnoentities('SMARTAUTH_NEW_LOGIN_NOTIFYTooltip');

$lookbackChoices = [
	'7' => '7',
	'14' => '14',
	'30' => '30',
	'60' => '60',
	'90' => '90',
];
$item = $formSetup->newItem('SMARTAUTH_NEW_LOGIN_NOTIFY_LOOKBACK_DAYS')->setAsSelect($lookbackChoices);
$item->defaultFieldValue = '30';
$item->helpText = $langs->transnoentities('SMARTAUTH_NEW_LOGIN_NOTIFY_LOOKBACK_DAYSTooltip');

// Pairing a device for another user from the QR code of his user card (with
// the "pairforothers" permission, see SmartAuthQrPairing::canPairForOtherUser).
// Off by default: activating the module gives every admin all its permissions.
$item = $formSetup->newItem('SMARTAUTH_QRPAIR_FOR_OTHERS')->setAsYesNo();
$item->defaultFieldValue = '0';
$item->helpText = $langs->transnoentities('SMARTAUTH_QRPAIR_FOR_OTHERSTooltip');

// Trusted proxies for X-Forwarded-For header
$item = $formSetup->newItem('SMARTAUTH_TRUSTED_PROXIES');
$item->helpText = $langs->transnoentities('SMARTAUTH_TRUSTED_PROXIESTooltip');
$item->cssClass = 'minwidth400';


$setupnotempty += count($formSetup->items);


/*
 * Actions
 */

// For retrocompatibility Dolibarr < 15.0
if ( versioncompare(explode('.', DOL_VERSION), array(15)) < 0 && $action == 'update' && !empty($user->admin)) {
	$formSetup->saveConfFromPost();
}

include DOL_DOCUMENT_ROOT.'/core/actions_setmoduleoptions.inc.php';

if (($action == 'vapidgenerate' || $action == 'vapidregenerate') && !empty($user->admin)) {
	// GET link: a rotation invalidates every push subscription.
	smartauthRequireCsrfToken($action);
	// Generate (or rotate) the global VAPID key pair for Web Push. Never from a
	// public route: this is an admin-only write. Regeneration invalidates all
	// existing subscriptions. Wrapped so a broken OpenSSL config shows an error
	// message instead of a fatal.
	dol_include_once('/smartauth/api/VapidKeyHelper.php');
	try {
		if ($action == 'vapidregenerate') {
			$vapidKeys = \SmartAuth\Api\VapidKeyHelper::regenerateKeys($db);
		} else {
			$vapidKeys = \SmartAuth\Api\VapidKeyHelper::ensureKeys($db);
		}
		if (!empty($vapidKeys['publicKey'])) {
			setEventMessages($langs->trans("SmartauthVapidKeySaved"), null, 'mesgs');
		} else {
			setEventMessages($langs->trans("SmartauthVapidKeyGenerationFailed"), null, 'errors');
		}
	} catch (\Throwable $e) {
		dol_syslog("[SmartAuth] setup VAPID key generation failed: ".$e->getMessage(), LOG_ERR);
		setEventMessages($langs->trans("SmartauthVapidKeyGenerationFailed"), null, 'errors');
	}
}



/*
 * View
 */

$form = new Form($db);

$help_url = '';
$page_name = "SmartauthSetup";

llxHeader('', $langs->trans($page_name), $help_url);

// Subheader
$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.$langs->trans("BackToModuleList").'</a>';

print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

// Configuration header
$head = smartauthAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans($page_name), -1, "smartauth@smartauth");

// Setup page goes here
echo '<span class="opacitymedium">'.$langs->trans("SmartauthSetupPage").'</span><br><br>';


if ($action == 'edit') {
	print $formSetup->generateOutput(true);
	print '<br>';
} elseif (!empty($formSetup->items)) {
	print $formSetup->generateOutput();
	print '<div class="tabsAction">';
	print '<a class="butAction" href="'.$_SERVER["PHP_SELF"].'?action=edit&token='.newToken().'">'.$langs->trans("Modify").'</a>';
	print '</div>';
} else {
	print '<br>'.$langs->trans("NothingToSetup");
}


// Web Push VAPID keys
dol_include_once('/smartauth/api/VapidKeyHelper.php');
$vapidPublicKey = \SmartAuth\Api\VapidKeyHelper::readPublicKey($db);

print load_fiche_titre($langs->trans("SmartauthVapidKeys"), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("Parameter").'</td><td>'.$langs->trans("Value").'</td><td class="center"></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("SmartauthVapidPublicKey").'</td>';
print '<td style="word-break:break-all;">';
if (!empty($vapidPublicKey)) {
	print '<span class="opacitymedium">'.dol_escape_htmltag($vapidPublicKey).'</span>';
} else {
	print '<span class="warning">'.$langs->trans("SmartauthVapidKeyNotConfigured").'</span>';
}
print '</td>';
print '<td class="center">';
if (!empty($user->admin)) {
	if (empty($vapidPublicKey)) {
		print '<a class="butAction" href="'.$_SERVER["PHP_SELF"].'?action=vapidgenerate&token='.newToken().'">'.$langs->trans("SmartauthVapidGenerate").'</a>';
	} else {
		print '<a class="butActionDelete" href="'.$_SERVER["PHP_SELF"].'?action=vapidregenerate&token='.newToken().'" onclick="return confirm(\''.dol_escape_js($langs->transnoentities("SmartauthVapidRegenerateConfirm")).'\');">'.$langs->trans("SmartauthVapidRegenerate").'</a>';
	}
}
print '</td></tr>';
print '</table>';
print '<br>';
$setupnotempty++;

if (empty($setupnotempty)) {
	print '<br>'.$langs->trans("NothingToSetup");
}

// Page end
print dol_get_fiche_end();

llxFooter();
$db->close();
