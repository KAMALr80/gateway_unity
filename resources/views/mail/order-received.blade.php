<x-mail::message>
# Thank you for your order

Hello {{ $name }},

We have received your order **{{ $order->invoice_no }}**, placed on {{ $placed }}. Our team will now process it.

<x-mail::table>
| Product | Qty | Price | Line total |
|:--------|:---:|------:|-----------:|
@foreach ($items as $item)
| {{ $item['name'] }}@if ($item['sku'] !== '')<br>SKU {{ $item['sku'] }}@endif | {{ $item['quantity'] }} | {{ $item['price'] }} | {{ $item['total'] }} |
@endforeach
</x-mail::table>

**Subtotal:** {{ $subtotal }}<br>
@if ($discount)
**Discount:** −{{ $discount }}<br>
@endif
**Shipping:** {{ $shipping ?? 'Added when we process your order' }}<br>
**Tax:** {{ $tax ?? 'Added when we process your order' }}
@if ($total)
<br>**Total:** {{ $total }}
@endif

@unless ($total)
Shipping and tax, where they apply, are added when we process your order. Your invoice shows the final total.
@endunless

@if (count($shipTo))
**Ship to**<br>
{!! implode('<br>', array_map('e', $shipTo)) !!}
@endif

@if ($orderUrl)
<x-mail::button :url="$orderUrl">
View your order
</x-mail::button>
@endif

@foreach ($contact as $line)
{{ $line }}
@endforeach

Thank you,<br>
{{ $store['name'] }}
</x-mail::message>
