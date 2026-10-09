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

CREATE INDEX idx_smartauth_sync_events_fk_client ON llx_smartauth_sync_events (fk_client);
CREATE INDEX idx_event_type ON llx_smartauth_sync_events (event_type);
CREATE INDEX idx_date_creation ON llx_smartauth_sync_events (date_creation);
CREATE INDEX idx_smartauth_sync_events_table_object ON llx_smartauth_sync_events (table_name, object_id);
