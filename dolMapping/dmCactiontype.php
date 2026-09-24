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

/**
 * Mapping for Dolibarr c_actioncomm dictionary -> API ActionType (Agenda event types)
 * Alias: dmCactioncomm (for backward compatibility)
 */
class dmCactiontype extends dmBase
{
	use dmTrait;

	/** @var string */
	protected $type = "dict";

	// Dolibarr field => Front field
	// See documentation/api-naming-convention.md
	protected $listOfPublishedFields = [
		'id'                => 'id',
		'code'              => 'code',
		'type'              => 'type',
		'libelle'           => 'label',
		'active'            => 'active',
		'color'             => 'color',
		'picto'             => 'icon',
		'position'          => 'position',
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

// Backward compatibility alias
class_alias('SmartAuth\DolibarrMapping\dmCactiontype', 'SmartAuth\DolibarrMapping\dmCactioncomm');
