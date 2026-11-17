<?php

/**
 * smartauthobjecttraits.class.php
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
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

/**
 * fetchAll() of the module objects, filtered on their declared fields only.
 */
trait SmartAuthFetchAllTrait
{
	/**
	 * Load the records matching $filter.
	 *
	 * Filter keys are fields of $this->fields, bare or prefixed with "t.".
	 * Any other key is refused: it would be interpolated into the SQL.
	 * Values: integer fields accept a list ("1,2"), dates a timestamp, text
	 * an exact value or a LIKE pattern when it holds a "%".
	 *
	 * @param  string $sortorder  Sort order
	 * @param  string $sortfield  Sort field
	 * @param  int    $limit      Limit
	 * @param  int    $offset     Offset
	 * @param  array  $filter     Field => value
	 * @param  string $filtermode AND or OR
	 * @return array|int          Records keyed by id, -1 on error
	 */
	public function fetchAll($sortorder = '', $sortfield = '', $limit = 0, $offset = 0, array $filter = array(), $filtermode = 'AND')
	{
		$filtermode = strtoupper((string) $filtermode) === 'OR' ? 'OR' : 'AND';

		$sqlwhere = array();
		foreach ($filter as $key => $value) {
			$field = preg_replace('/^t\./', '', (string) $key);
			if ($field !== 'rowid' && !isset($this->fields[$field])) {
				$this->errors[] = 'Unknown filter key';
				dol_syslog("[SmartAuth] " . get_class($this) . "::fetchAll - refused filter key " . substr(json_encode((string) $key), 0, 100), LOG_WARNING);
				return -1;
			}
			$type = $field === 'rowid' ? 'integer' : (string) ($this->fields[$field]['type'] ?? '');
			$column = 't.' . $field;
			if (in_array($type, array('date', 'datetime', 'timestamp'), true)) {
				$sqlwhere[] = $column . " = '" . $this->db->idate($value) . "'";
			} elseif ($field === 'rowid') {
				$sqlwhere[] = $column . " = " . ((int) $value);
			} elseif (preg_match('/^(integer|int|smallint|tinyint|bigint|double|real|price)/', $type)) {
				// Numeric column: only numbers reach the IN list, whatever
				// the caller passed (a single value or a comma separated list).
				$numbers = array();
				foreach (explode(',', (string) $value) as $part) {
					$part = trim($part);
					if (is_numeric($part)) {
						$numbers[] = (string) (0 + $part);
					}
				}
				if (empty($numbers)) {
					$this->errors[] = 'Bad filter value';
					dol_syslog("[SmartAuth] " . get_class($this) . "::fetchAll - refused non numeric filter on " . $field, LOG_WARNING);
					return -1;
				}
				$sqlwhere[] = $column . " IN (" . implode(',', $numbers) . ")";
			} elseif (strpos((string) $value, '%') === false) {
				$sqlwhere[] = $column . " = '" . $this->db->escape((string) $value) . "'";
			} else {
				// The % of the pattern are wildcards on purpose: only escape quotes.
				$sqlwhere[] = $column . " LIKE '" . $this->db->escape((string) $value) . "'";
			}
		}

		$sql = "SELECT " . $this->getFieldList('t');
		$sql .= " FROM " . $this->db->prefix() . $this->table_element . " as t";
		if (isset($this->ismultientitymanaged) && $this->ismultientitymanaged == 1) {
			$sql .= " WHERE t.entity IN (" . getEntity($this->element) . ")";
		} else {
			$sql .= " WHERE 1 = 1";
		}
		if (count($sqlwhere) > 0) {
			$sql .= " AND (" . implode(" " . $filtermode . " ", $sqlwhere) . ")";
		}
		if (!empty($sortfield)) {
			$sql .= $this->db->order($sortfield, $sortorder);
		}
		if (!empty($limit)) {
			$sql .= $this->db->plimit($limit, $offset);
		}

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->errors[] = 'Error ' . $this->db->lasterror();
			dol_syslog("[SmartAuth] " . get_class($this) . "::fetchAll - " . implode(',', $this->errors), LOG_ERR);
			return -1;
		}

		$records = array();
		$num = $this->db->num_rows($resql);
		$max = $limit ? min($limit, $num) : $num;
		for ($i = 0; $i < $max; $i++) {
			$obj = $this->db->fetch_object($resql);
			$class = get_class($this);
			$record = new $class($this->db);
			$record->setVarsFromFetchObj($obj);
			$records[$record->id] = $record;
		}
		$this->db->free($resql);

		return $records;
	}
}

/**
 * The "scopes" column of the OAuth2 objects, a JSON list.
 */
trait SmartAuthScopesTrait
{
	/**
	 * @return string[] Scopes, empty when none or unreadable
	 */
	public function getScopesArray()
	{
		if (empty($this->scopes)) {
			return array();
		}
		if (is_array($this->scopes)) {
			return $this->scopes;
		}
		$decoded = json_decode($this->scopes, true);
		return is_array($decoded) ? $decoded : array();
	}

	/**
	 * @param string[] $scopes Scopes, duplicates dropped
	 * @return void
	 */
	public function setScopesArray(array $scopes)
	{
		$this->scopes = json_encode(array_values(array_unique($scopes)));
	}
}

/**
 * Status badge of the objects with draft / enabled / canceled states, and
 * the optional disabled state.
 */
trait SmartAuthStatusLabelTrait
{
	/**
	 * @param  int $status Status
	 * @param  int $mode   dolGetStatus() mode
	 * @return string      Badge
	 */
	public function LibStatut($status, $mode = 0)
	{
		// phpcs:enable
		$hasDisabled = defined('static::STATUS_DISABLED');
		if (empty($this->labelStatus) || empty($this->labelStatusShort)) {
			global $langs;
			$labels = array(
				static::STATUS_DRAFT => $langs->transnoentitiesnoconv('Draft'),
				static::STATUS_VALIDATED => $langs->transnoentitiesnoconv('Enabled'),
				static::STATUS_CANCELED => $langs->transnoentitiesnoconv('Disabled'),
			);
			if ($hasDisabled) {
				$labels[constant('static::STATUS_DISABLED')] = $langs->transnoentitiesnoconv('Disabled');
			}
			$this->labelStatus = $labels;
			$this->labelStatusShort = $labels;
		}

		$statusType = 'status' . $status;
		if ($status == static::STATUS_CANCELED) {
			$statusType = 'status6';
		}
		if ($hasDisabled && $status == constant('static::STATUS_DISABLED')) {
			$statusType = 'status9';
		}

		return dolGetStatus($this->labelStatus[$status], $this->labelStatusShort[$status], '', $statusType, $mode);
	}
}
