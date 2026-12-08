<?php

use App\Models\NewsletterSubscriber;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/** #4: newsletter sign-ups are stored in the Gateway; admins see and export them. Nothing is emailed. */
beforeEach(function () {
    $this->withoutVite();
    RateLimiter::clear('api-newsletter');
});

function subscribe(string|array|null $email)
{
    return test()->postJson('/api/newsletter/subscribe', ['email' => $email]);
}

it('stores a valid address once, normalised, and answers the same for a repeat', function () {
    subscribe('  Ada.Buyer@Example.COM ')->assertOk()->assertJson(['status' => 'subscribed', 'message' => "Thank you, you're subscribed."]);
    $first = NewsletterSubscriber::sole();
    expect($first->email)->toBe('ada.buyer@example.com')->and($first->subscribed_at)->not->toBeNull();

    $this->travel(2)->days();
    // The same address again, in another case: same answer (nobody learns who is on the list), no second row,
    // and the original sign-up date is kept.
    subscribe('ADA.BUYER@example.com')->assertOk()->assertJson(['status' => 'subscribed', 'message' => "Thank you, you're subscribed."]);
    expect(NewsletterSubscriber::count())->toBe(1)
        ->and(NewsletterSubscriber::sole()->subscribed_at->equalTo($first->subscribed_at))->toBeTrue();
});

it('rejects missing, invalid and over-long addresses with a 422 and stores nothing', function (mixed $email, string $message) {
    subscribe($email)->assertStatus(422)->assertJsonPath('errors.email.0', $message);
    expect(NewsletterSubscriber::count())->toBe(0);
})->with([
    'missing' => [null, 'Enter your email address.'],
    'empty' => ['   ', 'Enter your email address.'],
    'no at' => ['ada.example.com', 'Enter a valid email address, like name@example.com.'],
    'no domain' => ['ada@', 'Enter a valid email address, like name@example.com.'],
    'spaces' => ['ada buyer@example.com', 'Enter a valid email address, like name@example.com.'],
    'too long' => [str_repeat('a', 250).'@example.com', 'Enter a valid email address, like name@example.com.'],
    'array' => [['ada@example.com'], 'The email field must be a string.'],
]);

it('stores a sign-up once when the same address arrives twice at the same moment', function () {
    // The second insert of a race hits the unique index; it is the same subscriber, so the answer is still success.
    NewsletterSubscriber::create(['email' => 'race@example.com', 'subscribed_at' => now()]);
    NewsletterSubscriber::creating(function () {
        throw new UniqueConstraintViolationException('mysql', 'insert', [], new Exception('Duplicate entry'));
    });

    subscribe('fresh@example.com')->assertOk()->assertJsonPath('status', 'subscribed');
    expect(NewsletterSubscriber::count())->toBe(1);
});

it('answers 503 with a plain message when the database fails, and logs no address', function () {
    Log::spy();
    NewsletterSubscriber::creating(function () {
        throw new QueryException('mysql', 'insert into newsletter_subscribers', [], new Exception('SQLSTATE[HY000] [2002] Connection refused'));
    });

    subscribe('ada@example.com')->assertStatus(503)
        ->assertJsonPath('message', "We couldn't save your email address just now. Please try again in a moment.");
    Log::shouldHaveReceived('error')->withArgs(fn ($m, $c) => $m === 'Newsletter sign-up could not be saved' && ! str_contains(json_encode($c), 'ada@example.com'));
});

it('limits sign-ups from one address to five a minute', function () {
    foreach (range(1, 5) as $i) {
        subscribe("person$i@example.com")->assertOk();
    }
    subscribe('person6@example.com')->assertStatus(429);
    expect(NewsletterSubscriber::count())->toBe(5);
});

it('has no public way to read the list', function () {
    NewsletterSubscriber::create(['email' => 'secret@example.com', 'subscribed_at' => now()]);

    $this->getJson('/api/newsletter/subscribe')->assertStatus(405);
    $this->getJson('/api/newsletter')->assertNotFound();
    $this->getJson('/api/newsletter/subscribers')->assertNotFound();
});

