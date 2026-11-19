-- Migration: room for a real MIME type in the request log.
--
-- content_type was written "json" on every row, photos and documents included.
-- It now carries the type actually sent (application/json, image/jpeg,
-- application/pdf...), and an office document type is longer than 20 chars.
ALTER TABLE llx_smartauth_logs MODIFY COLUMN content_type VARCHAR(128);
