<?php

/**
 * The seeded Unity Wholesale menu (database/seeders/data/unity-homepage.json) against the live site's menu
 * (https://unitywholesales.com/, checked 2026-12-07): "Feature Product" and "Best Sellers" open their own pages
 * there, and the storefront has those pages (/featured, /best-sellers). The local CMS sent both to /shop.
 */
test('the seeded menu links open the storefront pages the live site opens', function () {
    $data = json_decode(file_get_contents(database_path('seeders/data/unity-homepage.json')), true, flags: JSON_THROW_ON_ERROR);
    $links = collect($data['site_settings']['nav_links'])->pluck('url', 'label')->all();

    expect($links)->toMatchArray([
        'Feature Product' => '/featured',
        'Best Sellers' => '/best-sellers',
        'New Arrivals' => '/new',
        'Contact Us' => '/contact',
        'Registration' => '/register',
    ])->and(array_keys($links))->toBe(['Feature Product', 'Best Sellers', 'New Arrivals', 'Contact Us', 'Registration']);
});
