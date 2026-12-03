<?php

namespace Tests\Feature;

use Tests\TestCase;

class BrandingLoginTest extends TestCase
{
    public function test_default_brand_renders_on_belajarcerdas_host(): void
    {
        $response = $this->get('http://demo.belajarcerdas.id/login');

        $response->assertOk()
            ->assertSee('assets/images/logo-bc/white-logo-bc.svg', false)
            ->assertSee('Selamat Datang di LMS Belajar Cerdas!', false)
            ->assertSee('#0071BC', false)
            ->assertSee('LMS - BelajarCerdas', false)
            ->assertDontSee('logo-pilar/white-logo-pilar.png', false);
    }

    public function test_pilar_brand_renders_on_pilar_host(): void
    {
        $response = $this->get('http://pilar.belajarcerdas.id/login');

        $response->assertOk()
            ->assertSee('assets/images/logo-pilar/white-logo-pilar.png', false)
            ->assertSee('Selamat Datang di LMS Sekolah Pilar Indonesia!', false)
            ->assertSee('#002147', false)
            ->assertSee('#FFF000', false)
            ->assertSee('favicon-pilar.png', false)
            ->assertSee('LMS - Sekolah Pilar Indonesia', false)
            ->assertDontSee('logo-bc/white-logo-bc.svg', false);
    }

    public function test_pilar_brand_renders_on_pilar_subdomain(): void
    {
        $response = $this->get('http://demo.pilar.belajarcerdas.id/login');

        $response->assertOk()
            ->assertSee('assets/images/logo-pilar/white-logo-pilar.png', false)
            ->assertSee('Selamat Datang di LMS Sekolah Pilar Indonesia!', false)
            ->assertDontSee('logo-bc/white-logo-bc.svg', false);
    }

    public function test_default_brand_renders_on_unknown_host(): void
    {
        $response = $this->get('http://unknown.example/login');

        $response->assertOk()
            ->assertSee('assets/images/logo-bc/white-logo-bc.svg', false)
            ->assertSee('Selamat Datang di LMS Belajar Cerdas!', false)
            ->assertDontSee('logo-pilar/white-logo-pilar.png', false);
    }
}
