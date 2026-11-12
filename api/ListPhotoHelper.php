<?php

/**
 * ListPhotoHelper.php
 *
 * Storage rules of the photo list fields: "smartlistphoto_<name>"
 * extrafields, described to the PWA as type "listphotos" (smartcommon
 * AnnotatedPhotosUploader, one annotator per photo).
 *
 * Same storage as a "smartphoto_<name>" field, one file per photo:
 *
 *   - each photo is a file of the object directory, with its llx_ecm_files
 *     row, named "options_smartlistphoto_<name>-<uid>.<ext>". Ref-free, like
 *     the smartphoto_ files, so the name survives the PROV -> final ref
 *     rename at validation;
 *   - <uid> is minted by the PWA at capture time (stable offline, before any
 *     upload) and is the photo identity: add / remove / order operations,
 *     annotation keys ("smartlistphoto_<name>/<uid>");
 *   - the display order is llx_ecm_files.position;
 *   - the extrafield column only keeps a summary (the photo count) for the
 *     native Dolibarr card and lists. The files are the source of truth: a
 *     list in a varchar column would be bounded and could drift from them.
 *
 * Read side: dmTrait::fieldFilterValueSmartListPhoto() publishes the list of
 * a field to the PWA, like fieldFilterValueSmartPhoto() for a single photo.
 * Write side: the module that owns the object consumes the uploads (as for
 * smartphoto_) with the naming, ordering and deletion primitives below, and
 * the maximum of FieldConfigHelper.
 *
 * Copyright (c) 2026 Solauv
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

namespace SmartAuth\Api;

/**
 * Storage rules of the photo list fields (smartlistphoto_<name>).
 */
class ListPhotoHelper
{
	/**
	 * Extrafield name prefix of a photo list field. No existing prefix is a
	 * prefix of it, and it is the prefix of none ("smartphoto_" compares its
	 * 11 chars, here "smartlistph").
	 */
	const PREFIX = 'smartlistphoto_';

	/**
	 * Photo list extrafield name, without "options_".
	 */
	const NAME_REGEX = '/^smartlistphoto_[A-Za-z0-9_]+$/';

	/**
	 * Stored file name; group 1 is the field, group 2 the uid.
	 */
	const BASENAME_REGEX = '/^options_(smartlistphoto_[A-Za-z0-9_]+)-([A-Za-z0-9]{6,64})\.[A-Za-z0-9]+$/';

	/**
	 * Tell whether an extrafield is a photo list field.
	 *
	 * @param mixed $name Extrafield name, with or without the "options_" prefix
	 * @return bool
	 */
	public static function isField($name): bool
	{
		if (!is_string($name) || $name === '') {
			return false;
		}
		if (strncmp($name, 'options_', 8) === 0) {
			$name = substr($name, 8);
		}
		return preg_match(self::NAME_REGEX, $name) === 1;
	}

	/**
	 * Validate a photo uid sent by the PWA. Alphanumeric only: no "-" nor
	 * "_", so the uid can never be confused with the field name inside a
	 * stored file name.
	 *
	 * @param mixed $uid Raw uid from the payload
	 * @return string|null The uid, or null when invalid
	 */
	public static function cleanUid($uid)
	{
		if (!is_string($uid) || !preg_match('/^[A-Za-z0-9]{6,64}$/', $uid)) {
			return null;
		}
		return $uid;
	}

	/**
	 * Stored file name of a photo, without its extension.
	 *
	 * @param string $field Bare extrafield name (smartlistphoto_x)
	 * @param string $uid   Photo uid, already validated
	 * @return string
	 */
	public static function basename($field, $uid): string
	{
		return 'options_' . $field . '-' . $uid;
	}

	/**
	 * Field and uid of a stored file name.
	 *
	 * @param mixed $basename File name with its extension
	 * @return array{field: string, uid: string}|null
	 */
	public static function parseBasename($basename)
	{
		if (!is_string($basename) || !preg_match(self::BASENAME_REGEX, $basename, $m)) {
			return null;
		}
		return ['field' => $m[1], 'uid' => $m[2]];
	}

