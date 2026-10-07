-- Add service user for client_credentials grant (M2M authentication)
ALTER TABLE llx_smartauth_oauth_clients ADD COLUMN fk_service_user INTEGER NULL AFTER refresh_token_lifetime;
