-- Copyright (C) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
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

-- Indexes for llx_smartauth_push_logs.
CREATE INDEX idx_pushlog_subject ON llx_smartauth_push_logs (subject_type, fk_user);
CREATE INDEX idx_pushlog_subject_account ON llx_smartauth_push_logs (subject_type, fk_societe_account);
CREATE INDEX idx_pushlog_subject_member ON llx_smartauth_push_logs (subject_type, fk_adherent);
CREATE INDEX idx_pushlog_subscription ON llx_smartauth_push_logs (fk_subscription);
CREATE INDEX idx_pushlog_type ON llx_smartauth_push_logs (notification_type);
CREATE INDEX idx_pushlog_success ON llx_smartauth_push_logs (success);
CREATE INDEX idx_pushlog_entity ON llx_smartauth_push_logs (entity);
CREATE INDEX idx_pushlog_date ON llx_smartauth_push_logs (date_creation);
