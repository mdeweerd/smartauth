<?php

namespace SmartAuth\Tests\Http;

/**
 * HTTP functional tests for PwaController
 *
 * Tests real HTTP responses including headers, status codes, and body content.
 * Uses PHP built-in server with dolibarr-integration-sqlite.
 *
 * @requires PHP >= 8.2
 * @covers \SmartAuth\Api\PwaController
 */
class PwaControllerHttpTest extends ApiHttpTestCase
{
    // =========================================================================
    // Manifest endpoint tests
    // =========================================================================

    public function testManifestReturnsOk(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertStatusCode(200, $response);
    }

    public function testManifestHasCorrectContentType(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertHeaderContains('content-type', 'application/manifest+json', $response);
    }

    public function testManifestHasCacheControlHeader(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertHeaderContains('cache-control', 'max-age=3600', $response);
    }

    public function testManifestReturnsValidJson(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertNotNull($response['json'], 'Manifest should be valid JSON');
    }

    public function testManifestContainsRequiredFields(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertJsonHasKey('name', $response);
        $this->assertJsonHasKey('short_name', $response);
        $this->assertJsonHasKey('start_url', $response);
        $this->assertJsonHasKey('display', $response);
        $this->assertJsonHasKey('icons', $response);
    }

    public function testManifestDisplayIsStandalone(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertJsonEquals('display', 'standalone', $response);
    }

    public function testManifestStartUrlIsRoot(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertJsonEquals('start_url', '/', $response);
    }

    public function testManifestHasThreeIcons(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertJsonHasKey('icons', $response);
        $this->assertCount(3, $response['json']['icons']);
    }

    public function testManifestIconsHaveCorrectSizes(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $icons = $response['json']['icons'];
        $sizes = array_column($icons, 'sizes');

        $this->assertContains('64x64', $sizes);
        $this->assertContains('192x192', $sizes);
        $this->assertContains('512x512', $sizes);
    }

    public function testManifestIconsArePng(): void
    {
        $response = $this->get('/manifest.webmanifest');

        foreach ($response['json']['icons'] as $icon) {
            $this->assertEquals('image/png', $icon['type']);
        }
    }

    public function testManifestHasColors(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertJsonHasKey('background_color', $response);
        $this->assertJsonHasKey('theme_color', $response);
    }

    // =========================================================================
    // Self-declaration for getInstalledRelatedApps()
    //
    // Without these keys the browser API returns an empty list, and the PWA
    // offers to install itself to users who already installed it. The checks
    // below are the automatable half of that verification; the other half
    // (installing on Android Chrome and reopening from a browser tab) stays
    // manual by nature.
    // =========================================================================

    public function testManifestDeclaresItselfAsRelatedApplication(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertJsonHasKey('related_applications', $response);
        $related = $response['json']['related_applications'];

        $this->assertCount(1, $related, 'The app must declare exactly itself');
        $this->assertSame('webapp', $related[0]['platform']);
    }

    public function testRelatedApplicationUrlIsAbsolute(): void
    {
        $response = $this->get('/manifest.webmanifest');
        $url = $response['json']['related_applications'][0]['url'];

        $this->assertNotFalse(
            filter_var($url, FILTER_VALIDATE_URL),
            'A relative URL is never matched by getInstalledRelatedApps(): ' . $url
        );
        $this->assertMatchesRegularExpression('#^https?://#', $url);
    }

    /**
     * The declared URL has to be the manifest the browser actually fetched.
     * A URL built through dol_buildpath() would point under the ERP instead of
     * the virtualhost serving the PWA, and the detection would never match.
     */
    public function testRelatedApplicationUrlPointsAtThisManifest(): void
    {
        $response = $this->get('/manifest.webmanifest');
        $url = $response['json']['related_applications'][0]['url'];

        $this->assertStringEndsWith('/manifest.webmanifest', parse_url($url, PHP_URL_PATH));
    }