	/**
	 * Key of a photo in the "annotations" map exchanged with the PWA. Single
	 * photo fields keep their bare key (smartphoto_x).
	 *
	 * @param string $field Bare extrafield name (smartlistphoto_x)
	 * @param string $uid   Photo uid
	 * @return string
	 */
	public static function annotationKey($field, $uid): string
	{
		return $field . '/' . $uid;
	}

	/**
	 * Photos of every list field of an object, in display order (position,
	 * then upload order). One query for all the fields.
	 *
	 * Each photo carries what the PWA needs to stream the binary through
	 * GET file/{element}/{parentid}/{ref} (the real llx_ecm_files.ref).
	 * "filepath" is for the server only (deletion): strip it before
	 * publishing.
	 *
	 * @param \DoliDB $db       Database handler
	 * @param string  $element  llx_ecm_files.src_object_type, i.e. the object's
	 *                          table_element (fichinter, projet, socpeople...),
	 *                          not its element (project, contact...)
	 * @param int     $objectId llx_ecm_files.src_object_id
	 * @return array<string, list<array<string, mixed>>> field name => photos (absent when none)
	 */
	public static function listForObject($db, $element, $objectId): array
	{
		global $conf;

		$out = [];
		$objectId = (int) $objectId;
		if ($objectId <= 0 || !is_string($element) || $element === '') {
			return $out;
		}

		$sql = "SELECT t.rowid, t.ref, t.filename, t.filepath, t.cover, t.description, t.position";
		$sql .= " FROM " . MAIN_DB_PREFIX . "ecm_files as t";
		$sql .= " WHERE t.src_object_id = " . $objectId;
		$sql .= " AND t.src_object_type = '" . $db->escape($element) . "'";
		$sql .= " AND t.entity = " . ((int) ($conf->entity ?? 1));
		$sql .= " AND t.filename LIKE 'options_smartlistphoto%'";
		$sql .= " ORDER BY t.position ASC, t.rowid ASC";

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] ListPhotoHelper::listForObject - SQL error for $element #$objectId: " . $db->lasterror(), LOG_ERR);
			return $out;
		}
		while ($obj = $db->fetch_object($resql)) {
			$parsed = self::parseBasename((string) $obj->filename);
			if ($parsed === null) {
				continue;
			}
			$out[$parsed['field']][] = [
				'uid' => $parsed['uid'],
				'ecmfile_id' => (int) $obj->rowid,
				'ref' => (string) $obj->ref,
				'filename' => (string) $obj->filename,
				'filepath' => (string) $obj->filepath,
				'title' => (string) ($obj->cover ?? ''),
				'description' => (string) ($obj->description ?? ''),
				'position' => (int) $obj->position,
				'element' => $element,
				'parentid' => $objectId,
			];
		}
		$db->free($resql);

		return $out;
	}

	/**
	 * Set the display position of a photo.
	 *
	 * @param \DoliDB $db       Database handler
	 * @param int     $ecmId    llx_ecm_files rowid
	 * @param int     $objectId Owning object (guards against a foreign row)
	 * @param int     $position New position (1-based)
	 * @param string  $element  Owning object type (llx_ecm_files.src_object_type,
	 *                          as for listForObject()): when given, a row of
	 *                          another object type sharing the same id is not
	 *                          touched
	 * @return bool
	 */
	public static function setPosition($db, $ecmId, $objectId, $position, $element = ''): bool
	{
		$sql = "UPDATE " . MAIN_DB_PREFIX . "ecm_files SET position = " . ((int) $position);
		$sql .= " WHERE rowid = " . ((int) $ecmId) . " AND src_object_id = " . ((int) $objectId);
		if (is_string($element) && $element !== '') {
			$sql .= " AND src_object_type = '" . $db->escape($element) . "'";
		}
		if (!$db->query($sql)) {
			dol_syslog("[SmartAuth] ListPhotoHelper::setPosition - ecmfile #" . ((int) $ecmId) . ": " . $db->lasterror(), LOG_ERR);
			return false;
		}
		return true;
	}

	/**
	 * Delete one photo: its llx_ecm_files row and that row's extrafields (the
	 * annotations live in the "smartmaker_annotations" extrafield of the
	 * ecmfile), then the file and its thumbnails.
	 *
	 * The row and its annotations go first, together (EcmFiles::delete() runs
	 * them in one transaction): when that fails nothing is changed and the
	 * photo stays listed with its annotations, so a caller can keep what
	 * depends on it. Once the row is gone, a file that cannot be deleted is
	 * left alone on disk and logged: the photo itself is deleted.
	 *
	 * The caller must have checked that the photo belongs to the object (it
	 * comes from listForObject() for that object).
	 *
	 * @param \DoliDB               $db    Database handler
	 * @param \User                 $user  User performing the deletion
	 * @param array<string, mixed>  $photo One entry of listForObject()
	 * @return bool                        true when the photo is deleted, false when it is left untouched
	 */
	public static function delete($db, $user, array $photo): bool
	{
		require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
		require_once DOL_DOCUMENT_ROOT . '/ecm/class/ecmfiles.class.php';

		$ecmId = (int) ($photo['ecmfile_id'] ?? 0);
		$filename = (string) ($photo['filename'] ?? '');
		$filepath = (string) ($photo['filepath'] ?? '');
		if ($ecmId <= 0 || self::parseBasename($filename) === null || $filepath === '') {
			dol_syslog("[SmartAuth] ListPhotoHelper::delete - invalid photo entry (ecmfile #$ecmId, '$filename')", LOG_WARNING);
			return false;
		}
		// filepath comes from llx_ecm_files and is relative to DOL_DATA_ROOT:
		// refuse anything that could climb out of it.
		if (strpos($filepath, '..') !== false) {
			dol_syslog("[SmartAuth] ListPhotoHelper::delete - refused filepath '$filepath' for ecmfile #$ecmId", LOG_ERR);
			return false;
		}
		$dirAbs = DOL_DATA_ROOT . '/' . $filepath;
		$abs = $dirAbs . '/' . $filename;

		$ecm = new \EcmFiles($db);
		$found = $ecm->fetch($ecmId);
		if ($found < 0) {
			dol_syslog("[SmartAuth] ListPhotoHelper::delete - cannot read ecmfile #$ecmId, photo left untouched", LOG_ERR);
			return false;
		}
		if ($found > 0 && $ecm->delete($user) < 0) {
			$msg = is_array($ecm->errors) ? implode(' | ', $ecm->errors) : (string) $ecm->error;
			dol_syslog("[SmartAuth] ListPhotoHelper::delete - cannot delete ecmfile #$ecmId, photo left untouched: $msg", LOG_ERR);
			return false;
		}

		if (file_exists($abs) && !dol_delete_file($abs, 0, 0, 0, null, false, 0)) {
			dol_syslog("[SmartAuth] ListPhotoHelper::delete - ecmfile #$ecmId deleted but its file $abs could not be, left on disk", LOG_ERR);
		}
		// Thumbnails written by vignette() (_small, _mini).
		$noext = pathinfo($filename, PATHINFO_FILENAME);
		$ext = pathinfo($filename, PATHINFO_EXTENSION);
		foreach (['_small', '_mini'] as $suffix) {
			$thumb = $dirAbs . '/thumbs/' . $noext . $suffix . '.' . $ext;
			if (file_exists($thumb) && !dol_delete_file($thumb, 0, 0, 0, null, false, 0)) {
				dol_syslog("[SmartAuth] ListPhotoHelper::delete - cannot delete thumbnail $thumb", LOG_WARNING);
			}
		}

		return true;
	}
}
