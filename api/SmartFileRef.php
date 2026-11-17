<?php

/**
 * SmartFileRef.php
 *
 * Private reference of a document (llx_ecm_files row) handed to API clients.
 *
 * The API used to hand out, and create when missing, the `share` column of
 * llx_ecm_files. In Dolibarr that column is the PUBLIC share link:
 * document.php?hashp=<share> serves the file without any login (NOLOGIN), so
 * listing the documents of an object through the API published all of them,
 * without expiry. The API now hands out this reference instead: it only
 * designates the row, it opens nothing by itself (every download through the
 * API still checks the caller's rights), and it is never written to the
 * database.
 *
 * Format: "sa" + ecm rowid + "x" + 24 hex characters of an HMAC-SHA256 of the
 * rowid and the entity. Letters and digits only, so the routes and the
 * sanitizers that accepted a share hash (file/{hash}, ?q=) accept it as is.
 * The key is SMARTAUTH_JWT_KEY, the same for every consumer module: a
 * reference read through the API of one module downloads through another.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Api;

dol_include_once('/smartauth/api/JwtKeyHelper.php');

class SmartFileRef
{
    private const PREFIX = 'sa';
    private const MAC_LENGTH = 24;

    /**
     * Reference of an ecm_files row of an entity.
     *
     * @param int $ecmId  llx_ecm_files rowid
     * @param int $entity Entity of the row
     * @return string '' when the row id is not valid
     */
    public static function forEcmId(int $ecmId, int $entity): string
    {
        if ($ecmId <= 0) {
            return '';
        }
        return self::PREFIX . $ecmId . 'x' . self::mac($ecmId, $entity);
    }

    /**
     * Whether a value has the shape of a reference (and not of a share hash).
     *
     * @param string $value
     * @return bool
     */
    public static function looksLikeRef(string $value): bool
    {
        return (bool) preg_match('/^' . self::PREFIX . '[1-9][0-9]*x[0-9a-f]{' . self::MAC_LENGTH . '}$/', $value);
    }

    /**
     * Row id designated by a reference, for the given entity.
     *
     * @param string $ref    Reference sent back by the client
     * @param int    $entity Entity of the caller
     * @return int|null The ecm_files rowid, null when the reference is not a
     *                  valid one for this entity
     */
    public static function parse(string $ref, int $entity): ?int
    {
        if (!preg_match('/^' . self::PREFIX . '([1-9][0-9]*)x([0-9a-f]{' . self::MAC_LENGTH . '})$/', $ref, $m)) {
            return null;
        }
        $ecmId = (int) $m[1];
        if (!hash_equals(self::mac($ecmId, $entity), $m[2])) {
            dol_syslog('[SmartAuth] SmartFileRef: reference refused, bad signature for ecm id ' . $ecmId . ' in entity ' . $entity, LOG_WARNING);
            return null;
        }
        return $ecmId;
    }

    /**
     * @param int $ecmId
     * @param int $entity
     * @return string
     */
    private static function mac(int $ecmId, int $entity): string
    {
        $key = JwtKeyHelper::getKey('smartauth');
        return substr(hash_hmac('sha256', 'ecm_files:' . $ecmId . ':' . $entity, $key), 0, self::MAC_LENGTH);
    }
}
