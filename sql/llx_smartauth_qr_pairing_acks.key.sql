-- Copyright (C) 2026 Solauv
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.

-- =============================================================================
-- Indexes and Foreign Keys for llx_smartauth_qr_pairing_acks
-- =============================================================================
CREATE UNIQUE INDEX uk_qr_pairing_acks_pairing_device ON llx_smartauth_qr_pairing_acks (fk_pairing, fk_device);
ALTER TABLE llx_smartauth_qr_pairing_acks ADD CONSTRAINT fk_qr_pairing_acks_pairing FOREIGN KEY (fk_pairing) REFERENCES llx_smartauth_qr_pairings(rowid) ON DELETE CASCADE;