    public function testPreferRelatedApplicationsIsFalse(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertJsonHasKey('prefer_related_applications', $response);
        $this->assertFalse(
            $response['json']['prefer_related_applications'],
            'True would send the user to an app store instead of installing the PWA'
        );
    }

    /**
     * id and scope pin the identity of the installed application. They must
     * stay '/' even if start_url moves one day: a changed id makes the browser
     * treat the app as a new one, which silently breaks the detection above
     * for everybody who already installed it.
     */
    public function testManifestPinsIdentityIndependentlyOfStartUrl(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertJsonEquals('id', '/', $response);
        $this->assertJsonEquals('scope', '/', $response);
    }

    /**
     * The Host header is whatever the client decided to send. A malformed one
     * must never end up inside the manifest: a URL carrying an attacker-chosen
     * host would be handed to every visitor as the app's own identity.
     *
     * @dataProvider malformedHostProvider
     */
    public function testMalformedHostNeverReachesTheManifest(string $host): void
    {
        $response = $this->get('/manifest.webmanifest', ['Host' => $host]);

        $this->assertNotNull($response['json'], 'Manifest must still be served');

        if (!isset($response['json']['related_applications'])) {
            // Fail-closed: no self-declaration at all is the accepted outcome.
            return;
        }

        $url = $response['json']['related_applications'][0]['url'];
        $this->assertStringNotContainsString(
            'evil',
            $url,
            'A client-supplied host leaked into the manifest: ' . $url
        );
        $this->assertNotFalse(filter_var($url, FILTER_VALIDATE_URL), 'Malformed URL built: ' . $url);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function malformedHostProvider(): array
    {
        return [
            'injected path' => ['evil.example.com/steal'],
            'injected scheme' => ['http://evil.example.com'],
            'credentials' => ['user@evil.example.com'],
            'space' => ['evil.example.com evil2'],
        ];
    }

    // =========================================================================
    // Icon endpoint tests
    // =========================================================================

    public function testIcon64ReturnsOk(): void
    {
        $response = $this->get('/icon/64');

        $this->assertStatusCode(200, $response);
    }

    public function testIcon192ReturnsOk(): void
    {
        $response = $this->get('/icon/192');

        $this->assertStatusCode(200, $response);
    }

    public function testIcon512ReturnsOk(): void
    {
        $response = $this->get('/icon/512');

        $this->assertStatusCode(200, $response);
    }

    public function testIconHasCorrectContentType(): void
    {
        $response = $this->get('/icon/192');

        $this->assertHeaderContains('content-type', 'image/png', $response);
    }

    public function testIconHasCacheControlHeader(): void
    {
        $response = $this->get('/icon/192');

        $this->assertHeaderContains('cache-control', 'max-age', $response);
    }

    public function testIconReturnsImageData(): void
    {
        $response = $this->get('/icon/192');

        // PNG magic bytes
        $this->assertStringStartsWith("\x89PNG", $response['body']);
    }

    public function testIconInvalidSizeDefaultsTo512(): void
    {
        $response = $this->get('/icon/999');

        // Should return 200 (defaults to 512)
        $this->assertStatusCode(200, $response);
        $this->assertHeaderContains('content-type', 'image/png', $response);
    }

    public function testIconZeroSizeDefaultsTo512(): void
    {
        $response = $this->get('/icon/0');

        $this->assertStatusCode(200, $response);
    }

    // =========================================================================
    // Error handling tests
    // =========================================================================

    public function testNotFoundReturns404(): void
    {
        $response = $this->get('/nonexistent');

        $this->assertStatusCode(404, $response);
    }

    public function testNotFoundReturnsJson(): void
    {
        $response = $this->get('/nonexistent');

        $this->assertJsonResponse($response);
        $this->assertJsonHasKey('error', $response);
    }

    // =========================================================================
    // Ping endpoint tests (sanity check)
    // =========================================================================

    public function testPingReturnsOk(): void
    {
        $response = $this->get('/ping');

        $this->assertStatusCode(200, $response);
        $this->assertJsonEquals('status', 'ok', $response);
    }
}
