-- Copyright (C) 2025 Eric Seigne <eric.seigne@cap-rel.fr>
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see https://www.gnu.org/licenses/.

-- Table for tombstones (tracking deleted objects for sync)
CREATE TABLE llx_smartauth_sync_tombstones (
    rowid INTEGER AUTO_INCREMENT PRIMARY KEY NOT NULL,
    table_name VARCHAR(64) NOT NULL,
    object_id INTEGER NOT NULL,
    deleted_at DATETIME NOT NULL,
    deleted_by INTEGER DEFAULT NULL, -- fk_user who deleted
    entity INTEGER DEFAULT NULL, -- Entity of the deleted row, NULL when its table has no entity column
    parent_table VARCHAR(64) DEFAULT NULL, -- For cascade: parent table name
    parent_id INTEGER DEFAULT NULL -- For cascade: parent object id
) ENGINE=innodb;
