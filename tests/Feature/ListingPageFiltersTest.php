<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Support\CatalogScope;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * The storefront's Sale, Featured and Best Sellers pages (found while comparing with the live site, 2026-12-07):
 * - /sale filtered one page of the whole catalogue in the browser, using a flag the API only sends to approved
 *   buyers, so it always said "No products found" under a count of the whole catalogue. ?on_sale=1 now filters on
 *   the server.
 * - the brand filter on those pages listed every brand (1,033 locally against 21 / 24 brands with a product there),
 *   so most brands led to an empty list. /api/brands now takes the same page filters.
 */
beforeEach(function () {
    CatalogScope::flush();

    $this->cat = Category::create(['erp_category_id' => 1, 'name' => 'CANDY', 'is_active' => true]);
    $this->other = Category::create(['erp_category_id' => 2, 'name' => 'VAPE', 'is_active' => true]);
    $brand = fn (int $id, string $name) => Brand::create(['erp_brand_id' => $id, 'name' => $name, 'is_active' => true]);
    $this->mars = $brand(1, 'MARS');
    $this->hershey = $brand(2, 'HERSHEY');
    $this->geek = $brand(3, 'GEEK BAR');
    $this->plain = $brand(4, 'PLAIN');

    // forceFill: is_featured and best_seller_rank are admin-only (not mass assignable).
    $make = function (string $name, array $attributes) {
        $product = (new Product)->forceFill(array_merge(
            ['name' => $name, 'regular_price' => 10, 'is_active' => true, 'in_stock' => true, 'category_id' => $this->cat->id], $attributes
        ));
        $product->save();

        return $product;
    };
    // On sale: a sale price below the regular price.
    $make('SNICKERS', ['brand_id' => $this->mars->id, 'sale_price' => 8]);
    // Not on sale: same price, higher "sale" price, no sale price.
    $make('KITKAT', ['brand_id' => $this->hershey->id, 'sale_price' => 10]);
    $make('REESES', ['brand_id' => $this->hershey->id, 'sale_price' => 12, 'is_featured' => true]);
    $make('PLAIN BAR', ['brand_id' => $this->plain->id]);
    // A group with one variant on sale (and featured, and ranked): the group is listed.
    $group = $make('GEEK BAR PULSE', ['brand_id' => $this->geek->id, 'type' => 'grouped', 'category_id' => $this->other->id]);
    $make('GEEK BAR PULSE BLUE', ['brand_id' => $this->geek->id, 'parent_id' => $group->id, 'category_id' => $this->other->id, 'sale_price' => 9, 'is_featured' => true, 'best_seller_rank' => 1]);
    // Inactive product on sale: never listed.
    $make('OLD BAR', ['brand_id' => $this->plain->id, 'sale_price' => 1, 'is_active' => false]);
    // Ranked best seller.
    $make('TWIX', ['brand_id' => $this->mars->id, 'best_seller_rank' => 2]);
});

$names = fn ($response) => collect($response->json('data'))->pluck('name')->sort()->values()->all();

test('?on_sale=1 lists only products below their regular price, a group through its variant', function () use ($names) {
    $response = $this->getJson('/api/products?on_sale=1')->assertOk();

    expect($names($response))->toBe(['GEEK BAR PULSE', 'SNICKERS'])
        ->and($response->json('meta.total'))->toBe(2);
    // Without the filter the list is unchanged.
    expect($this->getJson('/api/products')->json('meta.total'))->toBe(6);
});

test('?on_sale=1 works for guests without revealing prices or the sale flag', function () {
    $rows = collect($this->getJson('/api/products?on_sale=1')->assertOk()->json('data'));

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('on_sale')->unique()->all())->toBe([null])
        ->and($rows->pluck('current_price')->unique()->all())->toBe([null]);
});

test('approved buyers see the sale flag on the sale list', function () use ($names) {
    $buyer = User::factory()->create(['approval_status' => 'approved']);
    $rows = collect($this->actingAs($buyer, 'api')->getJson('/api/products?on_sale=1')->assertOk()->json('data'));

    expect($rows->firstWhere('name', 'SNICKERS')['on_sale'])->toBeTrue();
});

test('?on_sale combines with the other filters', function () use ($names) {
    expect($names($this->getJson("/api/products?on_sale=1&category_id={$this->cat->id}")))->toBe(['SNICKERS'])
        ->and($names($this->getJson("/api/products?on_sale=1&brand_id={$this->hershey->id}")))->toBe([])
        ->and($names($this->getJson('/api/products?on_sale=0')))->toHaveCount(6);
});

test('the brand filter of the Sale, Featured and Best Sellers pages lists only brands with a product there', function () use ($names) {
    expect($names($this->getJson('/api/brands?on_sale=1')->assertOk()))->toBe(['GEEK BAR', 'MARS'])
        ->and($names($this->getJson('/api/brands?featured=1')))->toBe(['GEEK BAR', 'HERSHEY'])
        ->and($names($this->getJson('/api/brands?best_seller=1')))->toBe(['GEEK BAR', 'MARS'])
        // with a category as well
        ->and($names($this->getJson("/api/brands?featured=1&category_id={$this->cat->id}")))->toBe(['HERSHEY'])
        ->and($names($this->getJson("/api/brands?on_sale=1&category_id={$this->other->id}")))->toBe(['GEEK BAR']);

    // Every brand the filter offers gives at least one product on that page.
    foreach (['on_sale', 'featured', 'best_seller'] as $flag) {
        foreach ($this->getJson("/api/brands?{$flag}=1")->json('data') as $brand) {
            expect($this->getJson("/api/products?{$flag}=1&brand_id={$brand['id']}")->json('meta.total'))->toBeGreaterThan(0);
        }
    }

    // No flag, or a false one: the full brand list, as before.
    expect($names($this->getJson('/api/brands')))->toBe(['GEEK BAR', 'HERSHEY', 'MARS', 'PLAIN'])
        ->and($names($this->getJson('/api/brands?featured=0')))->toBe(['GEEK BAR', 'HERSHEY', 'MARS', 'PLAIN']);
});

test('the new page filters must be true/false values', function () {
    foreach (['on_sale=abc', 'on_sale[]=1'] as $query) {
        $this->getJson("/api/products?{$query}")->assertUnprocessable();
        $this->getJson("/api/brands?{$query}")->assertUnprocessable();
    }
    foreach (['featured=abc', 'best_seller=x'] as $query) {
        $this->getJson("/api/brands?{$query}")->assertUnprocessable();
    }
});
