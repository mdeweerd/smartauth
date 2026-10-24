-- Copyright (C) 2026 Solauv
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
-- Table: llx_smartauth_fieldconfig
--
-- Settings of the PWA fields whose Dolibarr extrafield cannot carry them,
-- e.g. the maximum number of photos of a "smartlistphoto_<name>" field. The
-- extrafield name only says what the field stores (media type, list); the
-- settings live here so they can change after the field was created, without
-- recreating it nor migrating its data. One row per field of an element.
--
-- Read by dmHelper when it describes the field to the PWA, through
-- SmartAuth\Api\FieldConfigHelper, which merges the row with the defaults of
-- the field type: a field without row works with those defaults.
-- Edited on the SmartAuth setup page (admin/fieldconfig.php), which every PWA
-- module links to from its own setup.
-- =============================================================================
CREATE TABLE llx_smartauth_fieldconfig (
    rowid               INTEGER AUTO_INCREMENT PRIMARY KEY NOT NULL,
    entity              INTEGER DEFAULT 1 NOT NULL,
    element             VARCHAR(64) NOT NULL,   -- extrafields element, e.g. fichinter
    field               VARCHAR(64) NOT NULL,   -- extrafield name, without options_
    params              TEXT NULL,              -- JSON object, e.g. {"max":15}
    fk_user_modif       INTEGER NULL,
    tms                 TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
