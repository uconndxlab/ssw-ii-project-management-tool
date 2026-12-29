<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // CI only builds assets for the browser tests, and some views call @vite directly.
        $this->withoutVite();
    }
}
