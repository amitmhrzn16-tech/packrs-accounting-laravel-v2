<?php

namespace Tests\Feature;

use App\Models\NcmConfig;
use App\Services\Ncm\PortalNcmClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * NCM's host runs Imunify360. When it blocks this server, every request gets
 * the same HTML interstitial instead of the page asked for.
 *
 * Undetected, that reached the login-form check and was reported as "check the
 * email and password" — pointing at a credential that was never wrong, for a
 * condition no credential can fix.
 */
class NcmBotProtectionTest extends TestCase
{
    /** The real interstitial's wording. */
    private const BLOCK_PAGE = '<html><head><title>Access denied</title></head><body>'
        .'<h1>Access denied by Imunify360 bot-protection.</h1>'
        .'<p>IPs used for automation should be whitelisted.</p></body></html>';

    private function config(): NcmConfig
    {
        return new NcmConfig([
            'portal_base_url' => 'https://portal.nepalcanmove.com',
            'portal_email' => 'vendor@example.test',
            'portal_password' => 'secret',
        ]);
    }

    private function client(): PortalNcmClient
    {
        return app(PortalNcmClient::class);
    }

    public function test_a_403_block_is_named_rather_than_reported_as_a_bad_path(): void
    {
        Http::fake(['*' => Http::response(self::BLOCK_PAGE, 403)]);

        try {
            $this->client()->fetchOrders($this->config(), '2026-07-01', '2026-07-31');
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('bot protection', $e->getMessage());
            $this->assertStringContainsString('Imunify360', $e->getMessage());
        }
    }

    /**
     * The dangerous case: the interstitial comes back 200, so status alone says
     * nothing and the body is what gives it away.
     */
    public function test_a_200_block_is_not_mistaken_for_bad_credentials(): void
    {
        Http::fake(['*' => Http::response(self::BLOCK_PAGE, 200)]);

        try {
            $this->client()->fetchOrders($this->config(), '2026-07-01', '2026-07-31');
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Imunify360', $e->getMessage());
            $this->assertStringNotContainsString('password', strtolower($e->getMessage()));
        }
    }

    /** The message has to say what actually clears it, or it just invites a retry. */
    public function test_the_message_says_the_ip_needs_allowing_and_retrying_will_not_help(): void
    {
        Http::fake(['*' => Http::response(self::BLOCK_PAGE, 403)]);

        try {
            $this->client()->fetchOrders($this->config(), '2026-07-01', '2026-07-31');
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('outbound IP', $message);
            $this->assertStringContainsString('retrying will not clear it', $message);
            // And which host did the blocking, since the portal and API differ.
            $this->assertStringContainsString('portal.nepalcanmove.com', $message);
        }
    }

    /** A genuine credential rejection must still say so. */
    public function test_a_real_login_rejection_still_points_at_the_credentials(): void
    {
        Http::fake(['*' => Http::response(
            '<html><form><input name="csrfmiddlewaretoken" value="t"><input name="password"></form></html>',
            200
        )]);

        try {
            $this->client()->fetchOrders($this->config(), '2026-07-01', '2026-07-31');
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('email and password', $e->getMessage());
            $this->assertStringNotContainsString('Imunify360', $e->getMessage());
        }
    }
}
