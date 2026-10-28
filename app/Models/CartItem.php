<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartItem extends Model
{
    /** Same ceiling as the storefront quantity stepper. */
    public const MAX_QUANTITY = 999;

    /**
     * Whether out-of-stock products may be carted and ordered (ORDERS_ALLOW_OUT_OF_STOCK, on by default). The
     * default also holds while a config cached before the setting existed is still in place.
     */
    public static function outOfStockAllowed(): bool
    {
        return (bool) config('services.erp.allow_out_of_stock', true);
    }

    protected $fillable = ['user_id', 'product_id', 'quantity'];

    protected $casts = [
        'quantity' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
