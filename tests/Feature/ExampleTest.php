<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_application_redirects_root_and_serves_login(): void
    {
        $this->get('/')->assertRedirect('/admin');
        $this->get('/login')->assertStatus(200);
    }
}
