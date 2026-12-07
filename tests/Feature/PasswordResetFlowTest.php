<?php

use App\Models\EmailDelivery;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mailer\Exception\TransportException;

uses(RefreshDatabase::class);

/**
 * #14 / #16: the whole reset journey through the API the storefront calls (request → email with the storefront
 * link → new password → sign in), and what must never leak: whether an address has an account, or the token.
 */
beforeEach(function () {
    config(['app.frontend_url' => 'https://shop.example']);
    RateLimiter::clear('api-auth-sensitive');
});

const FORGOT_MESSAGE = 'If that email address is registered, a password reset link has been sent.';

/** The token from the link in the emailed reset message. */
function emailedToken(User $user): string
{
    Notification::fake();
    test()->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
    $token = null;
    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use ($user, &$token) {
        $url = $n->toMail($user)->actionUrl;
        expect($url)->toStartWith('https://shop.example/reset-password?');
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $token = $q['token'];

        return true;
    });

    return $token;
}

it('lets the customer sign in with the new password after a reset, and not with the old one', function () {
    $user = User::factory()->create(['email' => 'buyer@example.test', 'password' => 'old-secret-123', 'approval_status' => 'approved']);
    $token = emailedToken($user);

    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'buyer@example.test', 'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'])
        ->assertOk();

    $this->postJson('/api/auth/login', ['email' => 'buyer@example.test', 'password' => 'new-secret-123'])->assertOk()->assertJsonStructure(['access_token']);
    $this->postJson('/api/auth/login', ['email' => 'buyer@example.test', 'password' => 'old-secret-123'])->assertStatus(401);
});

it('rejects an expired token and keeps the old password', function () {
    $user = User::factory()->create(['email' => 'buyer@example.test', 'password' => 'old-secret-123']);
    $token = emailedToken($user);

    $this->travel((int) config('auth.passwords.users.expire') + 1)->minutes();
    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'buyer@example.test', 'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'])
        ->assertStatus(422);
    expect(Hash::check('old-secret-123', $user->fresh()->password))->toBeTrue();
});

it('rejects a made-up token', function () {
    User::factory()->create(['email' => 'buyer@example.test']);

    $this->postJson('/api/auth/reset-password', ['token' => str_repeat('a', 64), 'email' => 'buyer@example.test', 'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'])
        ->assertStatus(422);
});

it('answers exactly the same for an unknown address, a known one, and a known one whose email fails', function () {
    User::factory()->create(['email' => 'buyer@example.test']);
    User::factory()->create(['email' => 'broken@example.test']);

    $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.test'])->assertOk()->json();
    $known = $this->postJson('/api/auth/forgot-password', ['email' => 'buyer@example.test'])->assertOk()->json();

    // The mail server refuses: still a 200 with the same text (a 500 here would tell that the address has an account).
    app(ChannelManager::class)->forgetDrivers();
    app()->instance(MailChannel::class, new class extends MailChannel
    {
        public function __construct() {}

        public function send($notifiable, $notification)
        {
            throw new TransportException('550 mailbox <broken@example.test> unavailable');
        }
    });
    Log::spy();
    $failed = $this->postJson('/api/auth/forgot-password', ['email' => 'broken@example.test'])->assertOk()->json();

    expect($unknown)->toBe(['message' => FORGOT_MESSAGE])->and($known)->toBe($unknown)->and($failed)->toBe($unknown);

    // Recorded for the admin email page, with the address taken out of the error, and logged without it.
    $row = EmailDelivery::where('type', 'ResetPassword')->where('status', 'failed')->sole();
    expect(EmailDelivery::where('type', 'ResetPassword')->where('status', 'sent')->count())->toBe(1); // the known address
    expect($row->status)->toBe('failed')->and($row->error)->toContain('[address]')->not->toContain('broken@example.test');
    Log::shouldHaveReceived('error')->withArgs(fn ($m, $c) => $m === 'Password reset email could not be sent' && ! str_contains(json_encode($c), 'broken@example.test'));
});

it('records the reset email as sent, and never writes the token to the log or the email table', function () {
    $user = User::factory()->create(['email' => 'buyer@example.test']);
    Log::spy();

    $this->postJson('/api/auth/forgot-password', ['email' => 'buyer@example.test'])->assertOk();

    $row = EmailDelivery::where('type', 'ResetPassword')->sole();
    expect($row->status)->toBe('sent')->and($row->user_id)->toBe($user->id);
    $token = DB::table('password_reset_tokens')->where('email', 'buyer@example.test')->value('token');
    expect($token)->not->toBeNull();
    expect(json_encode($row->toArray()))->not->toContain('token=');
    Log::shouldNotHaveReceived('info', fn ($m, $c = []) => str_contains(json_encode($c), 'token'));
});

it('limits reset requests from one address to five a minute', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/auth/forgot-password', ['email' => "nobody$i@example.test"])->assertOk();
    }
    $this->postJson('/api/auth/forgot-password', ['email' => 'nobody6@example.test'])->assertStatus(429);
});
