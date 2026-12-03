<?php

namespace Tests\Unit;

use App\Support\Branding;
use Tests\TestCase;

class BrandingResolverTest extends TestCase
{
    /**
     * Keys every brand must declare. `background_gradient`, `background_image`
     * and `login_card_accent` are allowed to be null because a brand may use a
     * gradient instead of an image (or no accent at all).
     */
    private const REQUIRED_KEYS = [
        'key',
        'name',
        'page_title',
        'login_heading',
        'login_subheading',
        'logo',
        'logo_alt',
        'favicon',
        'favicon_type',
        'background_color',
        'primary_color',
        'primary_color_hover',
        'focus_ring_color',
    ];

    private const NULLABLE_KEYS = [
        'background_image',
        'background_gradient',
        'login_card_accent',
    ];

    public function test_exact_host_resolves_to_pilar(): void
    {
        $this->assertSame('pilar', Branding::brandKeyForHost('pilar.belajarcerdas.id'));
        $this->assertSame('pilar', Branding::brandKeyForHost('pilar.sch.id'));
    }

    public function test_host_matching_is_case_insensitive(): void
    {
        $this->assertSame('pilar', Branding::brandKeyForHost('PILAR.belajarcerdas.id'));
    }

    public function test_any_subdomain_of_a_configured_host_resolves_to_its_brand(): void
    {
        $this->assertSame('pilar', Branding::brandKeyForHost('demo.pilar.belajarcerdas.id'));
    }

    public function test_subdomain_of_the_default_host_resolves_to_the_default_brand(): void
    {
        $this->assertSame('belajarcerdas', Branding::brandKeyForHost('demo.belajarcerdas.id'));
    }

    public function test_suffix_match_requires_a_dot_boundary(): void
    {
        $this->assertSame('belajarcerdas', Branding::brandKeyForHost('evilpilar.belajarcerdas.id'));
    }

    public function test_null_and_empty_hosts_fall_back_to_the_default_brand(): void
    {
        $this->assertSame('belajarcerdas', Branding::brandKeyForHost(null));
        $this->assertSame('belajarcerdas', Branding::brandKeyForHost(''));
    }

    public function test_trailing_dot_fqdn_still_matches(): void
    {
        $this->assertSame('pilar', Branding::brandKeyForHost('pilar.belajarcerdas.id.'));
        $this->assertSame('pilar', Branding::brandKeyForHost('PILAR.BELAJARCERDAS.ID.'));
    }

    public function test_host_that_is_only_dots_falls_back_to_the_default_brand(): void
    {
        $this->assertSame('belajarcerdas', Branding::brandKeyForHost('.'));
        $this->assertSame('belajarcerdas', Branding::brandKeyForHost('...'));
    }

    public function test_for_host_returns_the_pilar_brand_array(): void
    {
        $brand = Branding::forHost('pilar.belajarcerdas.id');

        $this->assertSame('pilar', $brand['key']);
        $this->assertSame('Sekolah Pilar Indonesia', $brand['name']);
        $this->assertSame('assets/images/logo-pilar/white-logo-pilar.png', $brand['logo']);
        $this->assertSame('image/png', $brand['favicon_type']);
        $this->assertSame('#002147', $brand['primary_color']);
        $this->assertSame('#FFF000', $brand['login_card_accent']);
    }

    public function test_unknown_host_and_null_host_return_the_same_default_brand(): void
    {
        $this->assertSame(Branding::forHost(null), Branding::forHost('unknown.test'));
    }

    public function test_dangling_host_mapping_is_ignored_and_resolution_keeps_looking(): void
    {
        config()->set('branding.hosts', [
            'foo.test' => 'brand-that-does-not-exist',
            'test' => 'pilar',
        ]);

        // First matching entry is broken; the shorter suffix still matches.
        $this->assertSame('pilar', Branding::brandKeyForHost('foo.test'));

        config()->set('branding.hosts', [
            'bar.test' => 'brand-that-does-not-exist',
        ]);

        // Only broken mappings left: fall back to the default brand.
        $this->assertSame('belajarcerdas', Branding::brandKeyForHost('bar.test'));
        $this->assertSame(Branding::forHost(null), Branding::forHost('bar.test'));
    }

    public function test_every_brand_declares_all_required_keys(): void
    {
        $brands = config('branding.brands');

        $this->assertIsArray($brands);
        $this->assertNotEmpty($brands);

        foreach ($brands as $key => $brand) {
            $this->assertIsArray($brand, "Brand [{$key}] must be an array.");

            foreach (self::REQUIRED_KEYS as $required) {
                $this->assertArrayHasKey($required, $brand, "Brand [{$key}] is missing [{$required}].");
                $this->assertNotNull($brand[$required], "Brand [{$key}] has a null [{$required}].");
                $this->assertNotSame('', $brand[$required], "Brand [{$key}] has an empty [{$required}].");
            }

            foreach (self::NULLABLE_KEYS as $nullable) {
                $this->assertArrayHasKey($nullable, $brand, "Brand [{$key}] is missing [{$nullable}].");
            }

            $this->assertSame((string) $key, $brand['key'], "Brand [{$key}] declares a mismatched key.");
        }
    }

    public function test_current_resolves_the_bound_request_host(): void
    {
        $this->assertSame(
            Branding::forHost(app('request')->getHost()),
            Branding::current()
        );
    }
}
