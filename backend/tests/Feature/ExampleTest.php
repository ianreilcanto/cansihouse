<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_public_homepage_shows_the_api_overview(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('Cansi House 3 | API overview')
            ->assertSee('/api/v1/customer/table-sessions')
            ->assertSee('/sanctum/csrf-cookie')
            ->assertSee('does not check database connectivity')
            ->assertDontSee('/api/v1/admin/');
    }
}
