<?php

return [
    'default' => 'belajarcerdas',

    // Exact host or any subdomain of the host.
    'hosts' => [
        'pilar.belajarcerdas.id' => 'pilar',
        'pilar.sch.id' => 'pilar',
    ],

    'brands' => [
        'belajarcerdas' => [
            'key' => 'belajarcerdas',
            'name' => 'Belajar Cerdas',
            'page_title' => 'LMS - BelajarCerdas',
            'login_heading' => 'Selamat Datang di LMS Belajar Cerdas!',
            'login_subheading' => 'Silahkan masuk menggunakan akun Anda',
            'logo' => 'assets/images/logo-bc/white-logo-bc.svg',
            'logo_alt' => 'Belajar Cerdas',
            'favicon' => 'assets/images/favicon/favicon.svg',
            'favicon_type' => 'image/svg+xml',
            'background_color' => '#0071BC',
            'background_image' => 'assets/images/components/background-bc.svg',
            'background_gradient' => null,
            'primary_color' => '#0071BC',
            'primary_color_hover' => '#2563EB',
            'focus_ring_color' => 'rgba(0, 113, 188, 0.20)',
            'login_card_accent' => null,
        ],
        'pilar' => [
            'key' => 'pilar',
            'name' => 'Sekolah Pilar Indonesia',
            'page_title' => 'LMS - Sekolah Pilar Indonesia',
            'login_heading' => 'Selamat Datang di LMS Sekolah Pilar Indonesia!',
            'login_subheading' => 'Silahkan masuk menggunakan akun Anda',
            'logo' => 'assets/images/logo-pilar/white-logo-pilar.png',
            'logo_alt' => 'Sekolah Pilar Indonesia',
            'favicon' => 'assets/images/logo-pilar/favicon-pilar.png',
            'favicon_type' => 'image/png',
            'background_color' => '#002147',
            'background_image' => null,
            'background_gradient' => 'radial-gradient(circle at 18% 18%, rgba(255, 240, 0, 0.12), transparent 42%), linear-gradient(135deg, #002147 0%, #00152e 100%)',
            'primary_color' => '#002147',
            'primary_color_hover' => '#00152e',
            'focus_ring_color' => 'rgba(0, 33, 71, 0.20)',
            'login_card_accent' => '#FFF000',
        ],
    ],
];
