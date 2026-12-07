<?php

use App\Models\HomepageConfig;
use App\Models\User;
use App\Notifications\AccountApplicationReceived;
use App\Notifications\AccountApproved;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;

uses(RefreshDatabase::class);

/**
 * #13: "application received" on registration and "account approved" when an admin approves. Mail goes to the
 * array mailer (phpunit.xml) or a fake; nothing leaves the machine.
 */
beforeEach(function () {
    $this->withoutVite();
    config(['app.frontend_url' => 'https://storefront.test']);
    HomepageConfig::create(['client_key' => 'unity-web', 'label' => 'Web', 'is_active' => true, 'site_settings' => [
        'site_name' => 'Unity Wholesale', 'phone' => '478-309-5330', 'email' => 'sales@unity.test',
    ]]);
    $this->admin = User::factory()->create(['is_admin' => true, 'approval_status' => 'approved']);
});

function registrationPayload(array $overrides = []): array
{
    return $overrides + ['name' => 'Ada Buyer', 'email' => 'ada@example.test', 'password' => 'Secret-pass-123', 'password_confirmation' => 'Secret-pass-123'];
}

/** The emails the array mailer has "sent". */
function sentMail(): \Illuminate\Support\Collection
{
    return app('mailer')->getSymfonyTransport()->messages();
}

/** Every mail send fails, like an SMTP server that refuses the connection. */
function breakMailTransport(): void
{
    app(\Illuminate\Notifications\ChannelManager::class)->forgetDrivers();
    app()->instance(MailChannel::class, new class extends MailChannel {
        public function __construct() {}

        public function send($notifiable, $notification)
        {
            throw new TransportException('Connection to smtp.example.test:587 refused');
        }
    });
}

it('sends "application received" once after a registration', function () {
    Notification::fake();

    $this->postJson('/api/auth/register', registrationPayload())->assertCreated();

    $user = User::where('email', 'ada@example.test')->firstOrFail();
    Notification::assertSentToTimes($user, AccountApplicationReceived::class, 1);
    Notification::assertNotSentTo($user, AccountApproved::class);
});

it('sends nothing for a registration that fails validation', function () {
    User::factory()->create(['email' => 'taken@example.test']);
    Notification::fake();

    $this->postJson('/api/auth/register', registrationPayload(['email' => 'taken@example.test']))->assertStatus(422);
    $this->postJson('/api/auth/register', registrationPayload(['email' => 'not-an-email']))->assertStatus(422);
    $this->postJson('/api/auth/register', registrationPayload(['password_confirmation' => 'different-123']))->assertStatus(422);

    Notification::assertNothingSent();
});

it('queues the emails after the commit, with retries', function () {
    Queue::fake();

    $this->postJson('/api/auth/register', registrationPayload())->assertCreated();
    $customer = User::where('email', 'ada@example.test')->firstOrFail();
    $this->actingAs($this->admin)->patch("/admin/users/{$customer->id}/status", ['approval_status' => 'approved'])->assertRedirect();

    $jobs = Queue::pushed(SendQueuedNotifications::class);
    expect($jobs)->toHaveCount(2)
        ->and($jobs->map(fn ($job) => $job->notification::class)->all())->toBe([AccountApplicationReceived::class, AccountApproved::class])
        ->and($jobs->every(fn ($job) => $job->afterCommit === true && $job->tries === 3))->toBeTrue();
});

it('sends "approved" when an admin approves, and only once', function () {
    $customer = User::factory()->create(['approval_status' => 'pending']);
    Notification::fake();

    $this->actingAs($this->admin)->patch("/admin/users/{$customer->id}/status", ['approval_status' => 'approved'])->assertRedirect();
    $this->actingAs($this->admin)->patch("/admin/users/{$customer->id}/status", ['approval_status' => 'approved'])->assertRedirect();
    // The edit form with an unchanged "approved" status (e.g. a phone number fix) sends nothing either.
    $this->actingAs($this->admin)->patch("/admin/users/{$customer->id}", [
        'name' => $customer->name, 'email' => $customer->email, 'phone' => '555', 'approval_status' => 'approved', 'is_admin' => false,
    ])->assertRedirect();

    expect($customer->fresh()->approval_status)->toBe('approved')->and($customer->fresh()->phone)->toBe('555');
    Notification::assertSentToTimes($customer, AccountApproved::class, 1);
});

