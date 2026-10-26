<?php

/**
 * FieldConfigHelper.php
 *
 * Settings of the PWA fields whose extrafield name cannot carry them.
 *
 * A Dolibarr extrafield cannot be renamed, so its name only says what never
 * changes: what the field stores. "smartlistphoto_<name>" is a list of photos
 * (cf ListPhotoHelper). Everything that may change during the life of the
 * field (maximum number of photos today; minimum, size or format tomorrow)
 * lives in llx_smartauth_fieldconfig, one row per element + field, edited on
 * the SmartAuth setup page (admin/fieldconfig.php).
 *
 * SmartAuth is installed once per Dolibarr while several PWA modules may
 * show the same field: the setting belongs to the field, not to a PWA, so
 * every PWA applies the same rule. A PWA module only links the field (its own
 * "fields shown by the app" setup) and points to the SmartAuth page with
 * adminUrl().
 *
 * Read side, for dmHelper (description of the field to the PWA) and for the
 * module that stores the field (server-side enforcement):
 *
 *   use SmartAuth\Api\FieldConfigHelper;
 *
 *   $params = FieldConfigHelper::get('fichinter', 'smartlistphoto_avant');
 *   $max = $params['max'];
 *
 * A field without row, or a database where the table does not exist yet (the
 * module was updated but not reactivated), gets the defaults of its type.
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
 * Settings of the PWA fields, stored in llx_smartauth_fieldconfig.
 */
class FieldConfigHelper
{
	/**
	 * Table holding one settings row per element + field.
	 */
	const TABLE = 'smartauth_fieldconfig';

	/**
	 * Extrafield name prefixes whose fields have settings, with the defaults
	 * and bounds of each setting. A setting not listed here is ignored on
	 * read and on write.
	 *
	 * smartlistphoto_: the bound of "max" protects the phone (photos pending
	 * upload are kept on it) and the PDF (every photo is embedded in it).
	 */
	const TYPES = [
		ListPhotoHelper::PREFIX => [
			'max' => ['default' => 20, 'min' => 1, 'max' => 100],
		],
	];

	/**
	 * Per-request cache of the stored rows, keyed "entity|element|field".
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static $cache = [];

	/**
	 * Prefix of a field that has settings, or null.
	 *
	 * @param mixed $field Extrafield name, with or without the "options_" prefix
	 * @return string|null The prefix (a key of TYPES), or null
	 */
	public static function typeOf($field)
	{
		if (!is_string($field) || $field === '') {
			return null;
		}
		if (strncmp($field, 'options_', 8) === 0) {
			$field = substr($field, 8);
		}
		foreach (array_keys(self::TYPES) as $prefix) {
			if (strncmp($field, $prefix, strlen($prefix)) === 0 && strlen($field) > strlen($prefix)) {
				return $prefix;
			}
		}
		return null;
	}

	/**
	 * Defaults of every setting of a field type.
	 *
	 * @param string $type A key of TYPES
	 * @return array<string, mixed>
	 */
	public static function defaults($type): array
	{
		$out = [];
		foreach (self::TYPES[$type] ?? [] as $name => $rule) {
			$out[$name] = $rule['default'];
		}
		return $out;
	}

