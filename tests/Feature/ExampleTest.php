<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dashboard_returns_a_successful_response(): void
    {
        $user = User::factory()->superadmin()->create();

        $this->actingAs($user)->get('/')->assertOk();
    }
}
