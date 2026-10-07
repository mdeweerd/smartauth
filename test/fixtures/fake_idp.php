<?php

/**
 * Minimal OpenID provider for the SSO login handler tests, served by
 * `php -S` (router script). It answers the three endpoints the handler calls
 * and checks what the handler sends, with the expectations written by the test
 * in the JSON file named by the FAKE_IDP_STATE environment variable.
 *
 * Copyright (c) 2026 Eric Seigne <eric.seigne@cap-rel.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */

$state = json_decode((string) @file_get_contents((string) getenv('FAKE_IDP_STATE')), true);
if (!is_array($state)) {
    $state = array();
}
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');

/**
 * @param array<string,mixed> $body
 */
function fake_idp_reply(int $code, array $body): void
{
    http_response_code($code);
    echo json_encode($body);
}

if ($path === '/.well-known/openid-configuration') {
    fake_idp_reply(200, array('issuer' => 'http://' . $_SERVER['HTTP_HOST']));
} elseif ($path === '/oauth/token') {
    $expected = array(
        'grant_type' => 'authorization_code',
        'code' => $state['code'] ?? '',
        'code_verifier' => $state['code_verifier'] ?? '',
        'redirect_uri' => $state['redirect_uri'] ?? '',
        'client_id' => $state['client_id'] ?? '',
    );
    foreach ($expected as $key => $value) {
        if (($_POST[$key] ?? null) !== $value) {
            fake_idp_reply(400, array('error' => 'invalid_grant', 'error_description' => 'unexpected ' . $key));
            return;
        }
    }
    fake_idp_reply(200, array('access_token' => 'fake-access-token', 'token_type' => 'Bearer', 'expires_in' => 3600));
} elseif ($path === '/oauth/userinfo') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fake-access-token') {
        fake_idp_reply(401, array('error' => 'invalid_token'));
        return;
    }
    fake_idp_reply(200, array('sub' => $state['sub'] ?? ''));
} else {
    fake_idp_reply(404, array('error' => 'not_found'));
}