it('shows the list and the export only to admins', function () {
    NewsletterSubscriber::create(['email' => 'secret@example.com', 'subscribed_at' => now()]);
    $customer = User::factory()->create(['is_admin' => false, 'approval_status' => 'approved']);

    $this->get('/admin/newsletter')->assertRedirect('/login');
    $this->get('/admin/newsletter/export')->assertRedirect('/login');
    $this->actingAs($customer)->get('/admin/newsletter')->assertForbidden();
    $this->actingAs($customer)->get('/admin/newsletter/export')->assertForbidden();
});

it('lists subscribers for an admin, newest first, with search and the total', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);
    NewsletterSubscriber::create(['email' => 'old@shop.com', 'subscribed_at' => now()->subDays(3)]);
    NewsletterSubscriber::create(['email' => 'new@store.com', 'subscribed_at' => now()]);
    NewsletterSubscriber::create(['email' => 'mid@shop.com', 'subscribed_at' => now()->subDay()]);

    $this->actingAs($admin)->get('/admin/newsletter')->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/newsletter/index')
            ->where('total', 3)
            ->where('subscribers.meta.total', 3)
            ->where('subscribers.data.0.email', 'new@store.com')
            ->where('subscribers.data.2.email', 'old@shop.com'));

    $this->actingAs($admin)->get('/admin/newsletter?search=SHOP')->assertOk()
        ->assertInertia(fn ($page) => $page->where('total', 3)->where('subscribers.meta.total', 2)->where('filters.search', 'SHOP'));

    // "%" and "_" are searched as text, not as wildcards.
    $this->actingAs($admin)->get('/admin/newsletter?search=%25')->assertOk()
        ->assertInertia(fn ($page) => $page->where('subscribers.meta.total', 0));
});

it('exports every subscriber as a CSV that Excel opens, with headings and no formula injection', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);
    $this->travelTo('2026-12-01 09:30:00');
    NewsletterSubscriber::create(['email' => 'ada@example.com', 'subscribed_at' => now()]);
    // More than one chunk, and more than one page of the admin list.
    DB::table('newsletter_subscribers')->insert(collect(range(1, 1200))->map(fn ($i) => ['email' => "buyer$i@example.com", 'subscribed_at' => now(), 'created_at' => now(), 'updated_at' => now()])->all());
    NewsletterSubscriber::create(['email' => '=cmd@example.com', 'subscribed_at' => now()]);

    $response = $this->actingAs($admin)->get('/admin/newsletter/export')->assertOk();
    expect($response->headers->get('content-type'))->toBe('text/csv; charset=UTF-8')
        ->and($response->headers->get('content-disposition'))->toContain('attachment; filename=newsletter-subscribers-');

    $csv = $response->streamedContent();
    expect(str_starts_with($csv, "\xEF\xBB\xBF"))->toBeTrue();                     // UTF-8 byte-order mark for Excel
    $lines = array_values(array_filter(explode("\n", substr($csv, 3))));
    expect($lines[0])->toBe('Email,"Subscribed at (UTC)"')
        ->and($lines[1])->toBe('ada@example.com,"2026-12-01 09:30:00"')
        ->and(count($lines))->toBe(1 + 1202)                                         // heading + every subscriber
        ->and(end($lines))->toBe("'=cmd@example.com,\"2026-12-01 09:30:00\"");      // not read as a formula
});

it('exports only the heading when there are no subscribers', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);

    $csv = $this->actingAs($admin)->get('/admin/newsletter/export')->assertOk()->streamedContent();
    expect(trim(substr($csv, 3)))->toBe('Email,"Subscribed at (UTC)"');
});

