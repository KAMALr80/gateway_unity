<?php

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * GET /api/products?in_stock=true lists what is in stock and ?in_stock=false what is out of stock, e.g. within
 * the CIGARETTES category. false used to be ignored, so it listed everything.
 */
beforeEach(function () {
    $this->cigarettes = Category::create(['name' => 'CIGARETTES', 'slug' => 'cigarettes', 'is_active' => true]);
    $other            = Category::create(['name' => 'CIGARETTE PAPER', 'slug' => 'cigarette-paper', 'is_active' => true]);

    $item = fn (string $name, bool $inStock, array $extra = []) => Product::create(array_merge([
        'name' => $name, 'regular_price' => 10, 'is_active' => true, 'in_stock' => $inStock, 'category_id' => $this->cigarettes->id,
    ], $extra));

    $item('Marlboro carton', true);
    $item('Newport carton', false);
    $group = $item('305 Cigarettes', true, ['type' => 'grouped']);
    $item('305 Cigarettes - Menthol', true, ['type' => 'variable', 'parent_id' => $group->id]);
    $item('305 Cigarettes - Red', false, ['type' => 'variable', 'parent_id' => $group->id]);
    $sold = $item('24/7 Cigarettes', false, ['type' => 'grouped']);
    $item('24/7 Cigarettes - Gold', false, ['type' => 'variable', 'parent_id' => $sold->id]);
    $item('Zig-Zag papers', false, ['category_id' => $other->id]);
});

function stockNames($test, string $query): array
{
    return collect($test->getJson("/api/products?category_id={$test->cigarettes->id}&sort=name_asc{$query}")->assertOk()->json('data'))
        ->pluck('name')->all();
}

test('in_stock=true lists only what is in stock', function () {
    foreach (['true', '1', 'yes'] as $value) {
        expect(stockNames($this, "&in_stock={$value}"))->toBe(['305 Cigarettes', 'Marlboro carton']);
    }
});

test('in_stock=false lists only what is out of stock', function () {
    foreach (['false', '0', 'no'] as $value) {
        expect(stockNames($this, "&in_stock={$value}"))->toBe(['24/7 Cigarettes', 'Newport carton']);
    }

    // With variations listed on their own, the out-of-stock ones show too.
    expect(stockNames($this, '&in_stock=false&include_children=true'))
        ->toBe(['24/7 Cigarettes', '24/7 Cigarettes - Gold', '305 Cigarettes - Red', 'Newport carton']);
});

test('without a true/false value, both are listed', function () {
    $all = ['24/7 Cigarettes', '305 Cigarettes', 'Marlboro carton', 'Newport carton'];

    expect(stockNames($this, ''))->toBe($all)
        ->and(stockNames($this, '&in_stock='))->toBe($all)
        ->and(stockNames($this, '&in_stock=maybe'))->toBe($all);
});

test('true and false are cached separately', function () {
    expect(stockNames($this, '&in_stock=true'))->toBe(['305 Cigarettes', 'Marlboro carton'])
        ->and(stockNames($this, '&in_stock=false'))->toBe(['24/7 Cigarettes', 'Newport carton'])
        ->and(stockNames($this, '&in_stock=true'))->toBe(['305 Cigarettes', 'Marlboro carton']);
});
