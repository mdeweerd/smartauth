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

-- Table for sync conflicts requiring resolution
-- No entity column: reached through its sync client (fk_client), see
-- llx_smartauth_sync_clients.sql.
CREATE TABLE llx_smartauth_sync_conflicts (
    rowid INTEGER AUTO_INCREMENT PRIMARY KEY NOT NULL,
    fk_client INTEGER NOT NULL,
    table_name VARCHAR(64) NOT NULL,
    object_type VARCHAR(64) DEFAULT NULL, -- registry type (thirdparty...): several types may share a table
    object_id INTEGER NOT NULL,
    client_data TEXT NOT NULL, -- JSON: client version of the data
    server_data TEXT NOT NULL, -- JSON: server version of the data
    client_tms DATETIME NOT NULL,
    server_tms DATETIME NOT NULL,
    field_conflicts TEXT DEFAULT NULL, -- JSON: list of conflicting fields with both values
    status VARCHAR(16) DEFAULT 'pending' NOT NULL, -- pending, resolved, dismissed
    resolution VARCHAR(16) DEFAULT NULL, -- client, server, merged
    resolved_data TEXT DEFAULT NULL, -- JSON: final merged data if resolution=merged
    resolved_at DATETIME DEFAULT NULL,
    resolved_by INTEGER DEFAULT NULL, -- fk_user who resolved
    date_creation DATETIME NOT NULL,
    tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
