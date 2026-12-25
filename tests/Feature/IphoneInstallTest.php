<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * An iPhone installs the app from Safari, so what it needs has to be in the
 * pages themselves: the icon, the name, and the steps on /iphone.
 */
class IphoneInstallTest extends TestCase
{
    public function test_the_steps_open_without_signing_in(): void
    {
        $this->get('/iphone')
            ->assertOk()
            ->assertSee('Add to Home Screen')
            ->assertSee('rel="manifest"', false)
            ->assertDontSee('<div id="root"', false);
    }

    public function test_the_app_gives_an_iphone_its_icon_and_name(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('<div id="root"', false)
            ->assertSee('rel="apple-touch-icon"', false)
            ->assertSee('name="apple-mobile-web-app-title" content="Packrs"', false);
    }

    /** With a manifest here, Chrome on Android offers a second Packrs app. */
    public function test_the_app_page_does_not_offer_itself_to_android(): void
    {
        $this->get('/login')->assertDontSee('rel="manifest"', false);
    }

    public function test_every_file_the_pages_name_exists(): void
    {
        $html = $this->get('/iphone')->getContent().$this->get('/login')->getContent();
        preg_match_all('#(?:href|src)="(/iphone-install/[^"]+)"#', $html, $found);

        $manifest = json_decode(file_get_contents(public_path('iphone-install/manifest.json')), true);
        $this->assertSame('/', $manifest['start_url']);
        $this->assertSame('standalone', $manifest['display']);

        $files = array_unique(array_merge($found[1], array_column($manifest['icons'], 'src')));
        $this->assertGreaterThanOrEqual(5, count($files));
        foreach ($files as $file) {
            $this->assertFileExists(public_path(ltrim($file, '/')));
        }
    }
}
