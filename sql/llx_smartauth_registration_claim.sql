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

-- =============================================================================
-- Table: llx_smartauth_registration_claim
-- Short-lived claim on an e-mail address while a self-service registration
-- runs: its unique index serialises two registrations of the same address,
-- which the check-then-create of RegistrationService could not do alone
-- (llx_societe_account has no unique key on the login). The row is deleted
-- at the end of the registration.
-- =============================================================================
CREATE TABLE llx_smartauth_registration_claim (
    rowid       INTEGER AUTO_INCREMENT PRIMARY KEY NOT NULL,
    entity      INTEGER DEFAULT 1 NOT NULL,
    email_key   VARCHAR(255) NOT NULL,
    datec       DATETIME NOT NULL
) ENGINE=innodb;
