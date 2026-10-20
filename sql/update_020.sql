-- Migration: record the object type of a sync conflict, not only its table.
--
-- A type registered by a module (smartmaker_registerSyncableObjects) may share
-- its table with another type: the table alone no longer tells which mapper,
-- writable fields and rights apply when the conflict is resolved, and the PWA
-- had to guess the type from its own records. NULL on rows recorded before.
ALTER TABLE llx_smartauth_sync_conflicts ADD COLUMN object_type VARCHAR(64) NULL DEFAULT NULL;
