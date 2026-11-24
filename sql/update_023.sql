-- Migration: QR pairing of a device for another user.
--
-- fk_user_initiator records the Dolibarr user who generated and confirmed the
-- QR when it is not the user the device is paired for (an admin with the
-- "pairforothers" permission). notice_ack_at is set once that user has seen,
-- on one of his other devices, the notice that a device was added to his
-- account. fk_device is the llx_smartauth_devices row the tokens of such a
-- pairing were issued for: that device is never told about itself, nor allowed
-- to acknowledge the notice.
ALTER TABLE llx_smartauth_qr_pairings ADD COLUMN fk_user_initiator INTEGER NULL;
ALTER TABLE llx_smartauth_qr_pairings ADD COLUMN notice_ack_at DATETIME NULL;
ALTER TABLE llx_smartauth_qr_pairings ADD COLUMN fk_device INTEGER NULL;
