<?php

namespace SmartAuth\Tests\Http;

use CapRel\DolibarrModuleTests\Http\AdminPagesScanTestCase;

/**
 * Loads every server-rendered page of the module over HTTP, GET then POST of
 * each action it handles, and fails on a PHP error (scan of
 * cap-rel/dolibarr-module-tests, pages found on disk).
 *
 * Added here: the card pages with a REAL id seeded by test/http/fixtures.php.
 * Without an id the "if ($object->id > 0)" branch is skipped and the whole
 * card rendering, getNomUrl() and getLibStatut() included, never runs.
 *
 * @requires PHP >= 8.2
 * @coversNothing
 */
class AdminPagesHttpTest extends AdminPagesScanTestCase
{
    /**
     * @dataProvider cardPagesProvider
     */
    public function testCardLoadsWithRealId(string $page, string $fixture): void
    {
        $id = (int) $this->fixture($fixture);
        $this->assertGreaterThan(0, $id, 'The fixture for ' . $page . ' was not seeded');

        $response = $this->get('/' . $page . '?id=' . $id);

        $this->assertNoPhpError($response, $page . '?id=' . $id);
        $this->assertStringNotContainsString(
            'ErrorRecordNotFound',
            $response['body'],
            $page . ' did not load the seeded record, the card rendering was skipped'
        );
    }

    /**
     * Actions the package scan leaves out (they only switch the displayed
     * form), posted anyway on the admin pages that handle them: the form
     * rendering is the code they reach.
     *
     * @dataProvider formActionsProvider
     */
    public function testFormActionPostsWithoutError(string $page, string $action): void
    {
        $response = $this->post('/' . $page, ['action' => $action, 'token' => 'test']);

        $this->assertNoPhpError($response, $page . ' (POST action=' . $action . ')');
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function formActionsProvider(): array
    {
        return [
            'admin/setup.php action=edit' => ['admin/setup.php', 'edit'],
            'admin/smartauth_oauth_client_card.php action=create' => ['admin/smartauth_oauth_client_card.php', 'create'],
            'admin/smartauth_oauth_client_card.php action=delete' => ['admin/smartauth_oauth_client_card.php', 'delete'],
            'admin/smartauth_oauth_client_card.php action=edit' => ['admin/smartauth_oauth_client_card.php', 'edit'],
            'admin/smartauth_oauth_clients.php action=delete' => ['admin/smartauth_oauth_clients.php', 'delete'],
        ];
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function cardPagesProvider(): array
    {
        return [
            'auth_card.php' => ['auth_card.php', 'token'],
            'smartauthdevices_card.php' => ['smartauthdevices_card.php', 'device'],
            'smartauthdevices_document.php' => ['smartauthdevices_document.php', 'device'],
            'admin/smartauth_oauth_client_card.php' => ['admin/smartauth_oauth_client_card.php', 'oauthclient'],
        ];
    }
}
