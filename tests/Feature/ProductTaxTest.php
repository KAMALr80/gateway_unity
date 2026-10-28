<?php

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * ?contact_id= on the products list and detail adds each product's state tax for that customer, from the rule
 * the ERP's product sync sends (OrderTax::catalogTax).
 */
function syncTaxedProducts($test, array $products)
{
    config(['services.erp.internal_key' => 'test-key']);

    return $test->withHeader('X-Internal-Key', 'test-key')->postJson('/internal/products/sync', ['products' => $products]);
}

beforeEach(function () {
    syncTaxedProducts($this, [
        ['erp_product_id' => '1', 'name' => 'A Vape', 'regular_price' => 12, 'tax' => ['id' => 5, 'name' => 'GA vape tax', 'state' => 'Georgia', 'amount' => 0.5, 'per_quantity' => 1]],
        ['erp_product_id' => '2', 'name' => 'B Cigars', 'regular_price' => 30, 'tax' => ['id' => 7, 'name' => 'Per ten', 'state' => null, 'amount' => 1.25, 'per_quantity' => 10]],
        ['erp_product_id' => '3', 'name' => 'C Florida only', 'regular_price' => 5, 'tax' => ['id' => 9, 'name' => 'FL tax', 'state' => 'Florida', 'amount' => 0.2]],
        ['erp_product_id' => '4', 'name' => 'D Gloves', 'regular_price' => 3, 'tax' => null],
        ['erp_product_id' => 'GROUP#5', 'name' => 'E Wraps', 'type' => 'grouped', 'regular_price' => 2, 'tax' => ['id' => 5, 'name' => 'GA vape tax', 'state' => 'Georgia', 'amount' => 0.5]],
        ['erp_product_id' => 'VAR#51', 'parent_erp_id' => 'GROUP#5', 'name' => 'E Wraps - Mango', 'type' => 'variable', 'regular_price' => 2, 'tax' => ['id' => 5, 'name' => 'GA vape tax', 'state' => 'Georgia', 'amount' => 0.5]],
    ])->assertOk()->assertJsonPath('errors', []);

    $this->georgia = User::factory()->create(['approval_status' => 'approved', 'erp_contact_id' => 77, 'state' => 'Georgia']);
});

function taxesByName(array $products): array
{
    return collect($products)->mapWithKeys(fn ($p) => [$p['name'] => $p['tax']])->all();
}

it('adds each product\'s tax for the customer\'s state', function () {
    $res = $this->actingAs($this->georgia, 'api')->getJson('/api/products?contact_id=77&sort=name_asc')->assertOk();

    expect(taxesByName($res->json('data')))->toBe([
        'A Vape'         => ['id' => 5, 'name' => 'GA vape tax', 'amount' => '0.50', 'per_quantity' => 1],
        'B Cigars'       => ['id' => 7, 'name' => 'Per ten', 'amount' => '1.25', 'per_quantity' => 10],
        'C Florida only' => null,
        'D Gloves'       => null,
        'E Wraps'        => ['id' => 5, 'name' => 'GA vape tax', 'amount' => '0.50', 'per_quantity' => 1],
    ])->and($res->json('meta.tax'))->toBe(['contact_id' => 77, 'state' => 'Georgia']);
});

it('compares states without case, and a customer without a state gets only rules for every state', function () {
    $lower = User::factory()->create(['approval_status' => 'approved', 'erp_contact_id' => 78, 'state' => 'georgia']);
    expect(taxesByName($this->actingAs($lower, 'api')->getJson('/api/products?contact_id=78')->json('data'))['A Vape'])->not->toBeNull();

    $stateless = User::factory()->create(['approval_status' => 'approved', 'erp_contact_id' => 79, 'state' => null]);
    $taxes = taxesByName($this->actingAs($stateless, 'api')->getJson('/api/products?contact_id=79')->json('data'));
    expect($taxes['A Vape'])->toBeNull()->and($taxes['B Cigars']['amount'])->toBe('1.25');
});

it('leaves products as before without contact_id', function () {
    $res = $this->actingAs($this->georgia, 'api')->getJson('/api/products')->assertOk();

    expect(array_key_exists('tax', $res->json('data.0')))->toBeFalse()
        ->and($res->json('meta.tax'))->toBeNull();
});

it('never mixes customers through the cache', function () {
    $florida = User::factory()->create(['approval_status' => 'approved', 'erp_contact_id' => 80, 'state' => 'Florida']);

    $ga = taxesByName($this->actingAs($this->georgia, 'api')->getJson('/api/products?contact_id=77')->json('data'));
    $fl = taxesByName($this->actingAs($florida, 'api')->getJson('/api/products?contact_id=80')->json('data'));
    $again = $this->actingAs($this->georgia, 'api')->getJson('/api/products')->json('data.0');

    expect($ga['A Vape'])->not->toBeNull()->and($ga['C Florida only'])->toBeNull()
        ->and($fl['A Vape'])->toBeNull()->and($fl['C Florida only']['amount'])->toBe('0.20')
        ->and(array_key_exists('tax', $again))->toBeFalse();
});

it('adds the tax to a product\'s detail and its variations', function () {
    $group = Product::where('erp_product_id', 'GROUP#5')->first();

    $this->actingAs($this->georgia, 'api')->getJson("/api/products/{$group->id}?contact_id=77")
        ->assertOk()
        ->assertJsonPath('tax.amount', '0.50')
        ->assertJsonPath('children.0.name', 'E Wraps - Mango')
        ->assertJsonPath('children.0.tax.amount', '0.50');

    // Cached detail, other customer.
    $florida = User::factory()->create(['approval_status' => 'approved', 'erp_contact_id' => 80, 'state' => 'Florida']);
    $this->actingAs($florida, 'api')->getJson("/api/products/{$group->id}?contact_id=80")
        ->assertOk()
        ->assertJsonPath('tax', null)
        ->assertJsonPath('children.0.tax', null);
});

it('only shows a signed-in, approved customer their own tax', function () {
    $this->getJson('/api/products?contact_id=77')->assertUnauthorized();

    $pending = User::factory()->create(['approval_status' => 'pending', 'erp_contact_id' => 81]);
    $this->actingAs($pending, 'api')->getJson('/api/products?contact_id=81')->assertForbidden();

    $this->actingAs($this->georgia, 'api')->getJson('/api/products?contact_id=78')->assertForbidden();

    $unlinked = User::factory()->create(['approval_status' => 'approved', 'erp_contact_id' => null]);
    $this->actingAs($unlinked, 'api')->getJson('/api/products?contact_id=1')->assertForbidden();

    $this->actingAs($this->georgia, 'api')->getJson('/api/products?contact_id=abc')->assertStatus(422);
});

it('keeps the tax rule when the ERP sends none (older module) and clears it on null', function () {
    syncTaxedProducts($this, [['erp_product_id' => '1', 'name' => 'A Vape', 'regular_price' => 12]]);
    expect(Product::where('erp_product_id', '1')->value('tax_rule_id'))->toBe(5);

    syncTaxedProducts($this, [['erp_product_id' => '1', 'name' => 'A Vape', 'regular_price' => 12, 'tax' => null]]);
    expect(Product::where('erp_product_id', '1')->first()->only(['tax_rule_id', 'tax_amount', 'tax_state']))
        ->toBe(['tax_rule_id' => null, 'tax_amount' => null, 'tax_state' => null]);
});