it('sends "approved" from the edit form too, and not for pending or rejected', function () {
    $viaForm = User::factory()->create(['approval_status' => 'pending']);
    $rejected = User::factory()->create(['approval_status' => 'pending']);
    Notification::fake();

    $this->actingAs($this->admin)->patch("/admin/users/{$viaForm->id}", [
        'name' => $viaForm->name, 'email' => $viaForm->email, 'approval_status' => 'approved', 'is_admin' => false,
    ])->assertRedirect();
    $this->actingAs($this->admin)->patch("/admin/users/{$rejected->id}/status", ['approval_status' => 'rejected'])->assertRedirect();
    $this->actingAs($this->admin)->patch("/admin/users/{$rejected->id}/status", ['approval_status' => 'pending'])->assertRedirect();

    Notification::assertSentToTimes($viaForm, AccountApproved::class, 1);
    Notification::assertNotSentTo($rejected, AccountApproved::class);
    expect($rejected->fresh()->approval_status)->toBe('pending');
});

it('approves with one conditional update, so a second request for the same account sends nothing', function () {
    $customer = User::factory()->create(['approval_status' => 'pending']);
    $staleCopy = User::find($customer->id); // a second request that loaded the account before the first saved
    Notification::fake();

    $customer->setApprovalStatus('approved');
    $staleCopy->setApprovalStatus('approved');

    Notification::assertSentToTimes($customer, AccountApproved::class, 1);

    // Approving again after a rejection is a new approval and is announced again.
    $customer->setApprovalStatus('rejected');
    $customer->setApprovalStatus('approved');
    Notification::assertSentToTimes($customer, AccountApproved::class, 2);
});

it('does not email accounts approved by the ERP contact sync or created as approved by an admin', function () {
    $registered = User::factory()->create(['approval_status' => 'pending', 'email' => 'shop@example.test']);
    config(['services.erp.internal_key' => 'test-key']);
    Notification::fake();

    // The ERP sync approves thousands of existing customers at once; it must not email them all.
    $this->withHeader('X-Internal-Key', 'test-key')->postJson('/internal/contacts/sync', ['contacts' => [
        ['erp_contact_id' => 401, 'email' => 'shop@example.test', 'name' => 'Shop'],
        ['erp_contact_id' => 402, 'email' => 'new-erp@example.test', 'name' => 'New ERP customer'],
    ]])->assertOk();
    expect($registered->fresh()->approval_status)->toBe('approved');

    $this->actingAs($this->admin)->post('/admin/users', [
        'name' => 'Staff', 'email' => 'staff@example.test', 'password' => 'Long-enough-1', 'password_confirmation' => 'Long-enough-1',
        'approval_status' => 'approved', 'is_admin' => false,
    ])->assertRedirect();

    Notification::assertNothingSent();
});

