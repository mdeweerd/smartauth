<?php

/**
 * Integration tests: every revocation of an OAuth2 access token publishes its
 * jti on the list served by GET /oauth/revoked-jti (PERFS.md §3.4).
 *
 * Resource servers validate the JWT locally; a token revoked in base but not
 * published stays accepted by them until its exp.
 *
 * @covers \SmartAuthOAuthToken
 * @covers \SmartAuth\Api\OAuth2\TokenService
 */

namespace SmartAuth\Tests\IntegrationDolibarr\OAuth2;

class RevokedJtiPublicationTest extends OAuthTestCase
{
    public function testRefreshReplayPublishesTheLiveAccessToken(): void
    {
        $client = $this->createTestClientFromFixture('confidential');
        $user = $this->createTestUser();

        $r0 = $this->createRefreshToken($client, $user);
        $a0 = $this->insertToken($client, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS, (int) $r0['token_id']);
        $r1 = $this->tokenService->rotateRefreshToken($this->tokenService->validateRefreshToken($r0['token']));
        $a1 = $this->insertToken($client, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS, (int) $r1['token_id']);

        $this->assertNull($this->tokenService->validateRefreshToken($r0['token']), 'replay must be refused');

        $this->assertSame('refresh_replay', $this->publishedReason($a0->jti));
        $this->assertSame('refresh_replay', $this->publishedReason($a1->jti));
        $this->assertSame(2, $this->countPublished(), 'refresh tokens are never published');
    }

    public function testRfc7009RevocationOfARefreshTokenPublishesItsAccessTokens(): void
    {
        $client = $this->createTestClientFromFixture('confidential');
        $user = $this->createTestUser();

        $refresh = $this->createRefreshToken($client, $user);
        $access = $this->insertToken($client, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS, (int) $refresh['token_id']);

        $this->assertTrue($this->tokenService->revokeToken($refresh['token'], 'refresh_token'));

        $this->assertSame('rfc7009', $this->publishedReason($access->jti));
    }

    public function testRfc7009RevocationOfAnAccessTokenPublishesIt(): void
    {
        $client = $this->createTestClientFromFixture('confidential');
        $user = $this->createTestUser();
        $access = $this->createAccessToken($client, $user);

        $this->assertTrue($this->tokenService->revokeToken($access['jti'], 'access_token'));

        $this->assertSame('rfc7009', $this->publishedReason($access['jti']));
    }

    public function testRevokeAllForUserAndClientPublishesOnlyThatClient(): void
    {
        $clientA = $this->createTestClient(['client_id' => 'pub-a']);
        $clientB = $this->createTestClient(['client_id' => 'pub-b']);
        $user = $this->createTestUser();
        $onA = $this->insertToken($clientA, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS);
        $onB = $this->insertToken($clientB, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS);

        $this->assertSame(1, \SmartAuthOAuthToken::revokeAllForUserAndClient($this->db, $user->id, $clientA->id, 'contract_closed'));

        $this->assertSame('contract_closed', $this->publishedReason($onA->jti));
        $this->assertNull($this->publishedReason($onB->jti));
    }

    /**
     * Code replay and OIDC logout revoke by subject: an external subject
     * carries fk_user = 0, so the publication must not leak to the other
     * external subjects of the client.
     */
    public function testRevokeAllForSubjectAndClientDoesNotPublishOtherExternalSubjects(): void
    {
        $client = $this->createTestClientFromFixture('confidential');
        $user = $this->createTestUser();
        $mine = $this->insertToken($client, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS, null, 'account', 101);
        $other = $this->insertToken($client, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS, null, 'account', 102);

        $this->assertSame(1, \SmartAuthOAuthToken::revokeAllForSubjectAndClient($this->db, 'account', 101, $client->id, 'code_replay'));

        $this->assertSame('code_replay', $this->publishedReason($mine->jti));
        $this->assertNull($this->publishedReason($other->jti));
        $this->assertTokenNotRevoked((int) $other->id);
    }