	/**
	 * Keep the known settings of a field type, bounded, and fill the missing
	 * ones with their default. Never fails: a wrong value falls back to the
	 * default, an out-of-bounds one is clamped.
	 *
	 * @param string $type   A key of TYPES
	 * @param mixed  $params Raw settings (decoded JSON row, posted form)
	 * @return array<string, mixed>
	 */
	public static function normalize($type, $params): array
	{
		$params = is_array($params) ? $params : [];
		$out = [];
		foreach (self::TYPES[$type] ?? [] as $name => $rule) {
			$value = $params[$name] ?? null;
			if (is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value)) {
				$value = (int) $value;
			}
			if (!is_int($value)) {
				$out[$name] = $rule['default'];
				continue;
			}
			$out[$name] = max($rule['min'], min($value, $rule['max']));
		}
		return $out;
	}

	/**
	 * Settings of a field: its stored row merged with the defaults of its
	 * type. Empty array for a field that has no settings (no known prefix).
	 *
	 * @param string $element Extrafields element (fichinter, societe...)
	 * @param string $field   Extrafield name, with or without the "options_" prefix
	 * @return array<string, mixed>
	 */
	public static function get($element, $field): array
	{
		global $conf, $db;

		$type = self::typeOf($field);
		if ($type === null) {
			return [];
		}
		if (!is_object($db)) {
			return self::defaults($type);
		}
		$field = self::bareName($field);
		$entity = (int) ($conf->entity ?? 1);
		$key = $entity . '|' . $element . '|' . $field;
		if (!array_key_exists($key, self::$cache)) {
			self::$cache[$key] = self::fetchRow($db, $entity, (string) $element, $field);
		}
		return self::normalize($type, self::$cache[$key]);
	}

	/**
	 * Save the settings of a field, normalized. Replaces the stored row.
	 *
	 * @param string $element Extrafields element
	 * @param string $field   Extrafield name, with or without the "options_" prefix
	 * @param mixed  $params  Raw settings
	 * @param int    $userId  User saving the settings
	 * @return bool           false when the field has no settings or on SQL error
	 */
	public static function set($element, $field, $params, $userId): bool
	{
		global $conf, $db;

		$type = self::typeOf($field);
		if ($type === null || !is_string($element) || !preg_match('/^[a-z0-9_]{1,64}$/', $element)) {
			dol_syslog("[SmartAuth] FieldConfigHelper::set - refused element=" . var_export($element, true) . " field=" . var_export($field, true), LOG_WARNING);
			return false;
		}
		$field = self::bareName($field);
		$entity = (int) ($conf->entity ?? 1);
		$clean = self::normalize($type, $params);

		$db->begin();
		$sql = "DELETE FROM " . MAIN_DB_PREFIX . self::TABLE;
		$sql .= " WHERE entity = " . $entity . " AND element = '" . $db->escape($element) . "' AND field = '" . $db->escape($field) . "'";
		$ok = (bool) $db->query($sql);
		if ($ok) {
			$sql = "INSERT INTO " . MAIN_DB_PREFIX . self::TABLE . " (entity, element, field, params, fk_user_modif)";
			$sql .= " VALUES (" . $entity . ", '" . $db->escape($element) . "', '" . $db->escape($field) . "', '" . $db->escape((string) json_encode($clean)) . "', " . ((int) $userId) . ")";
			$ok = (bool) $db->query($sql);
		}
		if (!$ok) {
			dol_syslog("[SmartAuth] FieldConfigHelper::set - cannot save $element.$field: " . $db->lasterror(), LOG_ERR);
			$db->rollback();
			return false;
		}
		$db->commit();
		self::$cache[$entity . '|' . $element . '|' . $field] = $clean;
		return true;
	}

	/**
	 * URL of the SmartAuth page that edits the settings of a field, for the
	 * setup page of a PWA module.
	 *
	 * @param string $element    Extrafields element
	 * @param string $field      Extrafield name, with or without the "options_" prefix
	 * @param string $backtopage Page to come back to (the module setup page)
	 * @return string
	 */
	public static function adminUrl($element, $field, $backtopage = ''): string
	{
		$url = dol_buildpath('/smartauth/admin/fieldconfig.php', 1);
		$url .= '?element=' . urlencode((string) $element) . '&field=' . urlencode(self::bareName($field));
		if ($backtopage !== '') {
			$url .= '&backtopage=' . urlencode($backtopage);
		}
		return $url;
	}

	/**
	 * Delete the settings of fields whose extrafield no longer exists, so a
	 * field created later under the same name starts from the defaults
	 * instead of inheriting the settings of the deleted one. Called by the
	 * SmartAuth scheduled job.
	 *
	 * @param \DoliDB $db Database handler
	 * @return int        Number of rows deleted, -1 on SQL error (missing
	 *                    table included: module updated but not reactivated)
	 */
	public static function deleteOrphans($db): int
	{
		$table = MAIN_DB_PREFIX . self::TABLE;
		$sql = "DELETE FROM " . $table;
		$sql .= " WHERE NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "extrafields as e";
		$sql .= " WHERE e.elementtype = " . $table . ".element";
		$sql .= " AND e.name = " . $table . ".field";
		$sql .= " AND e.entity IN (0, " . $table . ".entity))";
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog("[SmartAuth] FieldConfigHelper::deleteOrphans - " . $db->lasterror(), LOG_ERR);
			return -1;
		}
		self::$cache = [];
		return (int) $db->affected_rows($resql);
	}

	/**
	 * Forget the cached rows (tests, or after a bulk change).
	 *
	 * @return void
	 */
	public static function clearCache(): void
	{
		self::$cache = [];
	}

	/**
	 * Extrafield name without the "options_" prefix.
	 *
	 * @param mixed $field Extrafield name
	 * @return string
	 */
	private static function bareName($field): string
	{
		$field = (string) $field;
		return strncmp($field, 'options_', 8) === 0 ? substr($field, 8) : $field;
	}

	/**
	 * Stored settings of a field, decoded; empty array when there is none.
	 *
	 * @param \DoliDB $db      Database handler
	 * @param int     $entity  Current entity
	 * @param string  $element Extrafields element
	 * @param string  $field   Bare extrafield name
	 * @return array<string, mixed>
	 */
	private static function fetchRow($db, $entity, $element, $field): array
	{
		$sql = "SELECT params FROM " . MAIN_DB_PREFIX . self::TABLE;
		$sql .= " WHERE entity = " . ((int) $entity) . " AND element = '" . $db->escape($element) . "' AND field = '" . $db->escape($field) . "'";
		$resql = $db->query($sql);
		if (!$resql) {
			// Missing table: SmartAuth updated but not reactivated yet.
			dol_syslog("[SmartAuth] FieldConfigHelper - cannot read the settings of $element.$field, defaults used: " . $db->lasterror(), LOG_WARNING);
			return [];
		}
		$obj = $db->fetch_object($resql);
		$db->free($resql);
		if (!$obj || $obj->params === null || $obj->params === '') {
			return [];
		}
		$params = json_decode((string) $obj->params, true);
		return is_array($params) ? $params : [];
	}
}
