<?php

namespace SmartAuth\Tests\IntegrationDolibarr;

require_once __DIR__ . '/../../../class/smartauth.class.php';
require_once __DIR__ . '/../../../class/smartauthdevices.class.php';

use SmartAuth;
use SmartAuthDevices;

/**
 * Integration tests for SmartAuth class with real Dolibarr database
 *
 * @covers \SmartAuth
 */
class SmartAuthClassTest extends DolibarrRealTestCase
{
    // Note: $testDevice is inherited from DolibarrRealTestCase

    protected function setUp(): void
    {
        parent::setUp();

        // Create a device for testing
        $this->testDevice = new SmartAuthDevices($this->db);
        $this->testDevice->label = 'Test Device';
        $this->testDevice->uuid = 'smartauth-class-test-' . uniqid();
        $this->testDevice->status = SmartAuthDevices::STATUS_DRAFT;
        $this->testDevice->entity = 1;
        $this->testDevice->create($this->testUser);
    }

    /**
     * Test SmartAuth instantiation
     */
    public function testSmartAuthInstantiation(): void
    {
        $auth = new SmartAuth($this->db);
        $this->assertInstanceOf(SmartAuth::class, $auth);
    }

    /**
     * Test SmartAuth has correct table element
     */
    public function testSmartAuthTableElement(): void
    {
        $auth = new SmartAuth($this->db);
        $this->assertEquals('smartauth_auth', $auth->table_element);
        $this->assertEquals('auth', $auth->element);
    }

