<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_redirects_to_home(): void
    {
        $this->get('/')->assertRedirect('/home');
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/home')->assertRedirect(route('login'));
        $this->get('/login')->assertOk();
    }

    public function test_sign_in_introduces_clab_systems_with_skim_first_beside_the_form(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSeeInOrder([
                'System 1 of 9', 'Sistem SKIM',
                'images/systems/e-salary.jpg', 'System 2 of 9', 'e-Salary',
                'System 9 of 9', 'e-CLAB Online',
                'Sign in',
            ]);
    }
}
