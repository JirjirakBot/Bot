<?php

namespace Tests\Feature;

use Tests\TestCase;

class RootRedirectTest extends TestCase
{
    public function test_the_root_url_sends_visitors_to_the_web_panel(): void
    {
        $this->get('/')->assertRedirect('/admin');
    }
}
