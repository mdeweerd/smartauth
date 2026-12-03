<?php

/**
 * Copyright (c) 2025 Eric Seigne <eric.seigne@cap-rel.fr>
 * Copyright (c) 2025 Paolo Debaisieux <paolo.debaisieux@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace SmartAuth\DolibarrMapping;


class dmHelper
{
	/** @var array<string, mixed> */
	private $listOfForeignKeys = [];

	/** @var int Maximum depth for FK resolution to prevent infinite recursion */
	private static $FK_MAX_DEPTH = 2;

	/** @var int Current recursion depth for FK resolution */
	private static $fkRecursionDepth = 0;

	//dolibarr < - > application mapping for main attributes
	/** @var array<string, mixed> */
	private $_mappingAttributes = [
		'name' 				=> 'name',
		'type' 				=> 'type',
		'label' 			=> 'label',
		'placeholder' 		=> 'placeholder',
		'help' 				=> 'help',
		'picto' 			=> 'icon',
		'default' 			=> 'defaultValue',
		'copytoclipboard' 	=> 'hasCopyButton',
		'notnull' 			=> 'required',
		'noteditable' 		=> 'readOnly',
		'disabled' 			=> 'disabled',
		'visible' 			=> 'visible',
		'length' 			=> 'max',
		'position' 			=> 'position',
		'rows' 				=> 'rows',
		'options' 			=> 'options',
		'logo'				=> 'logo',
		// 'prefix' => 'prefix',
		// 'suffix' => 'suffix',
		// 'typeVariant' => 'typeVariant',
		// 'pattern' => 'pattern',
		// 'min' => 'min',
		// 'max' => 'max',
		// 'step' => 'step',
		// 'rows' => 'rows',
		// 'multiple' => 'multiple',
		// 'accept' => 'accept'
	];

	//dolibarr < - > application mapping for extrafields attributes
	/** @var array<string, mixed> */
	private $_mappingExtrafieldsAttributes = [
		'type' 				=> 'type',
		'label' 			=> 'label',
		'placeholder' 		=> 'placeholder',
		'help' 				=> 'help',
		'picto' 			=> 'icon',
		'default' 			=> 'defaultValue',
		'copytoclipboard' 	=> 'hasCopyButton',
		'required' 			=> 'required',
		'noteditable' 		=> 'readOnly',
		// Dolibarr stores an extrafield's visibility in the "list" column
		// (ExtraFields::fetch_name_optionals_label populates attributes[elem]['list'],
		// never ['visible']). Map it through _customFilterAttributeList so a field
		// flagged "Not visible" (list=0) is delivered hidden to the app.
		'list' 				=> 'visible',
		'size' 				=> 'max',
		'pos' 				=> 'position',
		'options' 			=> 'options',
		// 'prefix' => 'prefix',
		// 'suffix' => 'suffix',
		// 'typeVariant' => 'typeVariant',
		// 'pattern' => 'pattern',
		// 'min' => 'min',
		// 'max' => 'max',
		// 'step' => 'step',
		// 'rows' => 'rows',
		// 'multiple' => 'multiple',
		// 'accept' => 'accept'
	];

	// smartmaker add new soft of objects type : photo, audio, video, files and signs
	/** @var array<string, mixed> */
	// "smartlistphoto_" is a list of annotated photos (smartcommon
	// AnnotatedPhotosUploader): its settings (maximum...) are not in its name
	// but in llx_smartauth_fieldconfig, cf \SmartAuth\Api\FieldConfigHelper.
	public $smartNewObjectsTypes = ['smartphoto_' => 'photos', 'smartaudio_' => 'audios', 'smartvideo_' => 'videos', 'smartfile_' => 'files', 'smartsignature_' => 'signature', 'smartlistphoto_' => 'listphotos'];


	/**
	 * Filter attribute type integer
	 *
	 * @param   string  $str  dolibarr "type" string, "integer:Class:path" form included
	 *
	 * @return  array         filtered attribute descriptor
	 */
	private function _customFilterAttributeTypeInteger($str)
	{
		global $db;
		// dol_syslog("[SmartAuth] propertiesFilter > _customFilterAttributeTypeInteger call with $str");
		$ret = [];
		$tab = explode(":", $str);
		if (isset($tab[2])) {
			// Prevent infinite recursion on circular FK references
			if (self::$fkRecursionDepth >= self::$FK_MAX_DEPTH) {
				$ret = ['type' => 'integer'];
				return $ret;
			}

			$dolmapclass = __NAMESPACE__ . "\\dm" . $tab[1];
			// dol_syslog("[SmartAuth] propertiesFilter >>> _customFilterAttributeTypeInteger try to call $dolmapclass");
			if (class_exists($dolmapclass, true)) {
				dol_include_once('/' . ltrim($tab[2], '/'));
				self::$fkRecursionDepth++;
				try {
					$dm = new $dolmapclass();
					$ret = $dm->objectDesc();
					$ret->type = $dm->objectType();
				} finally {
					self::$fkRecursionDepth--;
				}
			}
		}
		return $ret;
	}

	/** @var array Per-process cache of resolved sellist options (table|label|value|where -> result). */
	private static $sellistCache = [];

	/**
	 * Whether a sellist descriptor may be resolved and published: no table
	 * holding secrets (constants, OAuth and SmartAuth tokens, sessions), no
	 * column named like a secret, and an extra WHERE that is a plain
	 * condition (no statement separator, comment, subquery or UNION).
	 *
	 * Dolibarr lets a filter hold a subquery written with the $SEL$
	 * placeholder. With $allowSelPlaceholder, such a subquery is accepted
	 * (still without separator, comment, UNION or a table holding secrets);
	 * a SELECT written literally never is.
	 *
	 * @param   string  $table
	 * @param   string  $labelCol
	 * @param   string  $valueCol
	 * @param   string  $extraWhere
	 * @param   bool    $allowSelPlaceholder
	 * @return  bool
	 */
	public static function sellistDescriptorIsSafe($table, $labelCol, $valueCol, $extraWhere, $allowSelPlaceholder = false)
	{
		$secretTable = '/^(const|oauth_|smartauth_|user_param|session)/i';
		if (preg_match($secretTable, $table)) {
			return false;
		}
		$secretCol = '/(pass|api_?key|token|secret|salt|otp|hash|cookie)/i';
		if (preg_match($secretCol, $labelCol) || preg_match($secretCol, $valueCol)) {
			return false;
		}
		if ($extraWhere === '') {
			return true;
		}
		if ($allowSelPlaceholder) {
			// A subquery may only read a table that holds no secret.
			if (preg_match('/\b(\w*_)?(const|user_param|session)\b|oauth_|smartauth_/i', $extraWhere)) {
				return false;
			}
			$extraWhere = str_replace('$SEL$', '', $extraWhere);
		}
		if (preg_match('/(;|--|#|\/\*|\*\/)/', $extraWhere)) {
			return false;
		}
		if (preg_match('/\b(select|union|sleep|benchmark|into|load_file|information_schema|pg_sleep|outfile)\b/i', $extraWhere)) {
			return false;
		}
		return !preg_match($secretCol, $extraWhere);
	}

	/**
	 * Filter attribute type list of selection.
	 *
	 * Dolibarr declares such fields with a colon-separated descriptor:
	 *   sellist:<table>:<labelCol>:<valueCol>[:<parentField>[:<extraWhere>]]
	 * for example:
	 *   sellist:c_payment_term:libelle:rowid
	 *   sellist:c_paiement:libelle:id::active=1
	 *
	 * We resolve the descriptor into a concrete options array
	 *   [{label, value}, ...]
	 * so the front does not have to round-trip again. The result is cached
	 * per (table|labelCol|valueCol|extraWhere) for the lifetime of the PHP
	 * request: each $cacheDesc boot of a mapper would otherwise re-issue
	 * the same SELECT for c_currencies / c_paiement / etc.
	 *
	 * Identifiers (table + columns) are validated against [A-Za-z0-9_] so
	 * the values cannot escape the FROM/SELECT context. The extra WHERE
	 * fragment is only applied when it does NOT contain '$' (Dolibarr's
	 * placeholder convention for parent-driven filters which we cannot
	 * resolve at describe time).
	 *
	 * @param   string  $str  Raw type descriptor coming from $object->fields.
	 * @return  array         {type:'select', options:[{label,value},...]}
	 */
	private function _customFilterAttributeTypeSellist($str)
	{
		global $db, $langs;

		$tab = explode(':', $str);
		if (count($tab) < 3) {
			return ['type' => 'select', 'options' => []];
		}

		$table = isset($tab[1]) ? trim($tab[1]) : '';
		$labelCol = isset($tab[2]) ? trim($tab[2]) : '';
		$valueCol = isset($tab[3]) ? trim($tab[3]) : 'rowid';

		if ($labelCol === '') $labelCol = 'label';
		if ($valueCol === '') $valueCol = 'rowid';

		// Optional extra WHERE clause: tab index 5 by Dolibarr convention.
		// Skip when it references a placeholder ($ID$, $SEL$, ...).
		$extraWhere = '';
		if (isset($tab[5]) && trim($tab[5]) !== '' && strpos($tab[5], '$') === false) {
			$extraWhere = trim($tab[5]);
		}

		// Validate identifiers to prevent SQL injection through descriptor.
		$identRx = '/^[A-Za-z0-9_]+$/';
		if (
			$table === ''
			|| !preg_match($identRx, $table)
			|| !preg_match($identRx, $labelCol)
			|| !preg_match($identRx, $valueCol)
		) {
			dol_syslog("[SmartAuth] _customFilterAttributeTypeSellist invalid identifier in '$str'", LOG_WARNING);
			return ['type' => 'select', 'options' => []];
		}

		// The descriptor may come from data a module imported (a schema of a
		// catalog), not only from an extrafield an admin declared: its options
		// are published to the client. Never read a secret column or a table
		// holding secrets, and never run a filter that is more than a plain
		// condition.
		if (!self::sellistDescriptorIsSafe($table, $labelCol, $valueCol, $extraWhere)) {
			dol_syslog("[SmartAuth] _customFilterAttributeTypeSellist refused descriptor '" . dol_trunc($str, 120) . "' (sensitive table or column, or unsafe filter)", LOG_WARNING);
			return ['type' => 'select', 'options' => []];
		}

		$cacheKey = $table . '|' . $labelCol . '|' . $valueCol . '|' . $extraWhere;
		if (isset(self::$sellistCache[$cacheKey])) {
			return self::$sellistCache[$cacheKey];
		}

		// Most c_* tables expose an `active` column. We attempt the filtered
		// query first; on failure fall back to an unfiltered one so a missing
		// `active` column does not silently empty the picker.
		$baseSelect = 'SELECT ' . $valueCol . ' as v, ' . $labelCol . ' as l FROM ' . MAIN_DB_PREFIX . $table;
		$orderBy = ' ORDER BY ' . $labelCol;
		$limit = ' LIMIT 500';

		$sqlActive = $baseSelect . ' WHERE active = 1' . ($extraWhere !== '' ? ' AND (' . $extraWhere . ')' : '') . $orderBy . $limit;
		$resql = $db->query($sqlActive);
		if (!$resql) {
			$sqlPlain = $baseSelect . ($extraWhere !== '' ? ' WHERE (' . $extraWhere . ')' : '') . $orderBy . $limit;
			$resql = $db->query($sqlPlain);
			if (!$resql) {
				dol_syslog("[SmartAuth] _customFilterAttributeTypeSellist SQL failed for '$str': " . $db->lasterror(), LOG_WARNING);
				$ret = ['type' => 'select', 'options' => []];
				self::$sellistCache[$cacheKey] = $ret;
				return $ret;
			}
		}

		$options = [];
		while ($obj = $db->fetch_object($resql)) {
			$rawLabel = (string) ($obj->l ?? '');
			// Many c_* libelle fields ARE the human label already; for those
			// where the column carries a translation key (e.g. "RECEP"),
			// transnoentities() returns the localized string when the key is
			// known and otherwise echoes the input verbatim.
			$translated = is_object($langs) ? $langs->transnoentities($rawLabel) : $rawLabel;
			$options[] = [
				'label' => $translated,
				'value' => $obj->v,
			];
		}
		$db->free($resql);

		$ret = ['type' => 'select', 'options' => $options];
		self::$sellistCache[$cacheKey] = $ret;
		return $ret;
	}


	/**
	 * Filter attribute type list of selection
	 *
	 * @param   mixed  $arr  raw dolibarr option list, only arrays carry options
	 *
	 * @return  array        filtered attribute descriptor
	 */
	private function _customFilterAttributeOptions($arr)
	{
		$localDebug = false;

		$ret = [];
		if (\is_array($arr)) {
			foreach ($arr as $k => $v) {
				$ret['options'][] = [
					'label'	=> $v,
					'value' => $k
				];
			}
		} else {
			if ($localDebug) dol_syslog("[SmartAuth] propertiesFilter > _customFilterAttributeOptions input arr is not an array " . json_encode($arr));
		}
		if ($localDebug) dol_syslog("[SmartAuth] propertiesFilter > _customFilterAttributeOptions return " . json_encode($ret));
		return $ret;
	}

	/**
	 * custom filter on type field
	 * ex: integer:Fichinter:fichinter/class/fichinter.class.php:0
	 *     varchar(30)
	 *     ...
	 *
	 * @param   string  $str  dolibarr "type" string
	 *
	 * @return  array         filtered attribute descriptor
	 */
	private function _customFilterAttributeType($str)
	{
		// print "<p>Call _customFilterAttributeType for $str</p>";
		$tab = explode(":", $str);
		$ret['type'] = $tab[0];

		if (count($tab) > 1) {
			$specialFilter = "_customFilterAttributeType" . ucfirst(strtolower($ret['type']));
			if (is_callable([$this, $specialFilter])) {
				return call_user_func([$this, $specialFilter], $str);
			}
		}

		//special cases
		//varchar(w) -> varchar
		//double(x,y) -> double
		if (strpos($ret['type'], "(") !== false) {
			if (preg_match("/(\w+)\(([^)]+)\)/", $ret['type'], $st) && isset($st[1])) {
				$ret['type'] = $st[1];
				$ret['max'] = $st[2];
			}
		} else {
			switch ($ret['type']) {
				case "int":
				case "integer":
					$ret['type'] = "int";
					break;
				case "double":
				case "real":
				case "price":
					$ret['type'] = "float";
					break;
				case "checkbox":
					$ret['type'] = "boolean";
					$ret['typeVariant'] = 'switch';
					break;
				case "radio":
					$ret['type'] = "boolean";
					$ret['typeVariant'] = 'radio';
					break;
				case "mail":
					$ret['type'] = "email";
					break;
				case "phone":
					$ret['type'] = "phoneNumber";
					break;
				case "sellist":
					$ret['type'] = "select";
					break;
				case "chkbxlst":
					$ret['type'] = "check";
					$ret['typeVariant'] = 'checkbox';
					$ret['multiple'] = true;
					break;
				case "ip":
					$ret['type'] = "varchar";
					break;
				case "text":
					$ret['type'] = "text";
					break;
				default:
					// $ret['type'] = "";
					break;
			}
		}
		return $ret;
	}


	/**
	 * convert dolibarr visible code to smart* values
	 *
	 *	0=Not visible
	 *	1=Visible on list and create/update/view forms
	 *	2=Visible on list only
	 *	3=Visible on create/update/view form only (not list)
	 *	4=Visible on list and update/view form only (not create).
	 *	5=Visible on list and view only (not create/not update).
	 *	Using a negative value means field is not shown by default on list but can be selected for viewing)
	 *
	 * @param   mixed  $val  the raw dolibarr visibility code (0..5 or negative)
	 *
	 * @return  array        ['visible' => [...contexts]]
	 */
	public function _customFilterAttributeVisible($val)
	{
		//dolibarr values -> smart* values
		$dolmap = [
			0 => [],
			1 => ["create", "update", "read"],
			2 => ["read"],
			3 => ["create", "update", "read"],
			4 => ["update", "read"],
			5 => ["read"],
		];
		$ret['visible'] = $dolmap[abs($val ?? 0)];
		return $ret;
	}

	/**
	 * Extrafields carry their visibility in the Dolibarr "list" column (not
	 * "visible", which only exists on object property descriptors). The
	 * extrafields mapping routes "list" here; reuse the exact same dolibarr
	 * visibility-code conversion as object attributes.
	 *
	 * @param   mixed  $val  the raw "list" column value (0..5 or negative)
	 * @return  array        ['visible' => [...contexts]]
	 */
	public function _customFilterAttributeList($val)
	{
		return $this->_customFilterAttributeVisible($val);
	}

	/**
	 * Intentional extension point for the 'contacts' attribute. Returns an
	 * empty array on purpose: the default mapping ($ret[$key] = $val) is
	 * suppressed because raw Dolibarr contact lists must NOT leak into the
	 * API payload through propertiesFilter / extrafieldsFilter. When a
	 * module needs to expose contacts, it should override this method in a
	 * dm* subclass and return a well-shaped {contacts: [...]} array.
	 *
	 * Returning [] (instead of null) is required: callers iterate the
	 * result with foreach, and PHP 8+ raises a TypeError on foreach(null).
	 * Do not remove this stub without auditing every dm* subclass that
	 * could declare a 'contacts' attribute.
	 *
	 * @param   mixed  $val  Raw Dolibarr value (ignored at this layer).
	 * @return  array        Empty by default; subclasses may override.
	 */
	public function _customFilterAttributeContacts($val)
	{
		return [];
	}

	/**
	 * filter all dolibarr properties to make beautifull objects
	 * definitions for smart app
	 *
	 * @param   array        $input           dolibarr field definition
	 * @param   string|null  $dolikey         key name "dolibarr side"
	 * @param   string|null  $frontkey        key name "front / react side"
	 * @param   array|null   $parentOverride  parent field definitions overriding $input
	 *
	 * @return  array                         filtered definition for the front
	 */
	public function propertiesFilter($input, $dolikey = null, $frontkey = null, $parentOverride = null)
	{
		global $langs;

		$localDebug = false;

		// Preload the Dolibarr translation namespaces that ship the bulk of
		// $object->fields[*]['label'] keys we surface to the front. Without
		// these, labels like PaymentTerm / PaymentMode / BankAccount /
		// Currency / DateStart / Author bubble up untranslated through
		// transnoentities() -- yielding an English-looking PWA.
		// The cost is incremental: loadLangs is idempotent and Dolibarr
		// caches each file after the first call.
		$langs->loadLangs(array('companies', 'main', 'bills', 'compta', 'banks', 'projects', 'commercial', 'products', 'stocks', 'orders', 'admin'));

		if ($localDebug) dol_syslog("[SmartAuth] call propertiesFilter on $dolikey / $frontkey for input " . json_encode($input));
		// if($localDebug) dol_syslog("[SmartAuth] call propertiesFilter on $dolikey / $frontkey for parentOverride " . json_encode($parentOverride));
		$ret = [];
		$type = $label = '';

		//optim
		$useParentOverride = false;
		if (null !== $parentOverride && isset($parentOverride[$dolikey]) && is_array($parentOverride[$dolikey])) {
			$useParentOverride = true;
		}

		if (is_array($input)) {
			foreach ($input as $key => $val) {
				if ($localDebug) dol_syslog("[SmartAuth] propertiesFilter apply on $key -> $val");
				if (!in_array($key, array_keys($this->_mappingAttributes))) {
					if ($localDebug) dol_syslog("[SmartAuth] propertiesFilter not in array, continue");
					continue;
				}
				//use in priority settings from parentFieldsOverride
				if ($useParentOverride && in_array($key, array_keys($parentOverride[$dolikey]))) {
					if ($localDebug) dol_syslog("[SmartAuth] propertiesFilter use parent override and key in parent override then parentOverride value to use is " . $parentOverride[$dolikey][$key] . ", instead of dolibarr default value = $val");
					$val = $parentOverride[$dolikey][$key];
				}
				if ($key == "label") {
					$ret[$key] = $langs->transnoentities($val);
					if ($localDebug) dol_syslog("[SmartAuth] propertiesFilter on label, translated it to " . $ret[$key]);
					continue;
				}
				if ($key == "help") {
					$ret[$key] = $langs->transnoentities($val);
					if ($localDebug) dol_syslog("[SmartAuth] propertiesFilter on help, translated it to " . $ret[$key]);
					continue;
				}
				//try to call a private function like _customFilterAttributeXXXXXXX (XXXX last part is dynamic)
				$specialFilter = "_customFilterAttribute" . ucfirst($key);
				if (is_callable([$this, $specialFilter])) {
					if ($localDebug) dol_syslog("[SmartAuth] propertiesFilter specialFilter is callable ...");
					$r = call_user_func([$this, $specialFilter], $val);
					// if($localDebug) dol_syslog("[SmartAuth] call propertiesFilter via customfilterattribute for $key:$val :: $specialFilter, returns " . json_encode($r));
					// if($localDebug) dol_syslog("[SmartAuth] add _listOfForeignKeys $dolikey || $val");

					if (isset($r->type) && !isset($this->listOfForeignKeys[$dolikey])) {
						$this->listOfForeignKeys[$dolikey] = $val;
					}
					foreach ($r as $k => $v) {
						$ret[$k] = $v;
					}
				} else {
					if ($localDebug) dol_syslog("[SmartAuth] propertiesFilter at least use front key name ...");
					//use front key name from correspondance table mapping
					if (isset($this->_mappingAttributes[$key])) {
						$frontkey = $this->_mappingAttributes[$key];
						$ret[$frontkey] = $val;
					}
				}
			}
		}

		//then what about values defined into parentFieldsOverride if the key is not in main field object definition ?
		//for example required is not defined into Fichinter duree fields and we need to set it for our app
		if ($useParentOverride) {
			foreach ($parentOverride[$dolikey] as $key => $val) {
				if (!isset($ret[$key])) {
					$specialFilter = "_customFilterAttribute" . ucfirst($key);
					if (is_callable([$this, $specialFilter])) {
						$r = call_user_func([$this, $specialFilter], $val);
						if (isset($r->type) && !isset($this->listOfForeignKeys[$dolikey])) {
							$this->listOfForeignKeys[$dolikey] = $val;
						}
						foreach ($r as $k => $v) {
							$ret[$k] = $v;
						}
					} else {
						$ret[$key] = $val;
					}
				}
			}
		}

		return $ret;
	}


	/**
	 * filter all dolibarr extrafields to make beautifull objects front side
	 * definitions for smart app
	 *
	 * @param   string        $objectElement  dolibarr element owning the extrafields
	 * @param   string        $dolikey        key name "dolibarr side"
	 * @param   string        $frontkey       key name "front / react side"
	 * @param   \ExtraFields  $extrafields    loaded extrafield definitions
	 *
	 * @return  array                         filtered definition for the front
	 */
	public function extrafieldsFilter($objectElement, $dolikey, $frontkey, $extrafields)
	{
		global $langs;
		$localDebug = false;

		if ($localDebug) dol_syslog("[SmartAuth] dmHelper generic extrafieldsFilter element=$objectElement, dolikey=$dolikey, frontkey=$frontkey, extrafields=" . json_encode($extrafields));
		//TODO mapping + RO/RW
		$ret = [];

		foreach ($this->_mappingExtrafieldsAttributes as $dolattr => $appattr) {
			// ExtraFields::fetch_name_optionals_label() only populates a
			// subset of dolattr keys. Optional ones (placeholder, picto,
			// copytoclipboard, ...) may be absent, so guard the lookup
			// rather than emit "Undefined array key" warnings.
			$attrBucket = $extrafields->attributes[$objectElement][$dolattr] ?? [];
			$val = $attrBucket[str_replace('options_', '', $dolikey)] ?? null;
			if ($localDebug) dol_syslog("[SmartAuth] dmHelper dolikey=$dolikey, generic dolattr=$dolattr, appattr=$appattr, val=" . (is_scalar($val) ? $val : json_encode($val)));
			if ($localDebug) dol_syslog("[SmartAuth] dmHelper dolikey=$dolikey, generic extrafieldsFilter search in extrafields->attributes[" . $objectElement . "][" . $dolattr . "][" . $dolikey . "]");
			if ($localDebug) dol_syslog("[SmartAuth] dmHelper dolikey=$dolikey, generic : " . json_encode($attrBucket));
			// if(empty($val)) {
			// 	continue;
			// }
			if (in_array($dolattr, ["label", "help"]) && is_string($val)) {
				// print "<p> pour $objectElement  / $dolikey :: $dolattr :: $appattr == " . json_encode($val) . "</p>";
				$ret[$appattr] = $langs->transnoentities($val);
				continue;
			}

			//extrafields use "enabled", all dolibarr objects "disabled"
			if ($dolattr == "enabled") {
				$ret['disabled'] = !($val);
				continue;
			}

			//extrafields use "required" as int or 'int' dolibarr side -> as bool for front
			if ($dolattr == "required") {
				$ret['required'] = boolval($val);
				continue;
			}

			//try to call a private function like _customFilterAttributeXXXXXXX (XXXX last part is dynamic)
			$specialFilter = "_customFilterAttribute" . ucfirst($dolattr);
			if ($localDebug) dol_syslog("[SmartAuth] dmHelper dolikey=$dolikey generic extrafieldsFilter will call $specialFilter and val=$val");

			if (is_callable([$this, $specialFilter])) {
				$r = call_user_func([$this, $specialFilter], $val);
				foreach ($r as $k => $v) {
					$ret[$k] = $v;
				}
				// $ret[$appattr] = $r;
			} else {
			}
		}

		$this->_describeStaticListExtrafield($ret, $objectElement, str_replace('options_', '', $dolikey), $extrafields);

		//new type(not yet available into dolibarr core)
		//for that the solution is to use a special prefix for fields like "smartphoto_"
		//then we convert it into application type like doc :
		//https://inligit.fr/cap-rel/dolibarr/plugin-smartinterventions/-/wikis/home
		foreach ($this->smartNewObjectsTypes as $dolside => $appside) {
			if ($localDebug) dol_syslog("[SmartAuth] extrafieldsFilter special new object type");
			if (substr($dolikey, 0, strlen($dolside)) == $dolside) {
				$ret['type'] = $appside;
				// Respect the admin-configured visibility (todo l.31). The standard
				// attribute loop above already mapped the extrafield 'visible' code
				// into $ret['visible'] (e.g. 0 -> [] = hidden everywhere). Only fall
				// back to the "visible in every context" default when NO visible
				// attribute is declared at all, so a field explicitly set to
				// "not visible" stays hidden on the app instead of being forced on.
				$rawVisible = $extrafields->attributes[$objectElement]['list'][str_replace('options_', '', $dolikey)] ?? null;
				if ($rawVisible === null || $rawVisible === '') {
					$ret['visible'] = ["create", "update", "read"];
				}
				if ($dolside == "smartphoto_" || $dolside == "smartlistphoto_") {
					//add options
					$co = new \stdClass();
					$co->maxWidth = (int) $this->_getCacheValue('photo', 'width', 1024);
					$co->maxHeight = (int) $this->_getCacheValue('photo', 'height', 1024);
					$co->quality = (int) $this->_getCacheValue('photo', 'quality', 90);
					$ret['compressOptions'] = $co;
				}
				if ($dolside == "smartlistphoto_") {
					// The field settings, edited on the SmartAuth setup page.
					$ret['multiple'] = true;
					$ret['max'] = \SmartAuth\Api\FieldConfigHelper::get($objectElement, $dolikey)['max'];
				}
			}
		}

		// print " pour $objectElement  / $dolikey :: " . json_encode($extrafields->attributes[$objectElement]['label'][$dolikey]);
		$ret['is_extrafield'] = true;
		return $ret;
	}

	/**
	 * Choices of an extrafield whose values come from a fixed list typed by the
	 * administrator: select (one value), radio (one value) and checkbox
	 * (several values). Dolibarr keeps that list in
	 * attributes[elem]['param'][name]['options'] (key => label), which the
	 * generic attribute loop never reads: such a field reached the app
	 * without any choice, and radio / checkbox as a yes / no switch.
	 *
	 * @param   array<string, mixed>  $ret            Descriptor being built, completed in place.
	 * @param   string                $objectElement  Extrafield element (fichinter, societe...).
	 * @param   string                $name           Extrafield name, without the options_ prefix.
	 * @param   \ExtraFields          $extrafields    Loaded extrafields.
	 * @return  void
	 */
	private function _describeStaticListExtrafield(array &$ret, $objectElement, $name, $extrafields)
	{
		global $langs;

		$rawType = (string) ($extrafields->attributes[$objectElement]['type'][$name] ?? '');
		if (!in_array($rawType, array('select', 'radio', 'checkbox'), true)) {
			return;
		}

		$choices = $extrafields->attributes[$objectElement]['param'][$name]['options'] ?? null;
		$ret['options'] = array();
		if (is_array($choices)) {
			foreach ($choices as $key => $label) {
				if ((string) $key === '') {
					continue;
				}
				$ret['options'][] = array(
					'label' => is_string($label) && $label !== '' ? $langs->transnoentities($label) : (string) $key,
					'value' => (string) $key,
				);
			}
		}
		if (count($ret['options']) === 0) {
			dol_syslog("[SmartAuth] dmHelper extrafield $objectElement.$name ($rawType) has no choice in its param, sent without options", LOG_WARNING);
		}

		if ($rawType === 'radio') {
			$ret['type'] = 'select';
			unset($ret['typeVariant']);
		} elseif ($rawType === 'checkbox') {
			$ret['type'] = 'check';
			$ret['typeVariant'] = 'checkbox';
			$ret['multiple'] = true;
		}
	}

	/**
	 * access to listOfForeignKeys
	 */
	public function getListOfForeignKeys()
	{
		return $this->listOfForeignKeys;
	}

	/**
	 * get cache value for $key
	 * @return  [type]            [return description]
	 * @param string $key Cache bucket name
	 * @param string $property Key inside the bucket
	 * @param mixed $default Value returned when the key is absent
	 */
	private function _getCacheValue($key, $property, $default)
	{
		global $conf;
		if (isset($conf->cache['smartmakers'][$key][$property])) {
			$default = $conf->cache['smartmakers'][$key][$property];
		}
		return $default;
	}

	/**
	 * set values to cache object
	 *
	 * @param   int  $maxWidth   max width in pixels
	 * @param   int  $maxHeight  max height in pixels, -1 to keep the ratio
	 * @param   int  $quality    jpeg quality, 0 to 100
	 *
	 * @return  void
	 */
	public function setGlobalMaxImageSize($maxWidth, $maxHeight = -1, $quality = 90)
	{
		global $conf;
		$conf->cache['smartmakers']['photo']['maxWidth']  = (int) $maxWidth;
		$conf->cache['smartmakers']['photo']['maxHeight'] = (int) $maxHeight;
		$conf->cache['smartmakers']['photo']['quality']   = (int) $quality;
	}
}
