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

-- =============================================================================
-- Indexes and Foreign Keys for OAuth2/OIDC Tables
-- =============================================================================

-- -----------------------------------------------------------------------------
-- llx_smartauth_oauth_clients
-- -----------------------------------------------------------------------------
CREATE UNIQUE INDEX uk_client_id ON llx_smartauth_oauth_clients (client_id);
CREATE INDEX idx_smartauth_oauth_clients_entity ON llx_smartauth_oauth_clients (entity);
CREATE INDEX idx_smartauth_oauth_clients_status ON llx_smartauth_oauth_clients (status);
CREATE INDEX idx_oauth_clients_service_user ON llx_smartauth_oauth_clients (fk_service_user);

-- -----------------------------------------------------------------------------
-- llx_smartauth_oauth_codes
-- -----------------------------------------------------------------------------
CREATE UNIQUE INDEX uk_code_hash ON llx_smartauth_oauth_codes (code_hash);
CREATE INDEX idx_smartauth_oauth_codes_fk_client ON llx_smartauth_oauth_codes (fk_client);
CREATE INDEX idx_smartauth_oauth_codes_fk_user ON llx_smartauth_oauth_codes (fk_user);
CREATE INDEX idx_smartauth_oauth_codes_expires ON llx_smartauth_oauth_codes (expires_at);
ALTER TABLE llx_smartauth_oauth_codes ADD CONSTRAINT fk_oauth_code_client FOREIGN KEY (fk_client) REFERENCES llx_smartauth_oauth_clients(rowid) ON DELETE CASCADE;
-- NO foreign key on fk_user: an external subject writes the sentinel 0 there
-- (see llx_smartauth_email_validation.key.sql for the full rationale, and
-- sql/update_016.sql for the migration of existing installs).

-- -----------------------------------------------------------------------------
-- llx_smartauth_oauth_tokens
-- -----------------------------------------------------------------------------
CREATE UNIQUE INDEX uk_token_hash ON llx_smartauth_oauth_tokens (token_hash);
CREATE INDEX idx_smartauth_oauth_tokens_fk_client ON llx_smartauth_oauth_tokens (fk_client);
CREATE INDEX idx_smartauth_oauth_tokens_fk_user ON llx_smartauth_oauth_tokens (fk_user);
CREATE INDEX idx_token_type ON llx_smartauth_oauth_tokens (token_type);
CREATE INDEX idx_smartauth_oauth_tokens_expires ON llx_smartauth_oauth_tokens (expires_at);
CREATE INDEX idx_jti ON llx_smartauth_oauth_tokens (jti);
ALTER TABLE llx_smartauth_oauth_tokens ADD CONSTRAINT fk_oauth_token_client FOREIGN KEY (fk_client) REFERENCES llx_smartauth_oauth_clients(rowid) ON DELETE CASCADE;
-- NO foreign key on fk_user: sentinel 0 for external subjects, cf update_016.sql.

-- -----------------------------------------------------------------------------
-- llx_smartauth_oauth_consents
-- -----------------------------------------------------------------------------
CREATE UNIQUE INDEX uk_client_user ON llx_smartauth_oauth_consents (fk_client, fk_user, entity);
CREATE INDEX idx_smartauth_oauth_consents_fk_user ON llx_smartauth_oauth_consents (fk_user);
ALTER TABLE llx_smartauth_oauth_consents ADD CONSTRAINT fk_oauth_consent_client FOREIGN KEY (fk_client) REFERENCES llx_smartauth_oauth_clients(rowid) ON DELETE CASCADE;
-- NO foreign key on fk_user: sentinel 0 for external subjects, cf update_016.sql.
