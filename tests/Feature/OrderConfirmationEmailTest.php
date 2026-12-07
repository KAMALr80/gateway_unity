<?php

use App\Jobs\SendOrderToErp;
use App\Models\Category;
use App\Models\HomepageConfig;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;

uses(RefreshDatabase::class);

/**
 * #39: one "Order received" email per order, queued after the order is committed. Mail goes to the array mailer
 * (phpunit.xml) or a fake, the ERP is never called; no real order, payment or email.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    config(['app.frontend_url' => 'https://storefront.test']);
    HomepageConfig::create(['client_key' => 'unity-web', 'label' => 'Web', 'is_active' => true, 'site_settings' => [
        'site_name' => 'Unity Wholesale', 'phone' => '478-309-5330', 'email' => 'sales@unity.test',
    ]]);
    $category = Category::create(['erp_category_id' => 1, 'name' => 'Wraps', 'is_active' => true]);
    $this->product = Product::create(['name' => 'RAW *Classic* | 1 1/4', 'sku' => 'RAW-114', 'regular_price' => 12.5, 'is_active' => true, 'in_stock' => true, 'category_id' => $category->id]);
    $this->user = User::factory()->create(['name' => 'Ada Buyer', 'email' => 'ada@example.test', 'approval_status' => 'approved']);
    $this->token = auth('api')->login($this->user);
});

function confirmationOrder(int $productId, array $overrides = []): array
{
    return $overrides + [
        'billing_first_name' => 'Ada', 'billing_last_name' => 'Buyer', 'billing_address_1' => '1 Main St', 'billing_city' => 'Nashua', 'billing_state' => 'NH',
        'billing_postcode' => '03063', 'billing_country' => 'US', 'billing_email' => 'typed-at-checkout@example.test', 'billing_phone' => '5555555555',
        'shipping_first_name' => 'Ada', 'shipping_last_name' => 'Buyer', 'shipping_company' => 'Corner Store', 'shipping_address_1' => '1 Main St',
        'shipping_city' => 'Nashua', 'shipping_state' => 'NH', 'shipping_postcode' => '03063', 'shipping_country' => 'US',
        'shipping_total' => 0.01, // ignored by the server, as before
        'items' => [['product_id' => $productId, 'quantity' => 2]],
    ];
}

function placeConfirmationOrder(array $headers = [], array $overrides = []): \Illuminate\Testing\TestResponse
{
    return test()->withToken(test()->token)->withHeaders($headers)->postJson('/api/orders', confirmationOrder(test()->product->id, $overrides));
}

it('sends exactly one "Order received" for a new order, to the account', function () {
    Notification::fake();
    Queue::fake([SendOrderToErp::class]);

    $id = placeConfirmationOrder()->assertCreated()->json('data.id');

    Notification::assertSentToTimes($this->user, OrderReceived::class, 1);
    Notification::assertSentTo($this->user, OrderReceived::class, fn (OrderReceived $n) => $n->order->id === $id);
    expect(Notification::sentNotifications())->toHaveCount(1);
});

it('queues it after the order transaction has committed, with retries', function () {
    Queue::fake();

    placeConfirmationOrder()->assertCreated();

    $job = Queue::pushed(SendQueuedNotifications::class)->sole();
    expect($job->notification)->toBeInstanceOf(OrderReceived::class)
        ->and($job->afterCommit)->toBeTrue()
        ->and($job->tries)->toBe(3)
        ->and($job->deleteWhenMissingModels)->toBeTrue();
    Queue::assertPushed(SendOrderToErp::class, 1);
});

it('sends it only once the order and its lines are saved', function () {
    Queue::fake([SendOrderToErp::class]);
    $baseLevel = DB::transactionLevel(); // RefreshDatabase's own transaction
    $seen = [];
    Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$seen) {
        $seen[] = ['level' => DB::transactionLevel(), 'orders' => Order::count(), 'items' => OrderItem::count()];
    });

    placeConfirmationOrder()->assertCreated();

    expect($seen)->toBe([['level' => $baseLevel, 'orders' => 1, 'items' => 1]]);
});

it('sends nothing when the order fails', function () {
    Notification::fake();
    Queue::fake([SendOrderToErp::class]);

    // Refused before saving: product not available, no state.
    $this->product->update(['is_active' => false]);
    placeConfirmationOrder()->assertStatus(422);
    $this->product->update(['is_active' => true]);
    placeConfirmationOrder([], ['billing_state' => '', 'shipping_state' => ''])->assertStatus(422);

    // The database fails half-way: the transaction is rolled back.
    OrderItem::creating(fn () => throw new RuntimeException('disk full'));
    Log::spy();
    placeConfirmationOrder()->assertStatus(500);

    expect(Order::count())->toBe(0);
    Notification::assertNothingSent();
});

it('does not send another email when the same order is replayed with its Idempotency-Key', function () {
    Notification::fake();
    Queue::fake([SendOrderToErp::class]);
    $headers = ['Idempotency-Key' => 'checkout-key-mail-1'];

    $first = placeConfirmationOrder($headers)->assertCreated()->json('data.id');
    $again = placeConfirmationOrder($headers)->assertCreated()->json('data.id');

    expect($again)->toBe($first)->and(Order::count())->toBe(1);
    Notification::assertSentToTimes($this->user, OrderReceived::class, 1);

    // A new checkout (new key) is a new order with its own email.
    placeConfirmationOrder(['Idempotency-Key' => 'checkout-key-mail-2'])->assertCreated();
    Notification::assertSentToTimes($this->user, OrderReceived::class, 2);
});

it('shows the saved order to the customer, with no invented shipping or tax and nothing internal', function () {
    Queue::fake([SendOrderToErp::class]);

    $id = placeConfirmationOrder()->assertCreated()->json('data.id');
    $order = Order::findOrFail($id);

    $sent = app('mailer')->getSymfonyTransport()->messages();
    expect($sent)->toHaveCount(1);
    $mail = $sent->first()->getOriginalMessage();
    $html = $mail->getHtmlBody();
    $text = $mail->getTextBody();

    expect($mail->getTo()[0]->getAddress())->toBe('ada@example.test')  // the account, not the typed billing email
        ->and($mail->getSubject())->toBe("Order {$order->invoice_no} received")
        ->and($order->shipping_total)->toEqual(0);                       // the server still ignores the client's 0.01

    expect($html)->toContain($order->invoice_no)
        ->toContain('Hello Ada Buyer')
        ->toContain('RAW *Classic* | 1 1/4')          // shown as written: no emphasis, no broken table
        ->toContain('SKU RAW-114')
        ->toContain('$12.50')
        ->toContain('$25.00')
        ->toContain('Added when we process your order')
        ->toContain('Your invoice shows the final total')
        ->toContain('Corner Store')
        ->toContain('Nashua, NH 03063')
        ->toContain("https://storefront.test/orders/{$order->id}")
        ->toContain('Questions about this order? Please quote '.$order->invoice_no.' and call us at 478-309-5330 or email sales@unity.test.')
        ->toContain($order->transaction_date->format('F j, Y'))
        ->not->toContain('<em>Classic</em>')
        ->not->toContain('Total:</strong>')
        ->not->toContain('$0.00')
        ->not->toContain('Gateway')
        ->not->toContain('typed-at-checkout@example.test')
        ->not->toContain('5555555555')
        ->not->toContain($order->order_key)
        ->not->toContain('127.0.0.1');

    expect($text)->toContain($order->invoice_no)->toContain('Added when we process your order');
});

it('shows shipping, tax and the total when the saved order has them (ERP-added)', function () {
    $order = Order::create([
        'invoice_no' => 'ORD000777', 'order_key' => 'order_test', 'created_via' => 'rest-api', 'transaction_date' => '2026-12-05 15:30:00',
        'user_id' => $this->user->id, 'status' => 'processing', 'payment_status' => 'due', 'currency' => 'USD',
        'line_total' => 25, 'discount_total' => 0, 'shipping_total' => 12.5, 'total_tax' => 2.25, 'total' => 39.75,
        'billing_first_name' => 'Ada', 'billing_last_name' => 'Buyer', 'billing_address_1' => '1', 'billing_city' => 'Nashua', 'billing_postcode' => '1',
        'billing_country' => 'US', 'billing_email' => 'a@b.test', 'billing_phone' => '1', 'shipping_first_name' => 'Ada', 'shipping_last_name' => 'Buyer',
        'shipping_address_1' => '1 Main St', 'shipping_city' => 'Nashua', 'shipping_postcode' => '03063', 'shipping_country' => 'US',
    ]);
    $order->items()->create(['product_id' => $this->product->id, 'name' => 'Cones', 'sku' => 'C-1', 'quantity' => 2, 'unit_price' => 12.5, 'unit_tax' => 0]);

    $html = (string) (new OrderReceived($order))->toMail($this->user)->render();

    expect($html)->toContain('Shipping:</strong> $12.50')
        ->toContain('Tax:</strong> $2.25')
        ->toContain('Total:</strong> $39.75')
        ->toContain('December 5, 2026, 3:30 PM UTC')
        ->not->toContain('Added when we process your order');
});

it('keeps a valid order when the mail server fails, and logs no customer data', function () {
    Queue::fake([SendOrderToErp::class]);
    app(ChannelManager::class)->forgetDrivers();
    app()->instance(MailChannel::class, new class extends MailChannel {
        public function __construct() {}

        public function send($notifiable, $notification)
        {
            throw new TransportException('Connection to smtp.example.test:587 refused');
        }
    });
    Log::spy();

    $id = placeConfirmationOrder()->assertCreated()->json('data.id');

    expect(Order::find($id))->not->toBeNull()
        ->and(Order::find($id)->items)->toHaveCount(1);
    Queue::assertPushed(SendOrderToErp::class, 1);
    Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => $message === 'Customer email could not be sent or queued'
        && $context['order_id'] === $id && ! str_contains(json_encode($context), 'ada@example.test') && ! str_contains(json_encode($context), $this->token));
});

it('leaves the order link out while FRONTEND_URL is not set', function () {
    config(['app.frontend_url' => null]);
    Queue::fake([SendOrderToErp::class]);

    placeConfirmationOrder()->assertCreated();

    $html = app('mailer')->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getHtmlBody();
    expect($html)->toContain('Added when we process your order')->not->toContain('View your order');
});

it('logs one "sent" delivery for the order, linked to the order and the account, and none on a replay', function () {
    Queue::fake([SendOrderToErp::class]);

    $id = placeConfirmationOrder(['Idempotency-Key' => 'order-log-1'])->assertCreated()->json('data.id');
    placeConfirmationOrder(['Idempotency-Key' => 'order-log-1'])->assertSuccessful();

    $row = \App\Models\EmailDelivery::sole();
    expect($row->type)->toBe('OrderReceived')->and($row->status)->toBe('sent')
        ->and($row->order_id)->toBe($id)->and($row->user_id)->toBe($this->user->id);
});