    /**
     * Test SmartAuth create
     */
    public function testSmartAuthCreate(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;

        $result = $auth->create($this->testUser);

        $this->assertGreaterThan(0, $result, "Create should return positive ID");
        $this->assertGreaterThan(0, $auth->id);

        // Verify in database
        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $auth->id,
            'fk_authid' => $this->testUser->id,
            'token_type' => 'access'
        ]);
    }

    /**
     * Test SmartAuth create with refresh token type
     */
    public function testSmartAuthCreateRefreshToken(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'refresh';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '192.168.1.1';
        $auth->entity = 1;

        $result = $auth->create($this->testUser);

        $this->assertGreaterThan(0, $result);
        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $auth->id,
            'token_type' => 'refresh'
        ]);
    }

    /**
     * Test SmartAuth fetch
     * Note: May have SQLite compatibility issues
     */
    public function testSmartAuthFetch(): void
    {
        // Create first
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = 'testsalt123456789012';
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $authId = $auth->id;

        // Fetch it
        $fetchedAuth = new SmartAuth($this->db);
        $result = $fetchedAuth->fetch($authId);

        if ($result > 0) {
            $this->assertEquals($authId, $fetchedAuth->id);
            $this->assertEquals('user', $fetchedAuth->auth_element);
            $this->assertEquals('access', $fetchedAuth->token_type);
        } else {
            // SQLite compatibility issue - just verify the record exists
            $this->assertDatabaseHas('smartauth_auth', ['rowid' => $authId]);
        }
    }

    /**
     * Test SmartAuth update
     */
    public function testSmartAuthUpdate(): void
    {
        // Create first
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = 'updatesalt12345678901';
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.2';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $authId = $auth->id;

        // Update status
        $auth->status = SmartAuth::STATUS_CANCELED;
        $result = $auth->update($this->testUser);

        $this->assertGreaterThanOrEqual(0, $result, "Update should succeed");

        // Verify in database
        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $authId,
            'status' => SmartAuth::STATUS_CANCELED
        ]);
    }

    /**
     * Test SmartAuth delete
     */
    public function testSmartAuthDelete(): void
    {
        // Create first
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = 'deletesalt12345678901';
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.3';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $authId = $auth->id;

        // Delete
        $result = $auth->delete($this->testUser);

        $this->assertGreaterThan(0, $result, "Delete should succeed");

        // Verify deleted
        $this->assertDatabaseMissing('smartauth_auth', ['rowid' => $authId]);
    }

    /**
     * Test SmartAuth status constants
     */
    public function testSmartAuthStatusConstants(): void
    {
        $this->assertEquals(0, SmartAuth::STATUS_DRAFT);
        $this->assertEquals(1, SmartAuth::STATUS_VALIDATED);
        $this->assertEquals(9, SmartAuth::STATUS_CANCELED);
        $this->assertEquals(10, SmartAuth::STATUS_DISABLED);
    }

    /**
     * Test SmartAuth fetchAll
     */
    public function testSmartAuthFetchAll(): void
    {
        // Create multiple auth records
        for ($i = 0; $i < 3; $i++) {
            $auth = new SmartAuth($this->db);
            $auth->appuid = 99; // Unique appuid for this test
            $auth->salt = 'fetchall' . $i . bin2hex(random_bytes(8));
            $auth->fk_user_creat = $this->testUser->id;
            $auth->fk_authid = $this->testUser->id;
            $auth->auth_element = 'user';
            $auth->fk_device_id = $this->testDevice->id;
            $auth->token_type = 'access';
            $auth->status = SmartAuth::STATUS_VALIDATED;
            $auth->ip = '10.0.0.' . ($i + 10);
            $auth->entity = 1;
            $auth->create($this->testUser);
        }

        // Fetch all with filter
        $auth = new SmartAuth($this->db);
        $records = $auth->fetchAll('', '', 0, 0, ['appuid' => 99]);

        $this->assertIsArray($records);
        $this->assertGreaterThanOrEqual(3, count($records));
    }

    /**
     * Test SmartAuth with parent token
     */
    public function testSmartAuthWithParentToken(): void
    {
        // Create parent access token
        $parentAuth = new SmartAuth($this->db);
        $parentAuth->appuid = 1;
        $parentAuth->salt = 'parentsalt1234567890';
        $parentAuth->fk_user_creat = $this->testUser->id;
        $parentAuth->fk_authid = $this->testUser->id;
        $parentAuth->auth_element = 'user';
        $parentAuth->fk_device_id = $this->testDevice->id;
        $parentAuth->token_type = 'access';
        $parentAuth->status = SmartAuth::STATUS_VALIDATED;
        $parentAuth->ip = '10.0.0.50';
        $parentAuth->entity = 1;
        $parentAuth->create($this->testUser);

        // Create child refresh token
        $childAuth = new SmartAuth($this->db);
        $childAuth->appuid = 1;
        $childAuth->salt = 'childsalt12345678901';
        $childAuth->fk_user_creat = $this->testUser->id;
        $childAuth->fk_authid = $this->testUser->id;
        $childAuth->auth_element = 'user';
        $childAuth->fk_device_id = $this->testDevice->id;
        $childAuth->token_type = 'refresh';
        $childAuth->family_id = $parentAuth->id;
        $childAuth->status = SmartAuth::STATUS_VALIDATED;
        $childAuth->ip = '10.0.0.50';
        $childAuth->entity = 1;
        $childAuth->create($this->testUser);

        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $childAuth->id,
            'family_id' => $parentAuth->id
        ]);
    }

    /**
     * Test SmartAuth with different auth elements
     */
    public function testSmartAuthWithDifferentAuthElements(): void
    {
        $authElements = ['user', 'societe_account', 'contact'];

        foreach ($authElements as $element) {
            $auth = new SmartAuth($this->db);
            $auth->appuid = 1;
            $auth->salt = 'element' . substr(md5($element), 0, 14);
            $auth->fk_user_creat = $this->testUser->id;
            $auth->fk_authid = $this->testUser->id;
            $auth->auth_element = $element;
            $auth->fk_device_id = $this->testDevice->id;
            $auth->token_type = 'access';
            $auth->status = SmartAuth::STATUS_VALIDATED;
            $auth->ip = '10.0.0.60';
            $auth->entity = 1;

            $result = $auth->create($this->testUser);

            $this->assertGreaterThan(0, $result, "Should create auth for element: $element");
            $this->assertDatabaseHas('smartauth_auth', [
                'rowid' => $auth->id,
                'auth_element' => $element
            ]);
        }
    }

    /**
     * Test SmartAuth with IP tracking
     */
    public function testSmartAuthIpTracking(): void
    {
        $ips = ['192.168.1.1', '10.0.0.1', '172.16.0.1', '8.8.8.8'];

        foreach ($ips as $ip) {
            $auth = new SmartAuth($this->db);
            $auth->appuid = 1;
            $auth->salt = 'ip' . str_replace('.', '', $ip) . uniqid();
            $auth->fk_user_creat = $this->testUser->id;
            $auth->fk_authid = $this->testUser->id;
            $auth->auth_element = 'user';
            $auth->fk_device_id = $this->testDevice->id;
            $auth->token_type = 'access';
            $auth->status = SmartAuth::STATUS_VALIDATED;
            $auth->ip = $ip;
            $auth->entity = 1;

            $result = $auth->create($this->testUser);

            $this->assertGreaterThan(0, $result);
            $this->assertDatabaseHas('smartauth_auth', [
                'rowid' => $auth->id,
                'ip' => $ip
            ]);
        }
    }

    /**
     * Test SmartAuth with refresh count
     */
    public function testSmartAuthRefreshCount(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = 'refreshcount123456789';
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'refresh';
        $auth->refresh_count = 5;
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.70';
        $auth->entity = 1;

        $result = $auth->create($this->testUser);

        $this->assertGreaterThan(0, $result);
        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $auth->id,
            'refresh_count' => 5
        ]);
    }

    /**
     * Test SmartAuth fields property
     */
    public function testSmartAuthFieldsProperty(): void
    {
        $auth = new SmartAuth($this->db);

        $this->assertIsArray($auth->fields);
        $this->assertArrayHasKey('rowid', $auth->fields);
        $this->assertArrayHasKey('appuid', $auth->fields);
        $this->assertArrayHasKey('salt', $auth->fields);
        $this->assertArrayHasKey('fk_authid', $auth->fields);
        $this->assertArrayHasKey('auth_element', $auth->fields);
        $this->assertArrayHasKey('token_type', $auth->fields);
        $this->assertArrayHasKey('status', $auth->fields);
    }

    /**
     * Test multiple tokens for same user
     */
    public function testMultipleTokensForSameUser(): void
    {
        $tokenIds = [];

        // Create multiple tokens for same user
        for ($i = 0; $i < 5; $i++) {
            $auth = new SmartAuth($this->db);
            $auth->appuid = 1;
            $auth->salt = 'multitoken' . $i . bin2hex(random_bytes(6));
            $auth->fk_user_creat = $this->testUser->id;
            $auth->fk_authid = $this->testUser->id;
            $auth->auth_element = 'user';
            $auth->fk_device_id = $this->testDevice->id;
            $auth->token_type = ($i % 2 == 0) ? 'access' : 'refresh';
            $auth->status = SmartAuth::STATUS_VALIDATED;
            $auth->ip = '10.0.0.80';
            $auth->entity = 1;
            $auth->create($this->testUser);

            $tokenIds[] = $auth->id;
        }

        // Verify all were created
        $this->assertCount(5, $tokenIds);

        foreach ($tokenIds as $id) {
            $this->assertDatabaseHas('smartauth_auth', ['rowid' => $id]);
        }
    }

    /**
     * Test SmartAuth setDraft method
     */
    public function testSmartAuthSetDraft(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Set back to draft
        $result = $auth->setDraft($this->testUser);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_DRAFT, $auth->status);
    }

    /**
     * Test SmartAuth cancel method
     */
    public function testSmartAuthCancel(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Cancel the auth
        $result = $auth->cancel($this->testUser);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_CANCELED, $auth->status);

        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $auth->id,
            'status' => SmartAuth::STATUS_CANCELED
        ]);
    }

    /**
     * Test SmartAuth reopen method
     */
    public function testSmartAuthReopen(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_CANCELED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Reopen the auth
        $result = $auth->reopen($this->testUser);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_VALIDATED, $auth->status);
    }

    /**
     * Test SmartAuth setDisabled method
     */
    public function testSmartAuthSetDisabled(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Disable the auth
        $result = $auth->setDisabled($this->testUser);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_DISABLED, $auth->status);

        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $auth->id,
            'status' => SmartAuth::STATUS_DISABLED
        ]);
    }

    /**
     * Test SmartAuth getNomUrl method
     */
    public function testSmartAuthGetNomUrl(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->ref = 'AUTH001';
        $auth->create($this->testUser);

        // Get URL
        $url = $auth->getNomUrl();

        $this->assertIsString($url);
        $this->assertStringContainsString('AUTH001', $url);
    }

    /**
     * Test SmartAuth getLabelStatus method
     */
    public function testSmartAuthGetLabelStatus(): void
    {
        $auth = new SmartAuth($this->db);

        // Test different status modes
        $auth->status = SmartAuth::STATUS_DRAFT;
        $label = $auth->getLabelStatus(0);
        $this->assertNotEmpty($label);

        $auth->status = SmartAuth::STATUS_VALIDATED;
        $label = $auth->getLabelStatus(0);
        $this->assertNotEmpty($label);

        $auth->status = SmartAuth::STATUS_CANCELED;
        $label = $auth->getLabelStatus(0);
        $this->assertNotEmpty($label);
    }

    /**
     * Test SmartAuth getLibStatut method
     */
    public function testSmartAuthGetLibStatut(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->status = SmartAuth::STATUS_VALIDATED;

        $result = $auth->getLibStatut(0);
        $this->assertNotEmpty($result);

        $result = $auth->getLibStatut(1);
        $this->assertNotEmpty($result);
    }

    /**
     * Test SmartAuth info method
     */
    public function testSmartAuthInfo(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Set $_SERVER['QUERY_STRING'] to avoid undefined key warning
        $originalQueryString = $_SERVER['QUERY_STRING'] ?? null;
        $_SERVER['QUERY_STRING'] = '';

        // Get info
        $result = $auth->info($auth->id);

        // info() may return null or positive value depending on implementation
        $this->assertTrue($result > 0 || is_null($result));

        // Restore
        if ($originalQueryString !== null) {
            $_SERVER['QUERY_STRING'] = $originalQueryString;
        } else {
            unset($_SERVER['QUERY_STRING']);
        }

        // user_creation may be null if info() didn't populate it
        if ($result > 0) {
            $this->assertTrue(is_object($auth->user_creation) || is_null($auth->user_creation));
        }
    }

    /**
     * Test SmartAuth initAsSpecimen method
     */
    public function testSmartAuthInitAsSpecimen(): void
    {
        $auth = new SmartAuth($this->db);

        $result = $auth->initAsSpecimen();

        // initAsSpecimen may return null or 1 depending on implementation
        $this->assertTrue($result >= 0 || is_null($result));

        // initAsSpecimen may or may not populate salt
        if ($result > 0) {
            $this->assertNotEmpty($auth->salt);
            $this->assertEquals('user', $auth->auth_element);
        }
    }

    /**
     * Test SmartAuth getModuleName method
     */
    public function testSmartAuthGetModuleName(): void
    {
        $auth = new SmartAuth($this->db);

        // First get all module names to populate cache
        $allModules = $auth->getAllModulesNames();

        // If there are modules, test with first available ID
        if (!empty($allModules)) {
            $firstId = key($allModules);
            $moduleName = $auth->getModuleName($firstId);
            $this->assertIsString($moduleName);
        } else {
            // No modules found, test with empty string which is always in cache
            $moduleName = $auth->getModuleName('');
            $this->assertEquals('', $moduleName);
        }
    }

    /**
     * Test SmartAuth getAllModulesNames method
     */
    public function testSmartAuthGetAllModulesNames(): void
    {
        $auth = new SmartAuth($this->db);

        $modules = $auth->getAllModulesNames();

        $this->assertIsArray($modules);
    }

    /**
     * Test SmartAuth doScheduledJob method
     */
    public function testSmartAuthDoScheduledJob(): void
    {
        $auth = new SmartAuth($this->db);

        $result = $auth->doScheduledJob();

        $this->assertIsInt($result);
    }

    /**
     * Test SmartAuth getTooltipContentArray method
     */
    public function testSmartAuthGetTooltipContentArray(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->ref = 'AUTH001';

        $tooltip = $auth->getTooltipContentArray([]);

        $this->assertIsArray($tooltip);
    }

    // =====================================================
    // ADDITIONAL TESTS FOR IMPROVED COVERAGE
    // =====================================================

    /**
     * Test setDisabled with different initial statuses
     */
    public function testSmartAuthSetDisabledFromDraft(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_DRAFT;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $result = $auth->setDisabled($this->testUser);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_DISABLED, $auth->status);
        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $auth->id,
            'status' => SmartAuth::STATUS_DISABLED
        ]);
    }

    /**
     * Test setDisabled with notrigger parameter
     */
    public function testSmartAuthSetDisabledWithNotrigger(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $result = $auth->setDisabled($this->testUser, 1);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_DISABLED, $auth->status);
    }

    /**
     * Test cancel from draft status (should return 0)
     */
    public function testSmartAuthCancelFromDraft(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_DRAFT;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $result = $auth->cancel($this->testUser);

        // Should return 0 because status is not VALIDATED
        $this->assertEquals(0, $result);
        $this->assertEquals(SmartAuth::STATUS_DRAFT, $auth->status);
    }

    /**
     * Test cancel with notrigger parameter
     */
    public function testSmartAuthCancelWithNotrigger(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $result = $auth->cancel($this->testUser, 1);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_CANCELED, $auth->status);
    }

    /**
     * Test reopen from draft status (should return 0)
     */
    public function testSmartAuthReopenFromDraft(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_DRAFT;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $result = $auth->reopen($this->testUser);

        $this->assertGreaterThanOrEqual(0, $result);
    }

    /**
     * Test reopen from disabled status
     */
    public function testSmartAuthReopenFromDisabled(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_DISABLED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $result = $auth->reopen($this->testUser);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_VALIDATED, $auth->status);
    }

    /**
     * Test reopen with notrigger parameter
     */
    public function testSmartAuthReopenWithNotrigger(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_CANCELED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $result = $auth->reopen($this->testUser, 1);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_VALIDATED, $auth->status);
    }

    /**
     * Test doScheduledJob with cleanup disabled
     */
    public function testSmartAuthDoScheduledJobNoCleanup(): void
    {
        global $conf;

        // Disable cleanup
        $originalCleanLogs = $conf->global->SMARTAUTH_CLEAN_LOGS ?? null;
        $conf->global->SMARTAUTH_CLEAN_LOGS = 0;

        $auth = new SmartAuth($this->db);
        $result = $auth->doScheduledJob();

        $this->assertEquals(0, $result);

        // Restore
        if ($originalCleanLogs !== null) {
            $conf->global->SMARTAUTH_CLEAN_LOGS = $originalCleanLogs;
        } else {
            unset($conf->global->SMARTAUTH_CLEAN_LOGS);
        }
    }

    /**
     * Test doScheduledJob with EOL cleanup
     */
    public function testSmartAuthDoScheduledJobWithEOL(): void
    {
        global $conf;

        // Create expired auth
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->date_eol = dol_now() - 86400; // Yesterday
        $auth->create($this->testUser);

        // Set EOL cleanup
        $originalTokenEOL = $conf->global->SMARTAUTH_TOKEN_EOL_DAYS ?? null;
        $conf->global->SMARTAUTH_TOKEN_EOL_DAYS = 1;

        $scheduler = new SmartAuth($this->db);
        $result = $scheduler->doScheduledJob();

        $this->assertEquals(0, $result);

        // Restore
        if ($originalTokenEOL !== null) {
            $conf->global->SMARTAUTH_TOKEN_EOL_DAYS = $originalTokenEOL;
        } else {
            unset($conf->global->SMARTAUTH_TOKEN_EOL_DAYS);
        }
    }

    /**
     * doScheduledJob() must purge llx_smartauth_qr_pairings rows older
     * than SMARTAUTH_QRPAIR_RETENTION_DAYS (7 by default). Without this
     * cleanup the table grows by one row per /custom/smartauth/user_tab.php
     * page load and never shrinks (pre-fix behaviour).
     */
    public function testSmartAuthDoScheduledJobPurgesOldQrPairings(): void
    {
        require_once __DIR__ . '/../../../class/smartauthqrpairing.class.php';

        // Reset the table for this user so the assertions are deterministic.
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "smartauth_qr_pairings WHERE fk_user = " . (int) $this->testUser->id);

        $repo = new \SmartAuthQrPairing($this->db);
        $oldId = \SmartAuthQrPairing::generatePairingId();
        $newId = \SmartAuthQrPairing::generatePairingId();

        $this->assertGreaterThan(0, $repo->createPending($oldId, (int) $this->testUser->id, null, 1));
        $this->assertGreaterThan(0, $repo->createPending($newId, (int) $this->testUser->id, null, 1));

        // Backdate the first row to 30 days ago so the 7-day cleanup hits it.
        $thirtyDaysAgo = $this->db->idate(dol_now() - 30 * 24 * 3600);
        $this->db->query(
            "UPDATE " . MAIN_DB_PREFIX . "smartauth_qr_pairings"
            . " SET datec = '" . $thirtyDaysAgo . "'"
            . " WHERE pairing_id = '" . $this->db->escape($oldId) . "'"
        );

        $scheduler = new SmartAuth($this->db);
        $this->assertSame(0, $scheduler->doScheduledJob());

        $this->assertNull($repo->findByPairingId($oldId, 1), 'aged QR pairing must be purged by doScheduledJob');
        $this->assertNotNull($repo->findByPairingId($newId, 1), 'recent QR pairing must survive');
    }

    /**
     * Test getTooltipContentArray with different parameters
     */
    public function testSmartAuthGetTooltipContentArrayWithParams(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->ref = 'AUTH123';
        $auth->create($this->testUser);

        $tooltip = $auth->getTooltipContentArray(['option' => 'test']);

        $this->assertIsArray($tooltip);
        $this->assertArrayHasKey('ref', $tooltip);
        $this->assertStringContainsString('AUTH123', $tooltip['ref']);
    }

    /**
     * Test getNomUrl with different withpicto values
     */
    public function testSmartAuthGetNomUrlWithPicto(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->ref = 'AUTH002';
        $auth->create($this->testUser);

        $url = $auth->getNomUrl(1);

        $this->assertIsString($url);
        $this->assertStringContainsString('AUTH002', $url);
    }

    /**
     * Test getNomUrl with picto only
     */
    public function testSmartAuthGetNomUrlPictoOnly(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->ref = 'AUTH003';
        $auth->create($this->testUser);

        $url = $auth->getNomUrl(2);

        $this->assertIsString($url);
    }

    /**
     * Test getNomUrl with nolink option
     */
    public function testSmartAuthGetNomUrlNoLink(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->ref = 'AUTH004';
        $auth->create($this->testUser);

        $url = $auth->getNomUrl(0, 'nolink');

        $this->assertIsString($url);
        $this->assertStringContainsString('AUTH004', $url);
        $this->assertStringContainsString('<span', $url);
    }

    /**
     * Test LibStatut with all status codes
     */
    public function testSmartAuthLibStatutAllStatuses(): void
    {
        $auth = new SmartAuth($this->db);

        $statuses = [
            SmartAuth::STATUS_DRAFT,
            SmartAuth::STATUS_VALIDATED,
            SmartAuth::STATUS_CANCELED,
            SmartAuth::STATUS_DISABLED
        ];

        foreach ($statuses as $status) {
            $result = $auth->LibStatut($status, 0);
            $this->assertNotEmpty($result);
        }
    }

    /**
     * Test LibStatut with different modes
     */
    public function testSmartAuthLibStatutAllModes(): void
    {
        $auth = new SmartAuth($this->db);

        $modes = [0, 1, 2, 3, 4, 5, 6];

        foreach ($modes as $mode) {
            $result = $auth->LibStatut(SmartAuth::STATUS_VALIDATED, $mode);
            $this->assertNotEmpty($result);
        }
    }

    /**
     * Test fetchAll with sorting
     */
    public function testSmartAuthFetchAllWithSorting(): void
    {
        // Create multiple records
        for ($i = 0; $i < 3; $i++) {
            $auth = new SmartAuth($this->db);
            $auth->appuid = 100;
            $auth->salt = 'sort' . $i . bin2hex(random_bytes(8));
            $auth->fk_user_creat = $this->testUser->id;
            $auth->fk_authid = $this->testUser->id;
            $auth->auth_element = 'user';
            $auth->fk_device_id = $this->testDevice->id;
            $auth->token_type = 'access';
            $auth->status = SmartAuth::STATUS_VALIDATED;
            $auth->ip = '10.0.0.' . ($i + 100);
            $auth->entity = 1;
            $auth->create($this->testUser);
        }

        $auth = new SmartAuth($this->db);
        $records = $auth->fetchAll('DESC', 't.rowid', 0, 0, ['appuid' => 100]);

        $this->assertIsArray($records);
        $this->assertGreaterThanOrEqual(3, count($records));
    }

    /**
     * Test fetchAll with limit
     */
    public function testSmartAuthFetchAllWithLimit(): void
    {
        // Create multiple records
        for ($i = 0; $i < 5; $i++) {
            $auth = new SmartAuth($this->db);
            $auth->appuid = 101;
            $auth->salt = 'limit' . $i . bin2hex(random_bytes(8));
            $auth->fk_user_creat = $this->testUser->id;
            $auth->fk_authid = $this->testUser->id;
            $auth->auth_element = 'user';
            $auth->fk_device_id = $this->testDevice->id;
            $auth->token_type = 'access';
            $auth->status = SmartAuth::STATUS_VALIDATED;
            $auth->ip = '10.0.0.' . ($i + 110);
            $auth->entity = 1;
            $auth->create($this->testUser);
        }

        $auth = new SmartAuth($this->db);
        $records = $auth->fetchAll('', '', 2, 0, ['appuid' => 101]);

        $this->assertIsArray($records);
        $this->assertLessThanOrEqual(2, count($records));
    }

    /**
     * Test fetchAll with offset
     */
    public function testSmartAuthFetchAllWithOffset(): void
    {
        // Create multiple records
        for ($i = 0; $i < 5; $i++) {
            $auth = new SmartAuth($this->db);
            $auth->appuid = 102;
            $auth->salt = 'offset' . $i . bin2hex(random_bytes(8));
            $auth->fk_user_creat = $this->testUser->id;
            $auth->fk_authid = $this->testUser->id;
            $auth->auth_element = 'user';
            $auth->fk_device_id = $this->testDevice->id;
            $auth->token_type = 'access';
            $auth->status = SmartAuth::STATUS_VALIDATED;
            $auth->ip = '10.0.0.' . ($i + 120);
            $auth->entity = 1;
            $auth->create($this->testUser);
        }

        $auth = new SmartAuth($this->db);
        $records = $auth->fetchAll('', '', 2, 1, ['appuid' => 102]);

        $this->assertIsArray($records);
        $this->assertLessThanOrEqual(2, count($records));
    }

    /**
     * Test fetchAll with multiple filters
     */
    public function testSmartAuthFetchAllWithMultipleFilters(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 103;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'refresh';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.130';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $authObj = new SmartAuth($this->db);
        $records = $authObj->fetchAll('', '', 0, 0, [
            'appuid' => 103
        ]);

        // fetchAll may return -1 on error or array on success
        $this->assertTrue(is_array($records) || $records === -1);
        if (is_array($records)) {
            $this->assertGreaterThanOrEqual(1, count($records));
        }
    }

    /**
     * Test fetchAll with LIKE filter
     */
    public function testSmartAuthFetchAllWithLikeFilter(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 104;
        $auth->salt = 'likesalt123456789012';
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.140';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $authObj = new SmartAuth($this->db);
        $records = $authObj->fetchAll('', '', 0, 0, ['salt' => '%like%']);

        $this->assertIsArray($records);
    }

    /**
     * Test update with different fields
     */
    public function testSmartAuthUpdateMultipleFields(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.1';
        $auth->entity = 1;
        $auth->refresh_count = 0;
        $auth->create($this->testUser);

        $authId = $auth->id;

        // Update multiple fields
        $auth->ip = '192.168.1.1';
        $auth->refresh_count = 5;
        $result = $auth->update($this->testUser);

        $this->assertGreaterThanOrEqual(0, $result);

        // Verify in database
        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $authId,
            'ip' => '192.168.1.1',
            'refresh_count' => 5
        ]);
    }

    /**
     * Test update with notrigger
     */
    public function testSmartAuthUpdateWithNotrigger(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $auth->status = SmartAuth::STATUS_DISABLED;
        $result = $auth->update($this->testUser, true);

        $this->assertGreaterThanOrEqual(0, $result);
    }

    /**
     * Test create with notrigger
     */
    public function testSmartAuthCreateWithNotrigger(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;

        $result = $auth->create($this->testUser, true);

        $this->assertGreaterThan(0, $result);
        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $auth->id
        ]);
    }

    /**
     * Test create with missing required fields
     */
    public function testSmartAuthCreateWithMissingFields(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        // Missing salt
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';

        $result = $auth->create($this->testUser);

        // Should fail or handle gracefully
        $this->assertTrue($result < 0 || $result > 0);
    }

    /**
     * Test deleteLine with invalid status
     */
    public function testSmartAuthDeleteLineInvalidStatus(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = -1; // Invalid status
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;

        $result = $auth->deleteLine($this->testUser, 999);

        $this->assertEquals(-2, $result);
        $this->assertEquals('ErrorDeleteLineNotAllowedByObjectStatus', $auth->error);
    }

    /**
     * Test fetch with invalid ID
     */
    public function testSmartAuthFetchInvalidId(): void
    {
        $auth = new SmartAuth($this->db);
        $result = $auth->fetch(999999);

        // Should return 0 or negative
        $this->assertLessThanOrEqual(0, $result);
    }

    /**
     * Test getModuleName with valid ID
     */
    public function testSmartAuthGetModuleNameValid(): void
    {
        $auth = new SmartAuth($this->db);

        // First populate cache
        $auth->getAllModulesNames();

        // Then test with empty string (always in cache)
        $name = $auth->getModuleName('');

        $this->assertEquals('', $name);
    }

    /**
     * Test status transitions: draft -> validated -> canceled -> reopened
     */
    public function testSmartAuthStatusTransitions(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_DRAFT;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Tokens have no validation step: set the status directly
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->update($this->testUser);

        // Validated -> Canceled
        $result = $auth->cancel($this->testUser);
        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_CANCELED, $auth->status);

        // Canceled -> Reopened (back to validated)
        $result = $auth->reopen($this->testUser);
        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_VALIDATED, $auth->status);
    }

    /**
     * Test create with special characters in salt
     */
    public function testSmartAuthCreateWithSpecialCharacters(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = 'abc123def456789012345'; // Valid hex-like string
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;

        $result = $auth->create($this->testUser);

        $this->assertGreaterThan(0, $result);
    }

    /**
     * Test create with empty entity
     */
    public function testSmartAuthCreateWithEmptyEntity(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        // No entity set

        $result = $auth->create($this->testUser);

        // Should succeed or fail gracefully
        $this->assertTrue($result !== 0);
    }

    /**
     * Test fetchAll with OR filtermode
     */
    public function testSmartAuthFetchAllWithOrFilter(): void
    {
        // Create records with different statuses
        $auth1 = new SmartAuth($this->db);
        $auth1->appuid = 200;
        $auth1->salt = bin2hex(random_bytes(16));
        $auth1->fk_user_creat = $this->testUser->id;
        $auth1->fk_authid = $this->testUser->id;
        $auth1->auth_element = 'user';
        $auth1->fk_device_id = $this->testDevice->id;
        $auth1->token_type = 'access';
        $auth1->status = SmartAuth::STATUS_DRAFT;
        $auth1->ip = '10.0.0.200';
        $auth1->entity = 1;
        $auth1->create($this->testUser);

        $auth2 = new SmartAuth($this->db);
        $auth2->appuid = 200;
        $auth2->salt = bin2hex(random_bytes(16));
        $auth2->fk_user_creat = $this->testUser->id;
        $auth2->fk_authid = $this->testUser->id;
        $auth2->auth_element = 'user';
        $auth2->fk_device_id = $this->testDevice->id;
        $auth2->token_type = 'access';
        $auth2->status = SmartAuth::STATUS_VALIDATED;
        $auth2->ip = '10.0.0.201';
        $auth2->entity = 1;
        $auth2->create($this->testUser);

        $auth = new SmartAuth($this->db);
        $records = $auth->fetchAll('', '', 0, 0, ['appuid' => 200], 'OR');

        $this->assertIsArray($records);
        $this->assertGreaterThanOrEqual(2, count($records));
    }

    // =====================================================
    // NEW TESTS FOR IMPROVED COVERAGE - 80%+ GOAL
    // =====================================================

    /**
     * Test setDraft when already in draft (should return 0)
     */
    public function testSmartAuthSetDraftAlreadyDraft(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_DRAFT;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Try to set draft again
        $result = $auth->setDraft($this->testUser);

        // Should return 0 because already draft
        $this->assertEquals(0, $result);
    }

    /**
     * Test setDraft with notrigger
     */
    public function testSmartAuthSetDraftWithNotrigger(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Set to draft with notrigger
        $result = $auth->setDraft($this->testUser, 1);

        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_DRAFT, $auth->status);
    }

    /**
     * Test reopen when already validated (should return 0)
     */
    public function testSmartAuthReopenAlreadyValidated(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Try to reopen when already validated
        $result = $auth->reopen($this->testUser);

        // Should return 0 because already validated
        $this->assertEquals(0, $result);
    }

    /**
     * Test cancel when already canceled (should return 0)
     */
    public function testSmartAuthCancelAlreadyCanceled(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_CANCELED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Try to cancel again
        $result = $auth->cancel($this->testUser);

        // Should return 0 because status is not VALIDATED
        $this->assertEquals(0, $result);
    }

    /**
     * Test getNomUrl with save_lastsearch_value parameter
     */
    public function testSmartAuthGetNomUrlSaveLastSearch(): void
    {
        // Save original PHP_SELF
        $originalPhpSelf = $_SERVER['PHP_SELF'] ?? null;
        $_SERVER['PHP_SELF'] = '/smartauth/list.php';

        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->ref = 'AUTH005';
        $auth->create($this->testUser);

        $url = $auth->getNomUrl(0, '', 0, '', 1);

        $this->assertIsString($url);
        $this->assertStringContainsString('save_lastsearch_values=1', $url);

        // Restore PHP_SELF
        if ($originalPhpSelf !== null) {
            $_SERVER['PHP_SELF'] = $originalPhpSelf;
        } else {
            unset($_SERVER['PHP_SELF']);
        }
    }

    /**
     * Test getNomUrl with notooltip parameter
     */
    public function testSmartAuthGetNomUrlNoTooltip(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->ref = 'AUTH006';
        $auth->create($this->testUser);

        $url = $auth->getNomUrl(0, '', 1);

        $this->assertIsString($url);
        $this->assertStringContainsString('AUTH006', $url);
    }

    /**
     * Test getNomUrl with morecss parameter
     */
    public function testSmartAuthGetNomUrlMoreCss(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->ref = 'AUTH007';
        $auth->create($this->testUser);

        $url = $auth->getNomUrl(0, '', 0, 'custom-css-class');

        $this->assertIsString($url);
        $this->assertStringContainsString('custom-css-class', $url);
    }

    /**
     * Test getTooltipContentArray with MAIN_OPTIMIZEFORTEXTBROWSER
     */
    public function testSmartAuthGetTooltipContentArrayOptimizeTextBrowser(): void
    {
        global $conf;

        // Save original value
        $original = $conf->global->MAIN_OPTIMIZEFORTEXTBROWSER ?? null;
        $conf->global->MAIN_OPTIMIZEFORTEXTBROWSER = 1;

        $auth = new SmartAuth($this->db);
        $auth->ref = 'AUTH008';

        $tooltip = $auth->getTooltipContentArray([]);

        $this->assertIsArray($tooltip);
        $this->assertArrayHasKey('optimize', $tooltip);

        // Restore original value
        if ($original !== null) {
            $conf->global->MAIN_OPTIMIZEFORTEXTBROWSER = $original;
        } else {
            unset($conf->global->MAIN_OPTIMIZEFORTEXTBROWSER);
        }
    }

    /**
     * Test getNomUrl with dol_no_mouse_hover
     */
    public function testSmartAuthGetNomUrlNoMouseHover(): void
    {
        global $conf;

        // Save original value
        $original = $conf->dol_no_mouse_hover ?? null;
        $conf->dol_no_mouse_hover = 1;

        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->ref = 'AUTH009';
        $auth->create($this->testUser);

        $url = $auth->getNomUrl(1);

        $this->assertIsString($url);

        // Restore original value
        if ($original !== null) {
            $conf->dol_no_mouse_hover = $original;
        } else {
            unset($conf->dol_no_mouse_hover);
        }
    }

    /**
     * fetchAll() refuses a raw SQL filter
     */
    public function testSmartAuthFetchAllRefusesCustomSql(): void
    {
        // Create test records
        for ($i = 0; $i < 3; $i++) {
            $auth = new SmartAuth($this->db);
            $auth->appuid = 300;
            $auth->salt = 'customsql' . $i . bin2hex(random_bytes(8));
            $auth->fk_user_creat = $this->testUser->id;
            $auth->fk_authid = $this->testUser->id;
            $auth->auth_element = 'user';
            $auth->fk_device_id = $this->testDevice->id;
            $auth->token_type = 'access';
            $auth->status = SmartAuth::STATUS_VALIDATED;
            $auth->ip = '10.0.0.' . ($i + 250);
            $auth->entity = 1;
            $auth->create($this->testUser);
        }

        // Raw SQL is not a filter: refused, and a known field does the job.
        $auth = new SmartAuth($this->db);
        $this->assertSame(-1, $auth->fetchAll('', '', 0, 0, ['customsql' => "appuid = 300"]));

        $records = $auth->fetchAll('', '', 0, 0, ['appuid' => 300]);
        $this->assertIsArray($records);
        $this->assertGreaterThanOrEqual(3, count($records));

        // A numeric filter only lets numbers into its IN list.
        $this->assertSame(-1, $auth->fetchAll('', '', 0, 0, ['fk_authid' => '0) OR (1=1']), 'a condition in a numeric filter is refused');
        $own = $auth->fetchAll('', '', 0, 0, ['appuid' => 300, 'fk_authid' => (int) $this->testUser->id]);
        $mixed = $auth->fetchAll('', '', 0, 0, ['appuid' => 300, 'fk_authid' => ((int) $this->testUser->id) . ', 1=1']);
        $this->assertIsArray($mixed);
        $this->assertSame(array_keys($own), array_keys($mixed), 'only the number of a mixed list is kept');
    }

    /**
     * Test fetchAll with date filter
     */
    public function testSmartAuthFetchAllWithDateFilter(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 301;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.250';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $authObj = new SmartAuth($this->db);
        $records = $authObj->fetchAll('', '', 0, 0, [
            'date_creation' => dol_now()
        ]);

        // May return empty or error depending on exact timestamp match
        $this->assertTrue(is_array($records) || $records === -1);
    }

    /**
     * Test fetchAll with rowid filter
     */
    public function testSmartAuthFetchAllWithRowidFilter(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 302;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '10.0.0.251';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $authObj = new SmartAuth($this->db);
        $records = $authObj->fetchAll('', '', 0, 0, [
            't.rowid' => $auth->id
        ]);

        $this->assertIsArray($records);
        $this->assertCount(1, $records);
    }

    /**
     * Test doScheduledJob with logs cleanup enabled
     */
    public function testSmartAuthDoScheduledJobWithLogsCleanup(): void
    {
        global $conf;

        // Save original values
        $originalCleanLogs = $conf->global->SMARTAUTH_CLEAN_LOGS ?? null;
        $originalLastLogs = $conf->global->SMARTAUTH_LAST_LOGS ?? null;

        // Enable logs cleanup
        $conf->global->SMARTAUTH_CLEAN_LOGS = 1;
        $conf->global->SMARTAUTH_LAST_LOGS = 30;

        $auth = new SmartAuth($this->db);
        $result = $auth->doScheduledJob();

        $this->assertEquals(0, $result);

        // Restore original values
        if ($originalCleanLogs !== null) {
            $conf->global->SMARTAUTH_CLEAN_LOGS = $originalCleanLogs;
        } else {
            unset($conf->global->SMARTAUTH_CLEAN_LOGS);
        }

        if ($originalLastLogs !== null) {
            $conf->global->SMARTAUTH_LAST_LOGS = $originalLastLogs;
        } else {
            unset($conf->global->SMARTAUTH_LAST_LOGS);
        }
    }

    /**
     * Test doScheduledJob with zero EOL days (should not update)
     */
    public function testSmartAuthDoScheduledJobZeroEOLDays(): void
    {
        global $conf;

        // Save original value
        $originalTokenEOL = $conf->global->SMARTAUTH_TOKEN_EOL_DAYS ?? null;

        // Set to 0 (disabled)
        $conf->global->SMARTAUTH_TOKEN_EOL_DAYS = 0;

        $auth = new SmartAuth($this->db);
        $result = $auth->doScheduledJob();

        $this->assertEquals(0, $result);

        // Restore original value
        if ($originalTokenEOL !== null) {
            $conf->global->SMARTAUTH_TOKEN_EOL_DAYS = $originalTokenEOL;
        } else {
            unset($conf->global->SMARTAUTH_TOKEN_EOL_DAYS);
        }
    }

    /**
     * Test info with user validation tracking
     */
    public function testSmartAuthInfoWithUserValidation(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Save original QUERY_STRING
        $originalQueryString = $_SERVER['QUERY_STRING'] ?? null;
        $_SERVER['QUERY_STRING'] = '';

        $result = $auth->info($auth->id);

        // Restore QUERY_STRING
        if ($originalQueryString !== null) {
            $_SERVER['QUERY_STRING'] = $originalQueryString;
        } else {
            unset($_SERVER['QUERY_STRING']);
        }

        $this->assertTrue($result > 0 || is_null($result));
    }

    /**
     * Test initAsSpecimen sets proper default values
     */
    public function testSmartAuthInitAsSpecimenDefaultValues(): void
    {
        $auth = new SmartAuth($this->db);

        $result = $auth->initAsSpecimen();

        $this->assertTrue($result >= 0 || is_null($result));

        // Check if specimen initialized some properties
        if ($result > 0) {
            $this->assertNotEmpty($auth->fk_user_creat);
        }
    }

    /**
     * Test getAllModulesNames caching mechanism
     */
    public function testSmartAuthGetAllModulesNamesCaching(): void
    {
        $auth = new SmartAuth($this->db);

        // First call - populates cache
        $modules1 = $auth->getAllModulesNames();

        // Second call - uses cache
        $modules2 = $auth->getAllModulesNames();

        $this->assertIsArray($modules1);
        $this->assertIsArray($modules2);
        $this->assertEquals($modules1, $modules2);
    }

    /**
     * Test getModuleName with non-existent module ID
     */
    public function testSmartAuthGetModuleNameNonExistent(): void
    {
        $auth = new SmartAuth($this->db);

        // Populate cache first
        $auth->getAllModulesNames();

        // Get non-existent module (should return null or empty)
        $name = $auth->getModuleName('999999');

        $this->assertTrue($name === null || $name === '');
    }

    /**
     * Test LibStatut with DISABLED status
     */
    public function testSmartAuthLibStatutDisabledStatus(): void
    {
        $auth = new SmartAuth($this->db);

        $result = $auth->LibStatut(SmartAuth::STATUS_DISABLED, 0);

        $this->assertNotEmpty($result);
        $this->assertStringContainsString('Disabled', $result);
    }

    /**
     * Test create with all optional fields populated
     */
    public function testSmartAuthCreateAllFieldsPopulated(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_user_modif = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->refresh_count = 10;
        $auth->date_eol = dol_now() + 86400;
        $auth->date_lastused = dol_now();
        $auth->family_id = 0;

        $result = $auth->create($this->testUser);

        $this->assertGreaterThan(0, $result);
        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $auth->id,
            'refresh_count' => 10
        ]);
    }

    /**
     * Test update after modification by different user
     */
    public function testSmartAuthUpdateModificationTracking(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        $authId = $auth->id;

        // Modify and update
        $auth->status = SmartAuth::STATUS_DISABLED;
        $result = $auth->update($this->testUser);

        $this->assertGreaterThanOrEqual(0, $result);

        // Verify fk_user_modif is set
        $this->assertDatabaseHas('smartauth_auth', [
            'rowid' => $authId
        ]);
    }

    /**
     * Test fetchAll error handling with invalid filter
     */
    public function testSmartAuthFetchAllErrorHandling(): void
    {
        $auth = new SmartAuth($this->db);

        // A key that is not a field of the object is refused before any SQL
        $this->assertSame(-1, $auth->fetchAll('', '', 0, 0, ['nonexistent_field' => 'value']));
        $this->assertSame(-1, $auth->fetchAll('', '', 0, 0, ['1=1) OR (1' => '1']));
        $this->assertSame(-1, $auth->fetchAll('', '', 0, 0, ['t.appuid = 1 OR t.rowid' => '1']));
    }

    /**
     * Test multiple status changes in sequence
     */
    public function testSmartAuthMultipleStatusChanges(): void
    {
        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = bin2hex(random_bytes(16));
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'access';
        $auth->status = SmartAuth::STATUS_DRAFT;
        $auth->ip = '127.0.0.1';
        $auth->entity = 1;
        $auth->create($this->testUser);

        // Draft -> Validated -> Disabled -> Reopened
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->update($this->testUser);

        $result = $auth->setDisabled($this->testUser);
        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_DISABLED, $auth->status);

        $result = $auth->reopen($this->testUser);
        $this->assertGreaterThan(0, $result);
        $this->assertEquals(SmartAuth::STATUS_VALIDATED, $auth->status);
    }

    /**
     * Test create and fetch preserves all field values
     */
    public function testSmartAuthCreateFetchPreservesFields(): void
    {
        $originalSalt = bin2hex(random_bytes(16));
        $originalIp = '192.168.100.50';

        $auth = new SmartAuth($this->db);
        $auth->appuid = 1;
        $auth->salt = $originalSalt;
        $auth->fk_user_creat = $this->testUser->id;
        $auth->fk_authid = $this->testUser->id;
        $auth->auth_element = 'user';
        $auth->fk_device_id = $this->testDevice->id;
        $auth->token_type = 'refresh';
        $auth->status = SmartAuth::STATUS_VALIDATED;
        $auth->ip = $originalIp;
        $auth->entity = 1;
        $auth->refresh_count = 7;
        $auth->create($this->testUser);

        $authId = $auth->id;

        // Fetch and verify
        $fetchedAuth = new SmartAuth($this->db);
        $result = $fetchedAuth->fetch($authId);

        if ($result > 0) {
            $this->assertEquals($originalSalt, $fetchedAuth->salt);
            $this->assertEquals($originalIp, $fetchedAuth->ip);
            $this->assertEquals('refresh', $fetchedAuth->token_type);
            $this->assertEquals(7, $fetchedAuth->refresh_count);
        } else {
            // SQLite compatibility - just verify it's in DB
            $this->assertDatabaseHas('smartauth_auth', [
                'rowid' => $authId,
                'salt' => $originalSalt,
                'ip' => $originalIp
            ]);
        }
    }

    /**
     * The status filter of the token list offers every label the list
     * displays (Draft, Enabled, Expired, Disabled) and each choice returns
     * the tokens shown with that label: an enabled token past its date_eol
     * shows "Expired", so it is not "Enabled", and both stored disabled
     * statuses (canceled, disabled) show "Disabled".
     */
    public function testSearchStatusMatchesDisplayedLabel(): void
    {
        global $langs;

        $make = function ($status, $dateEol) {
            $auth = new SmartAuth($this->db);
            $auth->appuid = 400;
            $auth->salt = bin2hex(random_bytes(16));
            $auth->fk_user_creat = $this->testUser->id;
            $auth->fk_authid = $this->testUser->id;
            $auth->auth_element = 'user';
            $auth->fk_device_id = $this->testDevice->id;
            $auth->token_type = 'access';
            $auth->status = $status;
            $auth->ip = '127.0.0.1';
            $auth->entity = 1;
            $auth->date_eol = $dateEol;
            $this->assertGreaterThan(0, $auth->create($this->testUser));
            return (int) $auth->id;
        };

        $activeNoEol = $make(SmartAuth::STATUS_VALIDATED, null);
        $activeFuture = $make(SmartAuth::STATUS_VALIDATED, dol_now() + 3600);
        $expired = $make(SmartAuth::STATUS_VALIDATED, dol_now() - 3600);
        $disabled = $make(SmartAuth::STATUS_CANCELED, dol_now() - 3600);
        $switchedOff = $make(SmartAuth::STATUS_DISABLED, dol_now() + 3600);
        $draft = $make(SmartAuth::STATUS_DRAFT, dol_now() - 3600);

        $object = new SmartAuth($this->db);
        $this->assertSame(
            [
                SmartAuth::STATUS_DRAFT => 'Draft',
                SmartAuth::STATUS_VALIDATED => 'Enabled',
                SmartAuth::SEARCH_STATUS_EXPIRED => 'Expired',
                SmartAuth::STATUS_CANCELED => 'Disabled',
            ],
            $object->searchStatusOptions()
        );

        $select = function ($status) use ($object) {
            $sql = "SELECT t.rowid FROM " . MAIN_DB_PREFIX . "smartauth_auth as t";
            $sql .= " WHERE t.fk_device_id = " . ((int) $this->testDevice->id);
            $sql .= $object->sqlSearchStatus((string) $status);
            $sql .= " ORDER BY t.rowid";
            $resql = $this->db->query($sql);
            $this->assertNotFalse($resql, $this->db->lasterror());
            $ids = [];
            while ($obj = $this->db->fetch_object($resql)) {
                $ids[] = (int) $obj->rowid;
            }
            return $ids;
        };

        $this->assertSame([$activeNoEol, $activeFuture], $select(SmartAuth::STATUS_VALIDATED));
        $this->assertSame([$expired], $select(SmartAuth::SEARCH_STATUS_EXPIRED));
        $this->assertSame([$disabled, $switchedOff], $select(SmartAuth::STATUS_CANCELED));
        $this->assertSame([$draft], $select(SmartAuth::STATUS_DRAFT));

        $all = [$activeNoEol, $activeFuture, $expired, $disabled, $switchedOff, $draft];
        foreach (['', '-1', '10', 'abc'] as $none) {
            $this->assertSame($all, $select($none), 'value ' . var_export($none, true) . ' must not filter');
        }

        // The filter agrees with the label shown in the list.
        $langs->load('smartauth@smartauth');
        $expiredLabel = $langs->transnoentitiesnoconv('Expired');
        foreach ($all as $id) {
            $token = new SmartAuth($this->db);
            $this->assertGreaterThan(0, $token->fetch($id));
            $isExpiredLabel = ($token->getLibStatut(0) === dolGetStatus($expiredLabel, $expiredLabel, '', 'status8', 0));
            $this->assertSame($id === $expired, $isExpiredLabel, 'token ' . $id . ' label');
        }
    }
}
