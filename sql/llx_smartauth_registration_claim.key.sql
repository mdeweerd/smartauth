-- Copyright (C) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.

-- =============================================================================
-- Indexes for llx_smartauth_registration_claim
-- =============================================================================
ALTER TABLE llx_smartauth_registration_claim ADD UNIQUE INDEX uk_registration_claim_email (entity, email_key);
