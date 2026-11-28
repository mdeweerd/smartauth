<?php
/**
 * DeviceNoticeController.php
 *
 * Notices of the devices added to a user's account by someone else.
 *
 * An admin with the "pairforothers" permission may pair a device for a user
 * from the QR code of his user card (user_tab.php), e.g. to equip technicians
 * who have neither password nor e-mail. A password change is noticed (the old
 * one stops working), a device silently added is not: so every device of the
 * user, except the one just paired, is told about it at its next
 * synchronisation until that device acknowledges it.
 *
 *   GET  /account/device-notices            notices not yet acknowledged on this device
 *   POST /account/device-notices/{id}/ack   acknowledge one notice on this device
 *
 * Both routes are JWT-protected and operate on the authenticated user only;
 * the device asking is the one its token was issued for (jwt_device_id, from
 * the signed JWT, not from a header of the client). Each device acknowledges
 * for itself: whoever paired a device, and holds it with the user's session,
 * cannot clear the notice from the user's other devices.
 *
 * Copyright (C) 2026 Solauv
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

namespace SmartAuth\Api\Account;

dol_include_once('/smartauth/class/smartauthqrpairing.class.php');

use SmartAuthQrPairing;

/**
 * Lists and acknowledges the notices of the devices paired for the
 * authenticated user by someone else (see the file header).
 */
class DeviceNoticeController
{
    /**
     * @var \DoliDB|null
     */
    private $injectedDb;

    /**
     * @param \DoliDB $db Database handle
     */
    public function __construct($db = null)
    {
        $this->injectedDb = $db;
    }

    /**
     * @api {get} /account/device-notices Devices added to the account by someone else, not yet acknowledged
     *
     * 200: { notices: [{ id, device_label, paired_by, paired_at }] }, paired_at
     * in unix seconds: the notices this device has not acknowledged, whatever
     * the entity of the session. The device asking never gets the notice of
     * its own pairing. device_label is the browser and system of the device
     * at the scan, paired_by the name and login of who paired it at that time.
     *
     * @param array<string, mixed> $payload Request payload
     * @return array{0: array<string, mixed>, 1: int}
     */
    public function index($payload)
    {
        $userId = $this->resolveUserId($payload);
        if ($userId <= 0) {
            return [['error' => 'unauthorized'], 401];
        }
        $db = $this->resolveDb();
        $repo = new SmartAuthQrPairing($db);
        $notices = $repo->listPendingNotices($userId, (int) ($payload['jwt_device_id'] ?? 0));

        // A browser not recognised, or a pairing recorded without its
        // initiator's name: never an empty name in the message of the notice.
        global $langs;
        $langs->load('smartauth@smartauth');
        $result = [];
        foreach ($notices as $notice) {
            $result[] = [
                'id' => $notice['id'],
                'device_label' => $notice['device_label'] !== '' ? $notice['device_label'] : $langs->transnoentities('QrPairNoticeUnknownDevice'),
                'paired_by' => $notice['paired_by'] !== '' ? $notice['paired_by'] : $langs->transnoentities('QrPairNoticeUnknownUser'),
                'paired_at' => $notice['paired_at'] !== null ? (int) $db->jdate($notice['paired_at']) : null,
            ];
        }

        return [['notices' => $result], 200];
    }

    /**
     * @api {post} /account/device-notices/{id}/ack Acknowledge a notice
     *
     * 200: { ok: true }: the notice disappears from this device only. 404
     * when the id is not a notice pending on this device for the
     * authenticated user (unknown, someone else's, already acknowledged here,
     * or the device the notice is about).
     *
     * @param array<string, mixed> $payload Request payload
     * @return array{0: array<string, mixed>, 1: int}
     */
    public function acknowledge($payload)
    {
        $userId = $this->resolveUserId($payload);
        if ($userId <= 0) {
            return [['error' => 'unauthorized'], 401];
        }
        $noticeId = (int) ($payload['id'] ?? 0);
        if ($noticeId <= 0) {
            return [['error' => 'invalid_id'], 400];
        }
        $repo = new SmartAuthQrPairing($this->resolveDb());
        if (!$repo->acknowledgeNotice($noticeId, $userId, (int) ($payload['jwt_device_id'] ?? 0))) {
            return [['error' => 'notice_not_found'], 404];
        }
        return [['ok' => true], 200];
    }

    /**
     * @param mixed $payload Request payload
     * @return int
     */
    private function resolveUserId($payload): int
    {
        if (!is_array($payload)) {
            return 0;
        }
        if (!empty($payload['user']) && is_object($payload['user']) && !empty($payload['user']->id)) {
            return (int) $payload['user']->id;
        }
        return (int) ($payload['user_id'] ?? 0);
    }

    /**
     * @return \DoliDB
     */
    private function resolveDb()
    {
        if ($this->injectedDb !== null) {
            return $this->injectedDb;
        }
        global $db;
        return $db;
    }
}
