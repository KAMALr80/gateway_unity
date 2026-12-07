<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\CacheService;
use App\Support\CatalogScope;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Storefront filters (client report #6): brands of a category, several brands at once, sub-categories.
 * Fixtures are made up here because the real catalogue has no product with a sub-category yet.
 */
beforeEach(function () {
    CatalogScope::flush();

    $this->candy = Category::create(['erp_category_id' => 1, 'name' => 'CANDY', 'is_active' => true]);
    $this->gum = Category::create(['erp_category_id' => 2, 'name' => 'GUM', 'parent_id' => $this->candy->id, 'is_active' => true]);
    $this->empty = Category::create(['erp_category_id' => 3, 'name' => 'test', 'parent_id' => $this->candy->id, 'is_active' => true]);
    $this->vape = Category::create(['erp_category_id' => 4, 'name' => 'VAPE', 'is_active' => true]);

    $this->mars = Brand::create(['erp_brand_id' => 1, 'name' => 'MARS', 'is_active' => true]);
    $this->trident = Brand::create(['erp_brand_id' => 2, 'name' => 'TRIDENT', 'is_active' => true]);
    $this->geek = Brand::create(['erp_brand_id' => 3, 'name' => 'GEEK BAR', 'is_active' => true]);
    $this->retired = Brand::create(['erp_brand_id' => 4, 'name' => 'RETIRED', 'is_active' => false]);
    $this->onlyInactive = Brand::create(['erp_brand_id' => 5, 'name' => 'GONE', 'is_active' => true]);

    $make = fn (string $name, array $attributes) => Product::create(array_merge(
        ['name' => $name, 'regular_price' => 5, 'is_active' => true, 'in_stock' => true], $attributes
    ));
    $this->snickers = $make('SNICKERS', ['category_id' => $this->candy->id, 'brand_id' => $this->mars->id]);
    $this->twix = $make('TWIX', ['category_id' => $this->candy->id, 'brand_id' => $this->mars->id]);
    $this->trident1 = $make('TRIDENT MINT', ['category_id' => $this->candy->id, 'sub_category_id' => $this->gum->id, 'brand_id' => $this->trident->id]);
    $this->geek1 = $make('GEEK BAR PULSE', ['category_id' => $this->vape->id, 'brand_id' => $this->geek->id, 'type' => 'grouped']);
    $make('GEEK BAR PULSE BLUE', ['category_id' => $this->vape->id, 'brand_id' => $this->geek->id, 'parent_id' => $this->geek1->id]);
    $make('OLD BRAND BAR', ['category_id' => $this->candy->id, 'brand_id' => $this->retired->id]);
    $make('DISCONTINUED BAR', ['category_id' => $this->candy->id, 'brand_id' => $this->onlyInactive->id, 'is_active' => false]);
});

$names = fn ($response) => collect($response->json('data'))->pluck('name')->sort()->values()->all();

test('brands of a category are the active brands of its active listed products', function () use ($names) {
    expect($names($this->getJson("/api/brands?category_id={$this->candy->id}")->assertOk()))->toBe(['MARS', 'TRIDENT'])
        ->and($names($this->getJson("/api/brands?category_id={$this->vape->id}")))->toBe(['GEEK BAR'])
        ->and($names($this->getJson("/api/brands?category_id={$this->candy->id}&sub_category_id={$this->gum->id}")))->toBe(['TRIDENT'])
        ->and($this->getJson('/api/brands?category_id=999999')->assertOk()->json('data'))->toBe([]);

    // Without a category the brand list is unchanged: every active brand.
    expect($names($this->getJson('/api/brands')))->toBe(['GEEK BAR', 'GONE', 'MARS', 'TRIDENT']);
});

test('the brands of a category follow product changes', function () use ($names) {
    expect($names($this->getJson("/api/brands?category_id={$this->vape->id}")))->toBe(['GEEK BAR']);

    // A product moves; the ERP sync clears product lists, and the derived brand list with them.
    $this->twix->update(['category_id' => $this->vape->id]);
    app(CacheService::class)->invalidateProductLists();
    expect($names($this->getJson("/api/brands?category_id={$this->vape->id}")))->toBe(['GEEK BAR', 'MARS']);

    // A brand is switched off: the brand sync clears it from every derived list.
    $this->mars->update(['is_active' => false]);
    app(CacheService::class)->invalidateBrand($this->mars->id);
    expect($names($this->getJson("/api/brands?category_id={$this->vape->id}")))->toBe(['GEEK BAR']);
});

test('brand and category ids must be whole numbers', function () {
    foreach (['category_id=abc', 'category_id[]=1', 'sub_category_id=0', 'sub_category_id=x'] as $query) {
        $this->getJson("/api/brands?{$query}")->assertUnprocessable();
        $this->getJson("/api/products?{$query}")->assertUnprocessable();
    }
});

test('products can be filtered by several brands, given as a list, an array or one id', function () use ($names) {
    $both = "{$this->mars->id},{$this->trident->id}";
    expect($names($this->getJson("/api/products?brand_id={$both}")->assertOk()))->toBe(['SNICKERS', 'TRIDENT MINT', 'TWIX'])
        ->and($names($this->getJson("/api/products?brand_id[]={$this->mars->id}&brand_id[]={$this->geek->id}")))->toBe(['GEEK BAR PULSE', 'SNICKERS', 'TWIX'])
        ->and($names($this->getJson("/api/products?brand_id={$this->trident->id}")))->toBe(['TRIDENT MINT'])
        // Combined with a category: brands outside it add nothing.
        ->and($names($this->getJson("/api/products?category_id={$this->candy->id}&brand_id={$this->mars->id},{$this->geek->id}")))->toBe(['SNICKERS', 'TWIX']);

    // The same brands in another order or repeated are the same list (and the same cache entry).
    $this->getJson("/api/products?brand_id={$this->trident->id},{$this->mars->id},{$this->mars->id}")->assertJsonPath('meta.total', 3);
});

test('bad brand ids are a 422, never a database error', function () {
    foreach (['brand_id=abc', 'brand_id=1,x', 'brand_id=-1', 'brand_id[]=1&brand_id[][]=2', 'brand_id=' . implode(',', range(1, 51))] as $query) {
        $response = $this->getJson("/api/products?{$query}")->assertUnprocessable()->assertJsonValidationErrors('brand_id');
        expect($response->getContent())->not->toContain('SQLSTATE');
    }
    // Empty values are ignored, as before.
    $this->getJson('/api/products?brand_id=')->assertOk()->assertJsonPath('meta.total', 5);
});

test('a sub-category lists its products, with paging counted after the filter', function () use ($names) {
    expect($names($this->getJson("/api/products?category_id={$this->candy->id}&sub_category_id={$this->gum->id}")))->toBe(['TRIDENT MINT'])
        ->and($this->getJson("/api/products?category_id={$this->candy->id}&sub_category_id={$this->empty->id}")->json('meta.total'))->toBe(0)
        ->and($this->getJson("/api/products?category_id={$this->candy->id}&per_page=1&page=2")->json('meta'))
        ->toMatchArray(['total' => 4, 'last_page' => 4, 'current_page' => 2]);
});

test('sub-categories report how many products they list, so empty ones can be hidden', function () {
    $children = collect($this->getJson('/api/categories')->assertOk()->json('data'))->firstWhere('id', $this->candy->id)['children'];
    expect(collect($children)->pluck('products_count', 'name')->all())->toBe(['GUM' => 1, 'test' => 0]);

    $detail = $this->getJson("/api/categories/{$this->candy->id}")->assertOk()->json('children');
    expect(collect($detail)->pluck('products_count', 'name')->all())->toBe(['GUM' => 1, 'test' => 0]);

    // Counts follow products even though the category tree is cached for a day.
    $this->snickers->update(['sub_category_id' => $this->empty->id]);
    app(CacheService::class)->invalidateProductLists();
    $detail = $this->getJson("/api/categories/{$this->candy->id}")->json('children');
    expect(collect($detail)->pluck('products_count', 'name')->all())->toBe(['GUM' => 1, 'test' => 1]);
});

test('a scoped account sees only brands and counts of its own category', function () use ($names) {
    $reviewer = User::factory()->create(['approval_status' => 'approved']);
    $reviewer->forceFill(['catalog_category_id' => $this->candy->id, 'catalog_hidden_product_ids' => [$this->trident1->id]])->save();
    $token = auth('api')->login($reviewer);
    // Each request starts with no user, as a fresh server process would.
    $guest = function () {
        app('auth')->forgetGuards();
        app('tymon.jwt')->unsetToken();
    };

    // Filled for everyone first, so a leak through the shared cache would show.
    $guest();
    expect($names($this->getJson("/api/brands?category_id={$this->vape->id}")))->toBe(['GEEK BAR']);
    $this->getJson("/api/brands?category_id={$this->candy->id}");
    $guest();

    expect($names($this->withToken($token)->getJson("/api/brands?category_id={$this->vape->id}")))->toBe([])
        ->and($names($this->withToken($token)->getJson("/api/brands?category_id={$this->candy->id}")))->toBe(['MARS']);
    $gum = collect($this->withToken($token)->getJson("/api/categories/{$this->candy->id}")->json('children'))->firstWhere('name', 'GUM');
    expect($gum['products_count'])->toBe(0);
});
