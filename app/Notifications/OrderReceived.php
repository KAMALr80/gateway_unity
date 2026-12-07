<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\User;
use App\Notifications\Concerns\SendsOnce;
use App\Support\StoreContact;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * #39: "Order received", queued once the order is committed (OrderController::placeOrder). Shows only what the
 * saved order has: number, date, lines, subtotal and the ship-to address. Shipping and tax are listed only when the
 * saved order has an amount; until then (always, today: the ERP adds them while processing) the email says so and
 * never shows a total that leaves them out as if it were final.
 *
 * The queue job loads the order again when it runs, so it shows the order as it is then.
 */
class OrderReceived extends Notification implements ShouldQueueAfterCommit
{
    use Queueable, SendsOnce;

    public int $tries = 3;
    public array $backoff = [60, 300];
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Order $order) {}

    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $order = $this->order->loadMissing('items');
        $store = StoreContact::get();
        $money = fn ($amount) => self::money((float) $amount, (string) $order->currency);

        $shipping = (float) $order->shipping_total;
        $tax      = (float) $order->total_tax;
        $discount = (float) $order->discount_total;

        return (new MailMessage)
            ->subject("Order {$order->invoice_no} received")
            ->markdown('mail.order-received', [
                'name'      => $notifiable->name,
                'store'     => $store,
                'order'     => $order,
                'placed'    => ($order->transaction_date ?? $order->created_at)?->copy()->setTimezone(config('app.timezone'))->format('F j, Y, g:i A T'),
                'items'     => $order->items->map(fn ($item) => [
                    'name'     => self::markdownText((string) $item->name),
                    'sku'      => self::markdownText((string) $item->sku),
                    'quantity' => (int) $item->quantity,
                    'price'    => $money($item->unit_price),
                    'total'    => $money($item->total),
                ])->all(),
                'subtotal'  => $money($order->line_total),
                'discount'  => $discount > 0 ? $money($discount) : null,
                'shipping'  => $shipping > 0 ? $money($shipping) : null,
                'tax'       => $tax > 0 ? $money($tax) : null,
                // A total is final only when shipping and tax are both on the order.
                'total'     => $shipping > 0 && $tax > 0 ? $money($order->total) : null,
                'shipTo'    => array_map(self::markdownText(...), array_values(array_filter([
                    $order->shipping_full_name,
                    $order->shipping_company,
                    $order->shipping_address_1,
                    $order->shipping_address_2,
                    trim(implode(' ', array_filter([$order->shipping_city ? $order->shipping_city.',' : null, $order->shipping_state, $order->shipping_postcode]))),
                    $order->shipping_country,
                ], fn ($line) => is_string($line) && trim($line) !== ''))),
                'orderUrl'  => StoreContact::frontendUrl('/orders/'.$order->id),
                'contact'   => AccountApplicationReceived::contactLines($store, "Questions about this order? Please quote {$order->invoice_no} and"),
            ]);
    }

    public static function money(float $amount, string $currency): string
    {
        $formatted = number_format($amount, 2);

        return $currency === '' || strtoupper($currency) === 'USD' ? '$'.$formatted : $formatted.' '.strtoupper($currency);
    }

    /** Text from the order (product names, address lines) shown as written: no Markdown emphasis, links or table breaks. */
    public static function markdownText(string $text): string
    {
        // < > & are left to Blade's HTML escaping; a backslash before them would show up in the email.
        return preg_replace_callback('/[\\\\`*_\[\]{}|#~]/', fn ($m) => '\\'.$m[0], trim(preg_replace('/\s+/', ' ', $text)));
    }
}