it('lets an admin delete one subscriber, logging no address', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);
    $gone = NewsletterSubscriber::create(['email' => 'leave@example.com', 'subscribed_at' => now()]);
    $kept = NewsletterSubscriber::create(['email' => 'stay@example.com', 'subscribed_at' => now()]);
    Log::spy();

    $this->actingAs($admin)->from('/admin/newsletter?search=leave')->delete("/admin/newsletter/{$gone->id}")
        ->assertRedirect('/admin/newsletter?search=leave')
        ->assertSessionHas('success', 'leave@example.com was removed from the newsletter list.');

    expect(NewsletterSubscriber::pluck('email')->all())->toBe(['stay@example.com']);
    Log::shouldHaveReceived('info')->with('newsletter.deleted', ['admin' => $admin->id, 'subscriber' => $gone->id])->once();
    Log::shouldNotHaveReceived('info', fn ($message, $context = []) => str_contains(json_encode($context), 'leave@example.com'));

    // The same address can sign up again later: deleting is not a block list.
    subscribe('leave@example.com')->assertOk();
    expect(NewsletterSubscriber::count())->toBe(2)->and($kept->fresh())->not->toBeNull();
});

it('explains a delete of an address that was already removed', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);

    $this->actingAs($admin)->from('/admin/newsletter')->delete('/admin/newsletter/999')
        ->assertRedirect('/admin/newsletter')->assertSessionHas('error', 'That subscriber was already removed.');
    $this->actingAs($admin)->delete('/admin/newsletter/not-a-number')->assertNotFound();
});

it('lets only admins delete', function () {
    $row = NewsletterSubscriber::create(['email' => 'keep@example.com', 'subscribed_at' => now()]);
    $customer = User::factory()->create(['is_admin' => false, 'approval_status' => 'approved']);

    $this->delete("/admin/newsletter/{$row->id}")->assertRedirect('/login');
    $this->actingAs($customer)->delete("/admin/newsletter/{$row->id}")->assertForbidden();
    $this->deleteJson("/api/newsletter/{$row->id}")->assertNotFound(); // no public delete either
    expect($row->fresh())->not->toBeNull();
});

it('shows the previous page when a delete empties the last one', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);
    foreach (range(1, 11) as $i) {
        NewsletterSubscriber::create(['email' => "p{$i}@example.com", 'subscribed_at' => now()->subMinutes($i)]);
    }
    $last = NewsletterSubscriber::where('email', 'p11@example.com')->sole();

    $this->actingAs($admin)->get('/admin/newsletter?per_page=10&page=2')->assertOk();
    $last->delete();
    $this->actingAs($admin)->get('/admin/newsletter?per_page=10&page=2')
        ->assertRedirect('/admin/newsletter?per_page=10&page=1');
});

/** Three sign-ups around the 7 December boundary (times in UTC). */
function datedSubscribers(): void
{
    NewsletterSubscriber::create(['email' => 'dec6-early@example.com', 'subscribed_at' => '2026-12-06 08:00:00']);
    NewsletterSubscriber::create(['email' => 'dec6-late@example.com', 'subscribed_at' => '2026-12-06 20:00:00']); // 7 Dec 01:30 in India
    NewsletterSubscriber::create(['email' => 'dec7-shop@example.com', 'subscribed_at' => '2026-12-07 23:59:59']);
    NewsletterSubscriber::create(['email' => 'dec8@example.com', 'subscribed_at' => '2026-12-08 00:00:00']);
}

function listedEmails(TestResponse $response): array
{
    return collect($response->viewData('page')['props']['subscribers']['data'])->pluck('email')->sort()->values()->all();
}

it('filters the list by an inclusive date range', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);
    datedSubscribers();

    $day = $this->actingAs($admin)->get('/admin/newsletter?from=2026-12-07&to=2026-12-07')->assertOk();
    expect(listedEmails($day))->toBe(['dec7-shop@example.com']);
    $day->assertInertia(fn ($page) => $page->where('total', 4)->where('subscribers.meta.total', 1)
        ->where('filters.from', '2026-12-07')->where('filters.to', '2026-12-07'));

    expect(listedEmails($this->get('/admin/newsletter?from=2026-12-07')))->toBe(['dec7-shop@example.com', 'dec8@example.com'])
        ->and(listedEmails($this->get('/admin/newsletter?to=2026-12-06')))->toBe(['dec6-early@example.com', 'dec6-late@example.com'])
        ->and(listedEmails($this->get('/admin/newsletter?from=2026-12-06&to=2026-12-08&search=shop')))->toBe(['dec7-shop@example.com']);
});

