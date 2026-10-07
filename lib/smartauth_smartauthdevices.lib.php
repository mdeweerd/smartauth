<?php
/* Copyright (C) 2025 Eric Seigne <eric.seigne@cap-rel.fr>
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
 * \file    lib/smartauth_smartauthdevices.lib.php
 * \ingroup smartauth
 * \brief   Library files with common functions for SmartAuthDevices
 */

/**
 * Prepare array of tabs for SmartAuthDevices
 *
 * @param	SmartAuthDevices	$object		SmartAuthDevices
 * @return 	array					Array of tabs
 */
function smartauthdevicesPrepareHead($object)
{
	global $db, $langs, $conf;

	$langs->load("smartauth@smartauth");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/smartauth/smartauthdevices_card.php", 1).'?id='.$object->id;
	$head[$h][1] = $langs->trans("Card");
	$head[$h][2] = 'card';
	$h++;

	// Documents tab is the only secondary tab that has a backing page in
	// this module. The historical 'contact', 'note' and 'agenda' tabs were
	// scaffolded by ModuleBuilder but never implemented and the dead links
	// generated production "Failed to open stream" warnings; they have been
	// removed.
	require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
	require_once DOL_DOCUMENT_ROOT.'/core/class/link.class.php';
	$upload_dir = $conf->smartauth->dir_output."/smartauthdevices/".dol_sanitizeFileName($object->ref);
	$nbFiles = count(dol_dir_list($upload_dir, 'files', 0, '', array('(\.meta|_preview.*\.png)$')));
	$nbLinks = Link::count($db, $object->element, $object->id);
	$head[$h][0] = dol_buildpath("/smartauth/smartauthdevices_document.php", 1).'?id='.$object->id;
	$head[$h][1] = $langs->trans('Documents');
	if (($nbFiles + $nbLinks) > 0) {
		$head[$h][1] .= '<span class="badge marginleftonlyshort">'.($nbFiles + $nbLinks).'</span>';
	}
	$head[$h][2] = 'document';
	$h++;

	// Show more tabs from modules
	// Entries must be declared in modules descriptor with line
	//$this->tabs = array(
	//	'entity:+tabname:Title:@smartauth:/smartauth/mypage.php?id=__ID__'
	//); // to add new tab
	//$this->tabs = array(
	//	'entity:-tabname:Title:@smartauth:/smartauth/mypage.php?id=__ID__'
	//); // to remove a tab
	complete_head_from_modules($conf, $langs, $object, $head, $h, 'smartauthdevices@smartauth');

	complete_head_from_modules($conf, $langs, $object, $head, $h, 'smartauthdevices@smartauth', 'remove');

	return $head;
}

/**
 * May $user open the device $deviceId? The row must belong to a visible
 * entity, and to $user unless $user is an admin. Read from the table: fetch()
 * loads by rowid without entity clause, and the class disables its entity
 * field when multicompany is off.
 *
 * @param DoliDB $db       Database handler
 * @param User   $user     User opening the device
 * @param int    $deviceId Row id of llx_smartauth_devices
 * @return bool
 */
function smartauthDevicesUserCanAccess($db, $user, $deviceId)
{
	$sql = "SELECT entity, fk_user_creat FROM ".MAIN_DB_PREFIX."smartauth_devices WHERE rowid = ".((int) $deviceId);
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog('[SmartAuth] smartauthdevices: access check failed on device '.((int) $deviceId).': '.$db->lasterror(), LOG_ERR);
		return false;
	}
	$obj = $db->fetch_object($resql);
	if (!$obj) {
		return false;
	}

	$allowedEntities = array_map('intval', explode(',', getEntity('smartauthdevices')));
	if (!in_array((int) $obj->entity, $allowedEntities, true)) {
		dol_syslog('[SmartAuth] smartauthdevices: cross-entity access refused on device '.((int) $deviceId).' (user '.((int) $user->id).')', LOG_WARNING);
		return false;
	}
	if (empty($user->admin) && (int) $obj->fk_user_creat !== (int) $user->id) {
		dol_syslog('[SmartAuth] smartauthdevices: device '.((int) $deviceId).' of user '.((int) $obj->fk_user_creat).' refused to user '.((int) $user->id), LOG_WARNING);
		return false;
	}
	return true;
}
