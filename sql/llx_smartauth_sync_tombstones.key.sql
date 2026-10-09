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

CREATE INDEX idx_smartauth_sync_tombstones_table_object ON llx_smartauth_sync_tombstones (table_name, object_id);
CREATE INDEX idx_deleted_at ON llx_smartauth_sync_tombstones (deleted_at);
CREATE INDEX idx_parent ON llx_smartauth_sync_tombstones (parent_table, parent_id);