it('reads the dates in the admin\'s time zone', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);
    datedSubscribers();

    // India (+330 minutes): 6 Dec 20:00 UTC is already 7 Dec there; 7 Dec 23:59 UTC is 8 Dec there.
    $india = $this->actingAs($admin)->get('/admin/newsletter?from=2026-12-07&to=2026-12-07&from_offset=330&to_offset=330')->assertOk();
    expect(listedEmails($india))->toBe(['dec6-late@example.com']);
    $india->assertInertia(fn ($page) => $page->where('filters.from_offset', '330')->where('filters.to_offset', '330'));

    // New York in winter (-300): 6 Dec there runs from 6 Dec 05:00 to 7 Dec 04:59 UTC.
    $newYork = $this->get('/admin/newsletter?from=2026-12-06&to=2026-12-06&from_offset=-300&to_offset=-300')->assertOk();
    expect(listedEmails($newYork))->toBe(['dec6-early@example.com', 'dec6-late@example.com']);

    // The export reads the same offsets. Only numbers are sent, so no server zone data is needed (Ubuntu's PHP,
    // as on GitHub Actions, does not know names such as "Asia/Calcutta" that Chrome in India reports).
    $csv = $this->get('/admin/newsletter/export?from=2026-12-07&to=2026-12-07&from_offset=330&to_offset=330')->assertOk()->streamedContent();
    expect($csv)->toContain('dec6-late@example.com')->not->toContain('dec7-shop@example.com');
});

it('rejects an impossible date range on the list and on the export', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);

    $this->actingAs($admin)->from('/admin/newsletter')->get('/admin/newsletter?from=2026-12-08&to=2026-12-07')
        ->assertSessionHasErrors(['to' => 'The "To" date cannot be before the "From" date.']);
    $this->actingAs($admin)->get('/admin/newsletter?from=07/12/2026')->assertSessionHasErrors('from');
    $this->actingAs($admin)->get('/admin/newsletter?from=2026-12-07&from_offset=900')->assertSessionHasErrors('from_offset');
    $this->actingAs($admin)->get('/admin/newsletter?from=2026-12-07&from_offset=abc')->assertSessionHasErrors('from_offset');

    // The export answers with the message, not with a redirect that would be saved as the "CSV".
    $bad = $this->actingAs($admin)->get('/admin/newsletter/export?from=2026-12-08&to=2026-12-07');
    $bad->assertStatus(422);
    expect($bad->getContent())->toBe('The "To" date cannot be before the "From" date.');
});

it('exports only what the filters select, and says so in the file name', function () {
    $admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);
    datedSubscribers();
    Log::spy();

    $response = $this->actingAs($admin)->get('/admin/newsletter/export?from=2026-12-06&to=2026-12-07&search=dec6')->assertOk();
    $lines = array_values(array_filter(explode("\n", substr($response->streamedContent(), 3))));

    expect($lines)->toBe(['Email,"Subscribed at (UTC)"', 'dec6-early@example.com,"2026-12-06 08:00:00"', 'dec6-late@example.com,"2026-12-06 20:00:00"'])
        ->and($response->headers->get('content-disposition'))->toContain('newsletter-subscribers-2026-12-06-to-2026-12-07-');
    Log::shouldHaveReceived('info')->with('newsletter.exported', ['admin' => $admin->id, 'count' => 2, 'filtered' => true])->once();

    // No filter: everything, as before.
    $all = $this->actingAs($admin)->get('/admin/newsletter/export')->assertOk();
    expect(count(array_filter(explode("\n", substr($all->streamedContent(), 3)))))->toBe(5);
});
