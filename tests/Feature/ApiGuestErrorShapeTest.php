<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An /api request that fails must come back as JSON, whatever the caller's
 * Accept header says.
 *
 * Laravel's handler otherwise branches on expectsJson(), and the web branch
 * for a guest is redirect()->guest($e->redirectTo($request) ?? route('login')).
 * There is no route named `login` here, so an unauthenticated request without
 * Accept: application/json 500'd with "Route [login] not defined" instead of
 * 401ing. The SPA always sends the JSON header, so this only ever surfaced to
 * monitors, crawlers and curl — as a 500 apiece.
 */
class ApiGuestErrorShapeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_hitting_a_protected_endpoint_gets_401_not_500(): void
    {
        $res = $this->get('/api/users');

        $res->assertUnauthorized();
        $this->assertStringNotContainsString('Route [login] not defined', $res->getContent());
    }

    /** The same request from a JSON client keeps behaving as it always did. */
    public function test_a_json_client_still_gets_401(): void
    {
        $this->getJson('/api/users')->assertUnauthorized();
    }

    /** The failure is JSON, not an HTML error page. */
    public function test_the_401_body_is_json(): void
    {
        $res = $this->get('/api/users');

        $this->assertStringContainsString('application/json', $res->headers->get('content-type'));
        $this->assertIsArray($res->json());
    }

    /**
     * Non-API routes are untouched — the SPA catch-all still serves the shell
     * for app paths rather than being dragged into the JSON branch.
     */
    public function test_app_routes_are_unaffected(): void
    {
        $this->get('/dashboard/companies')->assertOk()->assertSee('id="root"', false);
    }
}
