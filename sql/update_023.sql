-- Migration: QR pairing of a device for another user.
--
-- fk_user_initiator records the Dolibarr user who generated and confirmed the
-- QR when it is not the user the device is paired for (an admin with the
-- "pairforothers" permission), initiator_label his name and login at that
-- time. fk_device is the llx_smartauth_devices row the tokens of such a
-- pairing were issued for, device_info that device described from its browser:
-- every OTHER device of the user is told about it until it acknowledges the
-- notice (llx_smartauth_qr_pairing_acks, created from its own file).
ALTER TABLE llx_smartauth_qr_pairings ADD COLUMN fk_user_initiator INTEGER NULL;
ALTER TABLE llx_smartauth_qr_pairings ADD COLUMN initiator_label VARCHAR(255) NULL;
ALTER TABLE llx_smartauth_qr_pairings ADD COLUMN fk_device INTEGER NULL;
ALTER TABLE llx_smartauth_qr_pairings ADD COLUMN device_info VARCHAR(128) NULL;
