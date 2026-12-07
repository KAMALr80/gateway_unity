<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\User;
use App\Support\CatalogScope;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** GET /api/products/suggest — the header search suggestions (client report #7). */
beforeEach(function () {
    CatalogScope::flush();

    $this->cat = Category::create(['erp_category_id' => 1, 'name' => 'PAPERS', 'is_active' => true]);
    $this->other = Category::create(['erp_category_id' => 2, 'name' => 'VAPE', 'is_active' => true]);
    $raw = Brand::create(['erp_brand_id' => 1, 'name' => 'RAW', 'is_active' => true]);

    $make = fn (string $name, array $attributes = []) => Product::create(array_merge(
        ['name' => $name, 'regular_price' => 9.5, 'sale_price' => 8, 'is_active' => true, 'in_stock' => true, 'category_id' => $this->cat->id, 'brand_id' => $raw->id],
        $attributes
    ));
    $this->classic = $make('RAW CLASSIC 1 1/4', ['sku' => '11004']);
    $this->organic = $make('ORGANIC HEMP BY RAW', ['sku' => '22001']);
    $this->cones = $make('RAW CONES 50CT', ['sku' => '33001']);
    $this->group = $make('GEEK BAR PULSE', ['type' => 'grouped', 'sku' => null, 'category_id' => $this->other->id]);
    $make('GEEK BAR PULSE WATERMELON ICE', ['parent_id' => $this->group->id, 'sku' => '55501', 'category_id' => $this->other->id]);
    $make('RAW HIDDEN', ['sku' => '99999', 'is_active' => false]);
    ProductBarcode::create(['product_id' => $this->cones->id, 'code' => '716165177845']);
});

$names = fn ($response) => collect($response->json('data'))->pluck('name')->all();

test('suggests products by name, best match first, with only light fields and no prices', function () use ($names) {
    $response = $this->getJson('/api/products/suggest?q=raw')->assertOk();

    // Names starting with the text come before names containing it; inactive products never appear.
    expect($names($response))->toBe(['RAW CLASSIC 1 1/4', 'RAW CONES 50CT', 'ORGANIC HEMP BY RAW'])
        ->and(array_keys($response->json('data.0')))->toBe(['id', 'name', 'sku', 'brand', 'image', 'image_variants'])
        ->and($response->json('data.0.brand'))->toBe('RAW')
        ->and($response->getContent())->not->toContain('price')
        ->and($response->json('query'))->toBe('raw');
});

test('prices stay out for an approved buyer too', function () {
    $buyer = User::factory()->create(['approval_status' => 'approved']);
    $this->withToken(auth('api')->login($buyer))->getJson('/api/products/suggest?q=raw')
        ->assertOk()->assertJsonCount(3, 'data');
    expect($this->getJson('/api/products/suggest?q=raw')->getContent())->not->toContain('price');
});

test('matches a SKU, a barcode, and a code typed with or without its leading 0', function () use ($names) {
    expect($names($this->getJson('/api/products/suggest?q=22001')))->toBe(['ORGANIC HEMP BY RAW'])
        ->and($names($this->getJson('/api/products/suggest?q=716165177845')))->toBe(['RAW CONES 50CT'])
        ->and($names($this->getJson('/api/products/suggest?q=0716165177845')))->toBe(['RAW CONES 50CT'])
        ->and($names($this->getJson('/api/products/suggest?q=011004')))->toBe(['RAW CLASSIC 1 1/4']);
});

test('a matching variation suggests its group once', function () use ($names) {
    expect($names($this->getJson('/api/products/suggest?q=watermelon')))->toBe(['GEEK BAR PULSE'])
        ->and($names($this->getJson('/api/products/suggest?q=55501')))->toBe(['GEEK BAR PULSE'])
        ->and($names($this->getJson('/api/products/suggest?q=geek bar')))->toBe(['GEEK BAR PULSE']);
});

test('returns at most 8 suggestions', function () {
    foreach (range(1, 12) as $i) {
        Product::create(['name' => "RAW EXTRA {$i}", 'regular_price' => 1, 'is_active' => true, 'in_stock' => true]);
    }
    $this->getJson('/api/products/suggest?q=raw')->assertOk()->assertJsonCount(8, 'data');
});

test('short, empty or wildcard-only text finds nothing; nothing matching is an empty list', function () {
    foreach (['r', ' r ', '%%', '__', 'zzzzzz'] as $q) {
        $this->getJson('/api/products/suggest?q=' . urlencode($q))->assertOk()->assertJsonPath('data', []);
    }
});

test('bad input is a 422, never a database error', function () {
    foreach (['', '?q=%20%20', '?q[]=x', '?q[a]=x', '?q=' . str_repeat('a', 101)] as $query) {
        $response = $this->getJson('/api/products/suggest' . $query)->assertUnprocessable()->assertJsonValidationErrors('q');
        expect($response->getContent())->not->toContain('SQLSTATE');
    }
    // Quotes and SQL text are just text.
    $this->getJson('/api/products/suggest?q=' . urlencode("raw' OR 1=1 --"))->assertOk()->assertJsonPath('data', []);
});

test('is rate limited', function () {
    foreach (range(1, 120) as $i) {
        $this->getJson('/api/products/suggest?q=raw')->assertOk();
    }
    $this->getJson('/api/products/suggest?q=raw')->assertStatus(429);
});

test('a scoped account is only offered products of its category, even after others filled the cache', function () use ($names) {
    $reviewer = User::factory()->create(['approval_status' => 'approved']);
    $reviewer->forceFill(['catalog_category_id' => $this->other->id])->save();
    $token = auth('api')->login($reviewer);
    app('auth')->forgetGuards();
    app('tymon.jwt')->unsetToken();

    expect($names($this->getJson('/api/products/suggest?q=raw')))->toHaveCount(3);
    app('auth')->forgetGuards();
    expect($names($this->withToken($token)->getJson('/api/products/suggest?q=raw')))->toBe([])
        ->and($names($this->withToken($token)->getJson('/api/products/suggest?q=geek')))->toBe(['GEEK BAR PULSE']);
});
