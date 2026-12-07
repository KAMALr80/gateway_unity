<?php

use App\Models\EmailDelivery;
use App\Models\HomepageConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mailer\Exception\TransportException;

uses(RefreshDatabase::class);

/**
 * The email delivery log and Admin → Emails: queued is not sent, sent means the mailer accepted it, failures are
 * visible and can be retried, and the page never shows a credential. Mail goes to the array mailer; nothing leaves
 * the machine.
 */
beforeEach(function () {
    $this->withoutVite();
    config(['app.frontend_url' => 'https://storefront.test']);
    HomepageConfig::create(['client_key' => 'unity-web', 'label' => 'Web', 'is_active' => true, 'site_settings' => [
        'site_name' => 'Unity Wholesale', 'phone' => '478-309-5330', 'email' => 'sales@unity.test',
    ]]);
    $this->admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);
});

function deliveryRegistration(string $email = 'ada@example.test'): User
{
    test()->postJson('/api/auth/register', [
        'name' => 'Ada Buyer', 'email' => $email, 'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123',
    ])->assertCreated();

    return User::where('email', $email)->firstOrFail();
}

function refuseAllMail(string $message = 'Expected response code 250 but got 550 <ada@example.test> rejected'): void
{
    app(ChannelManager::class)->forgetDrivers();
    app()->instance(MailChannel::class, new class($message) extends MailChannel
    {
        public function __construct(private string $message) {}

        public function send($notifiable, $notification)
        {
            throw new TransportException($this->message);
        }
    });
}

it('records registration and approval emails as sent, once each, for the account', function () {
    $customer = deliveryRegistration();
    $this->actingAs($this->admin)->patch("/admin/users/{$customer->id}/status", ['approval_status' => 'approved'])->assertRedirect();
    $this->actingAs($this->admin)->patch("/admin/users/{$customer->id}/status", ['approval_status' => 'approved'])->assertRedirect();

    $rows = EmailDelivery::orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('type')->all())->toBe(['AccountApplicationReceived', 'AccountApproved'])
        ->and($rows->pluck('status')->unique()->all())->toBe(['sent'])
        ->and($rows->pluck('user_id')->unique()->all())->toBe([$customer->id])
        ->and($rows->pluck('mailer')->unique()->all())->toBe(['array'])
        ->and($rows->every(fn ($r) => $r->notification_id && $r->queued_at && $r->sent_at))->toBeTrue();
});

it('keeps an email "queued" until a worker sends it', function () {
    config(['queue.default' => 'database']);

    $customer = deliveryRegistration();

    $row = EmailDelivery::sole();
    expect($row->status)->toBe('queued')->and($row->sent_at)->toBeNull()->and($row->user_id)->toBe($customer->id)
        ->and(DB::table('jobs')->count())->toBe(1);

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();

    expect($row->fresh()->status)->toBe('sent')->and($row->fresh()->sent_at)->not->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('records a refused email as failed, without the address, and keeps the registration', function () {
    refuseAllMail();

    $customer = deliveryRegistration();

    $row = EmailDelivery::sole();
    expect($customer->exists)->toBeTrue()
        ->and($row->status)->toBe('failed')
        ->and($row->failed_at)->not->toBeNull()
        ->and($row->error)->toContain('TransportException')->toContain('[address]')->not->toContain('ada@example.test');
});

it('lets an admin put a failed email back on the queue, and it is then sent', function () {
    config(['queue.default' => 'database']);
    $customer = deliveryRegistration();
    $row = EmailDelivery::sole();

    // What the queue leaves after every retry failed: the job in failed_jobs and the row marked failed.
    $job = DB::table('jobs')->sole();
    $uuid = (string) Str::uuid();
    DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'database', 'queue' => $job->queue, 'payload' => $job->payload,
        'exception' => "Symfony\\Component\\Mailer\\Exception\\TransportException: 550 <ada@example.test> rejected\n#0 trace", 'failed_at' => now()]);
    DB::table('jobs')->delete();
    $row->update(['status' => 'failed', 'failed_at' => now(), 'error' => 'TransportException: 550 [address] rejected']);

    $this->actingAs($this->admin)->get('/admin/emails')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/emails/index')
        ->has('failedJobs', 1)
        ->where('failedJobs.0.uuid', $uuid)
        ->where('failedJobs.0.type', 'Application received')
        ->where('failedJobs.0.error', fn ($e) => str_contains($e, '[address]') && ! str_contains($e, 'ada@example.test') && ! str_contains($e, '#0'))
    );

    $this->actingAs($this->admin)->from('/admin/emails')->post('/admin/emails/retry', ['uuid' => $uuid])
        ->assertRedirect('/admin/emails')->assertSessionHas('success', 'The email is back on the queue.');

    expect(DB::table('failed_jobs')->count())->toBe(0)->and(DB::table('jobs')->count())->toBe(1)
        ->and($row->fresh()->status)->toBe('queued')->and($row->fresh()->failed_at)->toBeNull();

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true])->assertSuccessful();
    expect($row->fresh()->status)->toBe('sent')->and($customer->id)->toBe($row->user_id);
});