it('writes customer-facing emails with the store details and the storefront link, and nothing secret', function () {
    $this->postJson('/api/auth/register', registrationPayload())->assertCreated();
    $customer = User::where('email', 'ada@example.test')->firstOrFail();
    $this->actingAs($this->admin)->patch("/admin/users/{$customer->id}/status", ['approval_status' => 'approved']);

    $mails = sentMail();
    expect($mails)->toHaveCount(2);
    [$received, $approved] = $mails->map(fn ($sent) => $sent->getOriginalMessage())->all();

    expect($received->getTo()[0]->getAddress())->toBe('ada@example.test')
        ->and($received->getSubject())->toBe('We received your wholesale account application')
        ->and($approved->getSubject())->toBe('Your wholesale account has been approved');

    $receivedText = $received->getTextBody();
    expect($receivedText)->toContain('Hello Ada Buyer')
        ->toContain('Unity Wholesale')
        ->toContain('Your application has been submitted')
        ->toContain('Until your account is approved you cannot sign in')
        ->toContain('call us at 478-309-5330 or email sales@unity.test')
        ->not->toContain('You can now sign in');

    $approvedHtml = $approved->getHtmlBody();
    expect($approvedHtml)->toContain('https://storefront.test/login')
        ->toContain('has been approved')
        ->toContain('Unity Wholesale')
        ->not->toContain('127.0.0.1');

    foreach ([$received, $approved] as $mail) {
        $all = $mail->getHtmlBody().$mail->getTextBody();
        expect($all)->not->toContain('Secret-pass-123')
            ->not->toContain($customer->password)              // the hash
            ->not->toContain('Gateway')                        // APP_NAME is not shown to customers
            ->not->toMatch('/eyJ[\w-]+\.[\w-]+\./')            // no JWT
            ->not->toContain("/users/{$customer->id}");        // no internal id
    }
});

it('leaves the sign-in button out while FRONTEND_URL is not set', function () {
    config(['app.frontend_url' => null]);
    $customer = User::factory()->create(['approval_status' => 'pending']);

    $html = (string) (new AccountApproved)->toMail($customer)->render();

    expect($html)->toContain('has been approved')->not->toContain('/login"');
});

it('skips an account without a valid email address and still saves the approval', function () {
    $customer = User::factory()->create(['approval_status' => 'pending', 'email' => 'no-address-on-file']);
    Log::spy();

    $this->actingAs($this->admin)->patch("/admin/users/{$customer->id}/status", ['approval_status' => 'approved'])->assertRedirect();

    expect($customer->fresh()->approval_status)->toBe('approved')->and(sentMail())->toHaveCount(0);
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => str_contains($message, 'no valid email')
        && $context['user_id'] === $customer->id && ! str_contains(json_encode($context), 'no-address-on-file'));
});

it('keeps the registration and the approval when the mail server fails, and logs no secrets', function () {
    breakMailTransport();
    Log::spy();

    $this->postJson('/api/auth/register', registrationPayload())->assertCreated()
        ->assertJsonPath('message', 'Registration successful. Your account is pending approval before you can log in.');
    $customer = User::where('email', 'ada@example.test')->firstOrFail();
    expect($customer->approval_status)->toBe('pending');

    $this->actingAs($this->admin)->patch("/admin/users/{$customer->id}/status", ['approval_status' => 'approved'])
        ->assertRedirect()->assertSessionHas('success');
    expect($customer->fresh()->approval_status)->toBe('approved');

    Log::shouldHaveReceived('error')->twice()->withArgs(function ($message, $context) use ($customer) {
        $logged = json_encode($context);

        return $message === 'Customer email could not be sent or queued' && $context['user_id'] === $customer->id
            && ! str_contains($logged, 'Secret-pass-123') && ! str_contains($logged, 'ada@example.test');
    });
});

it('sends a queued email once even when its job runs again, and retries after a failed send', function () {
    $customer = User::factory()->create(['approval_status' => 'approved']);
    $notification = new AccountApproved;
    $notification->id = 'job-1'; // what the queue gives it; a retry runs the same notification again

    $customer->notifyNow($notification);
    $customer->notifyNow($notification);
    expect(sentMail())->toHaveCount(1);

    // A send that failed leaves no "sent" mark, so the retry delivers it.
    $retried = new AccountApproved;
    $retried->id = 'job-2';
    breakMailTransport();
    expect(fn () => $customer->notifyNow($retried))->toThrow(TransportException::class);
    app()->forgetInstance(MailChannel::class);
    app(\Illuminate\Notifications\ChannelManager::class)->forgetDrivers();
    $customer->notifyNow($retried);

    expect(sentMail())->toHaveCount(2);
});
