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
 * synchronisation until the user acknowledges it.
 *
 *   GET  /account/device-notices            notices not yet acknowledged
 *   POST /account/device-notices/{id}/ack   acknowledge one notice
 *
 * Both routes are JWT-protected and operate on the authenticated user only;
 * the device asking is the one its token was issued for (jwt_device_id, from
 * the signed JWT, not from a header of the client). The device just paired
 * neither sees nor acknowledges its own notice: it is in the hands of whoever
 * paired it.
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
     * in unix seconds. The device asking never gets the notice of its own
     * pairing.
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
        $entity = (int) ($payload['entity'] ?? 1);
        $repo = new SmartAuthQrPairing($db);
        $notices = $repo->listPendingNotices($userId, (int) ($payload['jwt_device_id'] ?? 0), $entity);

        // A device with no name at all, or paired by a user deleted since:
        // never an empty name in the message of the notice.
        global $langs;
        $langs->load('smartauth@smartauth');
        $result = [];
        foreach ($notices as $notice) {
            $result[] = [
                'id' => $notice['id'],
                'device_label' => $notice['device_label'] !== '' ? $notice['device_label'] : $langs->transnoentities('QrPairNoticeUnnamedDevice'),
                'paired_by' => $notice['paired_by'] !== '' ? $notice['paired_by'] : $langs->transnoentities('QrPairNoticeDeletedUser'),
                'paired_at' => $notice['paired_at'] !== null ? (int) $db->jdate($notice['paired_at']) : null,
            ];
        }

        return [['notices' => $result], 200];
    }

    /**
     * @api {post} /account/device-notices/{id}/ack Acknowledge a notice
     *
     * 200: { ok: true }. 404 when the id is not a pending notice of the
     * authenticated user (unknown, someone else's, already acknowledged), or
     * when asked from the device the notice is about.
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
        if (!$repo->acknowledgeNotice($noticeId, $userId, (int) ($payload['jwt_device_id'] ?? 0), (int) ($payload['entity'] ?? 1))) {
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
