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

require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';

class dmUser extends dmBase
{
	use dmTrait;

	/** @var string */
	protected $type = "object";
	protected $dolibarrClassName = 'User';

	// Dolibarr field => Front field
	// See documentation/api-naming-convention.md
	protected $listOfPublishedFields = [
		'rowid'             => 'id',
		'login'             => 'login',
		'lastname'          => 'lastname',
		'firstname'         => 'firstname',
		'gender'            => 'gender',
		'civility_code'     => 'civility',
		'email'             => 'email',
		'office_phone'      => 'phone',
		'user_mobile'       => 'mobile',
		'job'               => 'job_title',
		'address'           => 'address',
		'zip'               => 'zip',
		'town'              => 'city',
		'state_id'          => 'state',
		'country_id'        => 'country',
		'datec'             => 'created_at',
		'statut'            => 'status',
	];

	// Allowlist for importMappedData() (Dolibarr field names).
	// See documentation/SPEC_A_WRITABLEFIELDS.md.
	// 'login', 'pass*', 'admin', 'rights_*', 'statut' excluded (sensitive / state machine).
	protected $writableFields = [
		'civility_code',
		'lastname',
		'firstname',
		'gender',
		'email',
		'office_phone',
		'user_mobile',
		'job',
		'address',
		'zip',
		'town',
		'state_id',
		'country_id',
	];

	/**
	 * object constructor
	 *
	 * @return  [type]  [return description]
	 */
	public function __construct()
	{
		$this->boot();
	}
}
