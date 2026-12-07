<?php

use App\Models\Address;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Client report #32/#33: countries are ISO codes, US/Canadian states come from a list and are stored by full
// name (what the ERP expects), and every rejected field gets its own message.

function regionUser(): User
{
    return User::factory()->create(['approval_status' => 'approved']);
}

function regionAddress(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Jane', 'last_name' => 'Doe', 'address_1' => '939 Carl Vinson Pkwy',
        'city' => 'Centerville', 'state' => 'Georgia', 'postcode' => '31028', 'country' => 'US', 'phone' => '4783095330',
    ], $overrides);
}

test('a US address is stored with the full state name, given by name or by code in any case', function (string $given) {
    $this->actingAs(regionUser(), 'api')->postJson('/api/addresses', regionAddress(['state' => $given]))
        ->assertCreated()->assertJsonPath('data.state', 'Georgia')->assertJsonPath('data.country', 'US');
})->with(['Georgia', 'GA', 'ga', ' georgia ']);

test('a Canadian address works with a province', function () {
    $this->actingAs(regionUser(), 'api')
        ->postJson('/api/addresses', regionAddress(['country' => 'CA', 'state' => 'ON', 'city' => 'Toronto', 'postcode' => 'M5V 2T6']))
        ->assertCreated()->assertJsonPath('data.state', 'Ontario')->assertJsonPath('data.country', 'CA');
});

test('the country code is accepted in lower case and stored in upper case', function () {
    $this->actingAs(regionUser(), 'api')->postJson('/api/addresses', regionAddress(['country' => 'us']))
        ->assertCreated()->assertJsonPath('data.country', 'US');
});

test('a country name or an unknown code is rejected on the country field', function (string $country) {
    $this->actingAs(regionUser(), 'api')->postJson('/api/addresses', regionAddress(['country' => $country]))
        ->assertStatus(422)->assertJsonValidationErrors(['country' => 'Choose a country from the list.']);
})->with(['CANADA', 'ZZ', 'XK', 'SU']);

test('a US or Canadian address needs a state from the list', function () {
    $user = regionUser();
    $this->actingAs($user, 'api')->postJson('/api/addresses', regionAddress(['state' => null]))
        ->assertStatus(422)->assertJsonValidationErrors(['state' => 'Choose a state or province.']);
    $this->actingAs($user, 'api')->postJson('/api/addresses', regionAddress(['state' => 'test']))
        ->assertStatus(422)->assertJsonValidationErrors(['state' => 'Choose a state from the list.']);
    // A US state is not a Canadian province.
    $this->actingAs($user, 'api')->postJson('/api/addresses', regionAddress(['country' => 'CA', 'state' => 'Georgia']))
        ->assertStatus(422)->assertJsonValidationErrors(['state' => 'Choose a province or territory from the list.']);
});

test('other countries keep a free-text region, which may be empty', function () {
    $user = regionUser();
    $this->actingAs($user, 'api')->postJson('/api/addresses', regionAddress(['country' => 'GB', 'state' => 'Greater London', 'postcode' => 'SW1A 1AA']))
        ->assertCreated()->assertJsonPath('data.state', 'Greater London');
    $this->actingAs($user, 'api')->postJson('/api/addresses', regionAddress(['country' => 'GB', 'state' => null, 'postcode' => 'SW1A 1AA']))
        ->assertCreated();
});

test('each missing or invalid field gets its own error', function () {
    $this->actingAs(regionUser(), 'api')
        ->postJson('/api/addresses', regionAddress(['address_1' => '', 'city' => '', 'postcode' => str_repeat('9', 21), 'phone' => str_repeat('5', 21)]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['address_1', 'city', 'postcode', 'phone'])
        ->assertJsonMissingValidationErrors(['first_name', 'country', 'state']);
});

test('an older address with an unknown state can still be made default, but a full edit must fix the state', function () {
    $user    = regionUser();
    $address = Address::create(['user_id' => $user->id, 'first_name' => 'A', 'last_name' => 'B', 'address_1' => '1 St', 'city' => 'C', 'state' => 'test', 'postcode' => '1', 'country' => 'US']);

    $this->actingAs($user, 'api')->patchJson("/api/addresses/{$address->id}", ['is_default' => true])->assertOk();
    $this->actingAs($user, 'api')->patchJson("/api/addresses/{$address->id}", ['city' => 'Macon', 'state' => 'test'])
        ->assertStatus(422)->assertJsonValidationErrors(['state']);
    $this->actingAs($user, 'api')->patchJson("/api/addresses/{$address->id}", ['state' => 'GA'])
        ->assertOk()->assertJsonPath('data.state', 'Georgia');
    // Moving it to Canada needs a Canadian province.
    $this->actingAs($user, 'api')->patchJson("/api/addresses/{$address->id}", ['country' => 'CA'])
        ->assertStatus(422)->assertJsonValidationErrors(['state']);
    $this->actingAs($user, 'api')->patchJson("/api/addresses/{$address->id}", ['country' => 'CA', 'state' => 'Quebec'])
        ->assertOk()->assertJsonPath('data.state', 'Quebec');
});
