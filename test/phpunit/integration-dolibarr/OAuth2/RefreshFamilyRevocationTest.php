<?php

/**
 * Integration tests for the revocation of a whole refresh token family.
 *
 * A rotation parents the new refresh token on the old one, so a family is a
 * chain R0 -> R1 -> R2 with one access token under each refresh token. When
 * a replay is detected the whole chain, including its live end, must die.
 *
 * @covers \SmartAuthOAuthToken
 * @covers \SmartAuth\Api\OAuth2\TokenService
 */

namespace SmartAuth\Tests\IntegrationDolibarr\OAuth2;

class RefreshFamilyRevocationTest extends OAuthTestCase
{
    /**
     * Replaying the first refresh token of a rotated chain revokes the live
     * refresh token and the live access token at the end of the chain.
     */
    public function testReplayOfOldRefreshTokenRevokesTheLiveEndOfTheChain(): void
    {
        $client = $this->createTestClientFromFixture('confidential');
        $user = $this->createTestUser();

        $chain = $this->buildRotatedChain($client, $user, 2);

        // Replay of R0, already rotated: detected as reuse.
        $this->assertNull($this->tokenService->validateRefreshToken($chain['refresh'][0]['token']));

        foreach ($chain['refresh'] as $refresh) {
            $this->assertTokenRevoked((int) $refresh['token_id']);
        }
        foreach ($chain['access_ids'] as $accessId) {
            $this->assertTokenRevoked($accessId);
        }
        $this->assertNull($this->tokenService->validateRefreshToken($chain['refresh'][2]['token']));
    }

    /**
     * revokeWithChildren() on the root reaches every generation.
     */
    public function testRevokeWithChildrenReachesEveryGeneration(): void
    {
        $client = $this->createTestClientFromFixture('confidential');
        $user = $this->createTestUser();

        $chain = $this->buildRotatedChain($client, $user, 3);

        $root = new \SmartAuthOAuthToken($this->db);
        $this->assertGreaterThan(0, $root->fetch((int) $chain['refresh'][0]['token_id']));
        $this->assertGreaterThanOrEqual(0, $root->revokeWithChildren());

        $this->assertSame(0, $this->countActiveTokens($user->id, $client->id));
    }

    /**
     * Build R0 -> R1 -> ... -> Rn by real rotations, one access token stored
     * under each refresh token.
     *
     * @return array{refresh: array<int, array{token: string, token_id: int}>, access_ids: int[]}
     */
    private function buildRotatedChain(\SmartAuthOAuthClient $client, \User $user, int $rotations): array
    {
        $refresh = array($this->createRefreshToken($client, $user));
        $accessIds = array($this->storeAccessUnder($client, $user, (int) $refresh[0]['token_id']));

        for ($i = 1; $i <= $rotations; $i++) {
            $current = $this->tokenService->validateRefreshToken($refresh[$i - 1]['token']);
            $this->assertNotNull($current, 'refresh token #' . ($i - 1) . ' must be valid before rotation');
            $rotated = $this->tokenService->rotateRefreshToken($current);
            $refresh[] = $rotated;
            $accessIds[] = $this->storeAccessUnder($client, $user, (int) $rotated['token_id']);
        }

        return array('refresh' => $refresh, 'access_ids' => $accessIds);
    }

    private function storeAccessUnder(\SmartAuthOAuthClient $client, \User $user, int $parentId): int
    {
        $access = $this->tokenService->createAccessToken(
            $user->id,
            $client->client_id,
            array('openid'),
            $client->access_token_lifetime
        );
        $record = $this->tokenService->storeAccessToken(
            $access['jti'],
            $client->id,
            $user->id,
            array('openid'),
            $access['expires_at'],
            $parentId
        );
        $this->assertGreaterThan(0, (int) $record->id);
        return (int) $record->id;
    }

    private function countActiveTokens(int $userId, int $clientId): int
    {
        $sql = "SELECT COUNT(*) as cnt FROM " . MAIN_DB_PREFIX . "smartauth_oauth_tokens"
            . " WHERE fk_user = " . $userId . " AND fk_client = " . $clientId
            . " AND revoked_at IS NULL";
        $resql = $this->db->query($sql);
        $this->assertNotFalse($resql);
        return (int) $this->db->fetch_object($resql)->cnt;
    }
}
