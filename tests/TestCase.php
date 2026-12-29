<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * A request may give itself a time limit, which in PHP lasts for the whole
     * process. Left on, a test that makes one stops the suite minutes later.
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        set_time_limit(0);
    }
}
