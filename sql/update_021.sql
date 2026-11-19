-- Migration: record who made a request and why it was refused.
--
-- The request log kept the HTTP status of a refusal but not its reason: the
-- router knows it ("Token expired", "Token revoked", "Invalid token
-- signature"...) and only its length reached the table, in bytes_sent. A user
-- bounced back to the login screen left nothing to diagnose. A refused request
-- has no token either, so the log could not tell whose session it was; login
-- and refresh rows had neither the token they issued nor the user.
--
-- Both nullable: rows written before this migration keep NULL.
ALTER TABLE llx_smartauth_logs ADD COLUMN fk_user INTEGER NULL DEFAULT NULL;
ALTER TABLE llx_smartauth_logs ADD COLUMN message VARCHAR(255) NULL DEFAULT NULL;
