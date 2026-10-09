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

-- Indexes and unique constraint for llx_smartauth_push_subscriptions.
-- The endpoint UNIQUE index uses a 500-char prefix (endpoint is TEXT). The
-- UPSERT logic does an explicit SELECT-then-INSERT/UPDATE and does NOT rely on
-- ON DUPLICATE KEY, so correctness does not depend on this index being created
-- (relevant on SQLite, which ignores the prefix length).
CREATE UNIQUE INDEX uk_push_endpoint ON llx_smartauth_push_subscriptions (endpoint(500));
CREATE INDEX idx_push_subject_user ON llx_smartauth_push_subscriptions (subject_type, fk_user);
CREATE INDEX idx_push_subject_account ON llx_smartauth_push_subscriptions (subject_type, fk_societe_account);
CREATE INDEX idx_push_subject_member ON llx_smartauth_push_subscriptions (subject_type, fk_adherent);
CREATE INDEX idx_push_fk_device ON llx_smartauth_push_subscriptions (fk_device);
CREATE INDEX idx_push_entity ON llx_smartauth_push_subscriptions (entity);
CREATE INDEX idx_push_status ON llx_smartauth_push_subscriptions (status);
