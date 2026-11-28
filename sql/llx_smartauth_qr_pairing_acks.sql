-- Copyright (C) 2026 Solauv
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.

-- =============================================================================
-- Table llx_smartauth_qr_pairing_acks
--
-- A device of a user acknowledged the notice of a device paired for him by
-- someone else (llx_smartauth_qr_pairings.fk_user_initiator). The notice
-- disappears from that device only: whoever paired the device, who holds it,
-- must not be able to clear it from the user's other devices.
-- No entity column: an acknowledgement belongs to a pairing (fk_pairing ->
-- llx_smartauth_qr_pairings, deleted with it) and is only ever looked up for
-- the user of that pairing; the notice is about his account, whatever the
-- entity of his session.
-- =============================================================================
CREATE TABLE llx_smartauth_qr_pairing_acks (
    rowid               INTEGER AUTO_INCREMENT PRIMARY KEY NOT NULL,
    fk_pairing          INTEGER NOT NULL,
    fk_device           INTEGER NOT NULL,
    datec               DATETIME NOT NULL
) ENGINE=innodb;
