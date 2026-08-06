<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An /api path the server doesn't have must fail, not return the SPA.
 *
 * The catch-all used to answer any unmatched path with the HTML shell and a
 * 200. A JSON client then read `res.data?.data` off a string, got undefined,
 * and rendered an empty list — so an endpoint that hadn't been deployed yet was
 * indistinguishable from one that returned nothing.
 */
class ApiNotFoundTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unknown_api_path_is_a_404_not_the_spa(): void
    {
        $res = $this->getJson('/api/rider/definitely-not-a-route');

        $res->assertNotFound();
        $this->assertStringNotContainsString('<!DOCTYPE html', $res->getContent());
    }

    public function test_an_unknown_api_path_404s_for_browsers_too(): void
    {
        $res = $this->get('/api/some/missing/endpoint');

        $res->assertNotFound();
        $this->assertStringNotContainsString('<div id="root"', $res->getContent());
    }

    /** The SPA itself must still be served for real app routes. */
    public function test_app_routes_still_serve_the_spa(): void
    {
        $this->get('/dashboard/companies/whatever/exchange-orders')
            ->assertOk()
            ->assertSee('id="root"', false);
    }

    /** A path merely starting with "api" in a word is not an API path. */
    public function test_a_route_named_like_api_still_serves_the_spa(): void
    {
        $this->get('/apiary')->assertOk()->assertSee('id="root"', false);
    }
}
