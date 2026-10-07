-- Copyright (C) 2023 Eric Seigne <eric.seigne@cap-rel.fr>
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


ALTER TABLE llx_smartauth_auth ADD INDEX idx_smartauth_auth_appuid (appuid);
-- Read on every authenticated request (token lookup, family and device checks, expiry)
ALTER TABLE llx_smartauth_auth ADD INDEX idx_smartauth_auth_fk_authid (fk_authid);
ALTER TABLE llx_smartauth_auth ADD INDEX idx_smartauth_auth_family_id (family_id);
ALTER TABLE llx_smartauth_auth ADD INDEX idx_smartauth_auth_fk_device_id (fk_device_id);
ALTER TABLE llx_smartauth_auth ADD INDEX idx_smartauth_auth_status (status);
ALTER TABLE llx_smartauth_auth ADD INDEX idx_smartauth_auth_date_eol (date_eol);
ALTER TABLE llx_smartauth_auth ADD CONSTRAINT llx_smartauth_auth_fk_user_creat FOREIGN KEY (fk_user_creat) REFERENCES llx_user(rowid);
ALTER TABLE llx_smartauth_auth ADD CONSTRAINT llx_smartauth_auth_fk_user_modif FOREIGN KEY (fk_user_modif) REFERENCES llx_user(rowid);

