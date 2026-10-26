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
 * \file    smartauth/admin/fieldconfig.php
 * \ingroup smartauth
 * \brief   Settings of the PWA fields whose extrafield name cannot carry them.
 *
 * Lists every extrafield with settings (today "smartlistphoto_<name>", a list
 * of photos), whatever its element, and edits its settings
 * (llx_smartauth_fieldconfig, cf api/FieldConfigHelper.php). The setting
 * belongs to the field, shared by every PWA that shows it; a PWA module links
 * here with ?element=&field=&backtopage= (FieldConfigHelper::adminUrl()).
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
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $conf, $db, $langs, $user;

// Libraries
require_once DOL_DOCUMENT_ROOT . "/core/lib/admin.lib.php";
dol_include_once('/smartauth/lib/smartauth.lib.php');
dol_include_once('/smartauth/autoload.php');

use SmartAuth\Api\FieldConfigHelper;

// Translations
$langs->loadLangs(array("admin", "smartauth@smartauth"));

// Access control
if (!$user->admin) {
	accessforbidden();
}

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');
$element = GETPOST('element', 'aZ09');
$field = GETPOST('field', 'aZ09');

/*
 * Actions
 */
if ($action == 'update' && $element !== '' && $field !== '') {
	smartauthRequireCsrfToken($action);
	$params = array('max' => GETPOST('max', 'int'));
	if (FieldConfigHelper::set($element, $field, $params, (int) $user->id)) {
		setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
	} else {
		setEventMessages($langs->trans('Error'), null, 'errors');
	}
}

/*
 * View
 */

// Every extrafield with settings, whatever its element.
$fields = array();
$prefixes = array();
foreach (array_keys(FieldConfigHelper::TYPES) as $prefix) {
	$prefixes[] = "name LIKE '" . $db->escape($db->escapeforlike($prefix)) . "%'";
}
$sql = "SELECT elementtype, name, label FROM " . MAIN_DB_PREFIX . "extrafields";
$sql .= " WHERE entity IN (0, " . ((int) $conf->entity) . ")";
$sql .= " AND (" . implode(' OR ', $prefixes) . ")";
$sql .= " ORDER BY elementtype, pos, name";
$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		if (FieldConfigHelper::typeOf($obj->name) !== null) {
			$fields[] = $obj;
		}
	}
	$db->free($resql);
} else {
	dol_syslog("[SmartAuth] fieldconfig: cannot list the extrafields: " . $db->lasterror(), LOG_ERR);
}

$page_name = "SmartauthFieldConfig";

llxHeader('', $langs->trans($page_name), '');

// Subheader
$linkback = '<a href="' . ($backtopage ? dol_escape_htmltag($backtopage) : DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1') . '">' . $langs->trans($backtopage ? "GoBack" : "BackToModuleList") . '</a>';

print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

// Configuration header
$head = smartauthAdminPrepareHead();
print dol_get_fiche_head($head, 'fieldconfig', $langs->trans($page_name), -1, "smartauth@smartauth");

print '<span class="opacitymedium">' . $langs->trans("SmartauthFieldConfigHelp") . '</span><br><br>';

print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>' . $langs->trans("Element") . '</td>';
print '<td>' . $langs->trans("Field") . '</td>';
print '<td>' . $langs->trans("Label") . '</td>';
print '<td>' . $langs->trans("SmartauthFieldConfigMaxPhotos") . '</td>';
print '<td></td>';
print '</tr>';

if (empty($fields)) {
	print '<tr class="oddeven"><td colspan="5"><span class="opacitymedium">' . $langs->trans("SmartauthFieldConfigNone") . '</span></td></tr>';
}
foreach ($fields as $obj) {
	$params = FieldConfigHelper::get($obj->elementtype, $obj->name);
	$isTarget = ($obj->elementtype === $element && $obj->name === $field);
	$rule = FieldConfigHelper::TYPES[FieldConfigHelper::typeOf($obj->name)]['max'];
	print '<tr class="oddeven' . ($isTarget ? ' highlight' : '') . '" id="' . dol_escape_htmltag($obj->elementtype . '-' . $obj->name) . '">';
	print '<td>' . dol_escape_htmltag($obj->elementtype) . '</td>';
	print '<td>' . dol_escape_htmltag($obj->name) . '</td>';
	print '<td>' . dol_escape_htmltag($langs->trans($obj->label)) . '</td>';
	print '<td>';
	print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '#' . dol_escape_htmltag($obj->elementtype . '-' . $obj->name) . '">';
	print '<input type="hidden" name="token" value="' . newToken() . '">';
	print '<input type="hidden" name="action" value="update">';
	print '<input type="hidden" name="element" value="' . dol_escape_htmltag($obj->elementtype) . '">';
	print '<input type="hidden" name="field" value="' . dol_escape_htmltag($obj->name) . '">';
	if ($backtopage) {
		print '<input type="hidden" name="backtopage" value="' . dol_escape_htmltag($backtopage) . '">';
	}
	print '<input type="number" class="width75" name="max" min="' . ((int) $rule['min']) . '" max="' . ((int) $rule['max']) . '" value="' . ((int) $params['max']) . '">';
	print ' <input type="submit" class="button smallpaddingimp" value="' . dol_escape_htmltag($langs->trans("Save")) . '">';
	print '</form>';
	print '</td>';
	print '<td class="opacitymedium">' . $langs->trans("SmartauthFieldConfigMaxPhotosHelp", (int) $rule['min'], (int) $rule['max'], (int) $rule['default']) . '</td>';
	print '</tr>';
}
print '</table>';
print '</div>';

// Page end
print dol_get_fiche_end();

llxFooter();
$db->close();