it('says so when there is nothing to retry', function () {
    $this->actingAs($this->admin)->from('/admin/emails')->post('/admin/emails/retry')
        ->assertRedirect('/admin/emails')->assertSessionHas('error', 'There is no failed email to retry.');
    $this->actingAs($this->admin)->post('/admin/emails/retry', ['uuid' => 'not-a-uuid'])->assertSessionHasErrors('uuid');
});

it('adds no email for the ERP contact sync or an admin-created account', function () {
    config(['services.erp.internal_key' => 'test-key']);
    User::factory()->create(['approval_status' => 'pending', 'email' => 'shop@example.test']);

    $this->withHeader('X-Internal-Key', 'test-key')->postJson('/internal/contacts/sync', ['contacts' => [
        ['erp_contact_id' => 401, 'email' => 'shop@example.test', 'name' => 'Shop'],
        ['erp_contact_id' => 402, 'email' => 'new-erp@example.test', 'name' => 'New ERP customer'],
    ]])->assertOk();
    $this->actingAs($this->admin)->post('/admin/users', [
        'name' => 'Staff', 'email' => 'staff@example.test', 'password' => 'Long-enough-1', 'password_confirmation' => 'Long-enough-1',
        'approval_status' => 'approved', 'is_admin' => false,
    ])->assertRedirect();

    expect(EmailDelivery::count())->toBe(0)->and(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(0);
});

it('is for admins only', function () {
    $customer = User::factory()->create(['approval_status' => 'approved']);

    $this->get('/admin/emails')->assertRedirect('/login');
    $this->post('/admin/emails/retry')->assertRedirect('/login');
    $this->actingAs($customer)->get('/admin/emails')->assertForbidden();
    $this->actingAs($customer)->post('/admin/emails/retry')->assertForbidden();
});

it('shows whether mail is configured without ever showing a credential', function () {
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => 'smtp.provider.test',
        'mail.mailers.smtp.username' => 'mailer-user-7731',
        'mail.mailers.smtp.password' => 'S3cret-smtp-pass-XYZ',
        'mail.from.address' => 'orders@unity.test',
        'mail.from.name' => 'Unity Wholesale',
    ]);

    $response = $this->actingAs($this->admin)->get('/admin/emails')->assertOk();

    $response->assertInertia(fn (Assert $page) => $page
        ->where('config.mailer', 'smtp')
        ->where('config.delivers', true)
        ->where('config.smtp.host', true)
        ->where('config.smtp.username', true)
        ->where('config.smtp.password', true)
        ->where('config.from_address', 'orders@unity.test')
    );
    expect($response->getContent())->not->toContain('S3cret-smtp-pass-XYZ')->not->toContain('mailer-user-7731')->not->toContain('smtp.provider.test');
});

it('does not present the log mailer as delivering, nor the framework default sender as set', function () {
    config(['mail.default' => 'log', 'mail.mailers.smtp.password' => null, 'mail.from.address' => 'hello@example.com']);

    $this->actingAs($this->admin)->get('/admin/emails')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('config.delivers', false)
        ->where('config.smtp.password', false)
        ->where('config.from_address', null)
        ->where('queue.measurable', false)
    );
});

it('warns when mail jobs have waited too long for a worker', function () {
    config(['queue.default' => 'database']);
    deliveryRegistration();
    DB::table('jobs')->update(['created_at' => now()->subMinutes(12)->getTimestamp()]);

    $this->actingAs($this->admin)->get('/admin/emails')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('queue.waiting', 1)
        ->where('queue.stale', true)
        ->where('queue.oldest_minutes', fn ($m) => $m >= 12)
        ->where('counts.queued', 1)
        ->has('deliveries.data', 1)
        ->where('deliveries.data.0.status', 'queued')
    );
});

it('filters the list by status and rejects unknown ones', function () {
    $customer = User::factory()->create();
    EmailDelivery::create(['type' => 'AccountApproved', 'user_id' => $customer->id, 'status' => 'sent', 'sent_at' => now()]);
    EmailDelivery::create(['type' => 'OrderReceived', 'user_id' => $customer->id, 'order_id' => 9, 'status' => 'failed', 'failed_at' => now()]);

    $this->actingAs($this->admin)->get('/admin/emails?status=failed')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('deliveries.data', 1)
        ->where('deliveries.data.0.type', 'Order received')
        ->where('deliveries.data.0.order_id', 9)
        ->where('filters.status', 'failed')
    );
    $this->actingAs($this->admin)->get('/admin/emails?status=delivered')->assertSessionHasErrors('status');
});
