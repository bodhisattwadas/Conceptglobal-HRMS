<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));

        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertSee('Concept HRMS');

        auth()->logout();
        $this->get('/login')->assertStatus(200)->assertSee('Sign in to continue.');
    }
}