    public function testRevokeAllForSubjectPublishesAcrossClients(): void
    {
        $clientA = $this->createTestClient(['client_id' => 'subj-a']);
        $clientB = $this->createTestClient(['client_id' => 'subj-b']);
        $user = $this->createTestUser();
        $onA = $this->insertToken($clientA, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS);
        $onB = $this->insertToken($clientB, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS);

        $this->assertSame(2, \SmartAuthOAuthToken::revokeAllForSubject($this->db, 'user', $user->id, 'logout'));

        $this->assertSame('logout', $this->publishedReason($onA->jti));
        $this->assertSame('logout', $this->publishedReason($onB->jti));
    }

    public function testExpiredAccessTokenIsRevokedButNotPublished(): void
    {
        $client = $this->createTestClientFromFixture('confidential');
        $user = $this->createTestUser();
        $expired = $this->insertToken($client, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS, null, 'user', 0, dol_now() - 60);

        $this->assertSame(1, \SmartAuthOAuthToken::revokeAllForUser($this->db, $user->id, 'logout_everywhere'));

        $this->assertSame(0, $this->countPublished());
        $this->assertTokenRevoked((int) $expired->id);
    }

    public function testDoubleRevocationKeepsASingleRow(): void
    {
        $client = $this->createTestClientFromFixture('confidential');
        $user = $this->createTestUser();
        $access = $this->insertToken($client, $user, \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS);

        // capsso publishes first, then revokes: both paths must stay a no-op
        // for the jti already listed.
        $this->assertSame(1, $this->tokenService->addRevokedJti($access->jti, (int) $access->expires_at, 'contract_closed'));
        $this->assertSame(1, \SmartAuthOAuthToken::revokeAllForUser($this->db, $user->id, 'logout_everywhere'));
        $reload = new \SmartAuthOAuthToken($this->db);
        $reload->fetch((int) $access->id);
        $this->assertSame(1, $reload->revoke('rfc7009'));

        $this->assertSame(1, $this->countPublished());
        $this->assertSame('contract_closed', $this->publishedReason($access->jti));
    }

    // ------------------------------------------------------------------------

    private function insertToken(
        \SmartAuthOAuthClient $client,
        \User $user,
        string $type,
        ?int $parentId = null,
        string $subjectType = 'user',
        int $externalId = 0,
        ?int $expiresAt = null
    ): \SmartAuthOAuthToken {
        $token = new \SmartAuthOAuthToken($this->db);
        $token->token_hash = \SmartAuthOAuthToken::hashToken(\SmartAuthOAuthToken::generateRefreshToken());
        $token->token_type = $type;
        $token->fk_client = $client->id;
        $token->subject_type = $subjectType;
        $token->fk_user = $subjectType === 'user' ? $user->id : 0;
        $token->fk_societe_account = $subjectType === 'account' ? $externalId : null;
        $token->setScopesArray(['openid']);
        if ($type === \SmartAuthOAuthToken::TOKEN_TYPE_ACCESS) {
            $token->jti = bin2hex(random_bytes(16));
        }
        $token->expires_at = $expiresAt ?? dol_now() + 3600;
        $token->fk_parent = $parentId;
        if ($token->create($user) < 0) {
            throw new \Exception('Failed to insert token: ' . implode(', ', (array) $token->errors));
        }
        return $token;
    }

    /**
     * Reason of a jti served by GET /oauth/revoked-jti, null if not served.
     */
    private function publishedReason(string $jti): ?string
    {
        $served = array_column((array) $this->tokenService->listRevokedJtiSince(0), 'jti');
        if (!in_array($jti, $served, true)) {
            return null;
        }
        $resql = $this->db->query("SELECT reason FROM " . MAIN_DB_PREFIX . "smartauth_revoked_jti WHERE jti = '" . $this->db->escape($jti) . "'");
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        return $obj ? (string) $obj->reason : null;
    }

    private function countPublished(): int
    {
        $resql = $this->db->query("SELECT COUNT(*) AS cnt FROM " . MAIN_DB_PREFIX . "smartauth_revoked_jti");
        return (int) $this->db->fetch_object($resql)->cnt;
    }

    private function assertTokenNotRevoked(int $tokenId): void
    {
        $resql = $this->db->query("SELECT revoked_at FROM " . MAIN_DB_PREFIX . "smartauth_oauth_tokens WHERE rowid = " . $tokenId);
        $this->assertNull($this->db->fetch_object($resql)->revoked_at);
    }
}
