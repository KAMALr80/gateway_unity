<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;

class Product extends Model
{
    use HasSlug;

    protected $fillable = [
        'erp_product_id',
        'parent_id',
        'category_id',
        'sub_category_id',
        'brand_id',
        'name',
        'slug',
        'website_url',
        'type',
        'description',
        'short_description',
        'sku',
        'regular_price',
        'sale_price',
        'manage_stock',
        'stock_quantity',
        'in_stock',
        'is_active',
        'attributes',
        'synced_at',
        'tax_rule_id',
        'tax_name',
        'tax_state',
        'tax_amount',
        'tax_per_quantity',
    ];

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug');
    }

    protected $casts = [
        'regular_price' => 'decimal:2',
        'sale_price' => 'decimal:2',
        'manage_stock' => 'boolean',
        'in_stock' => 'boolean',
        'is_active' => 'boolean',
        'is_featured' => 'boolean',
        'best_seller_rank' => 'integer',
        'attributes' => 'array',
        'synced_at' => 'datetime',
        'tax_amount' => 'decimal:4',
        'tax_per_quantity' => 'integer',
    ];

    /**
     * The state tax for a customer in this state, or null: {id, name, amount, per_quantity}, `amount` being the
     * tax for every `per_quantity` units. The rule applies when it has no state or it is the customer's.
     */
    public function taxFor(?string $state): ?array
    {
        if ($this->tax_amount === null || (float) $this->tax_amount <= 0) {
            return null;
        }

        $ruleState = trim((string) $this->tax_state);
        if ($ruleState !== '' && strcasecmp($ruleState, trim((string) $state)) !== 0) {
            return null;
        }

        return [
            'id'           => $this->tax_rule_id,
            'name'         => $this->tax_name,
            'amount'       => number_format((float) $this->tax_amount, 2, '.', ''),
            'per_quantity' => max(1, (int) $this->tax_per_quantity),
        ];
    }

    // Current active price — sale price if set, otherwise regular price
    public function getCurrentPriceAttribute(): string
    {
        return $this->sale_price ?? $this->regular_price;
    }

    public function isOnSale(): bool
    {
        return ! is_null($this->sale_price) && $this->sale_price < $this->regular_price;
    }

    /** The query form of isOnSale(): a sale price below the regular price. */
    public static function constrainToOnSale(\Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query): void
    {
        $query->whereNotNull('sale_price')->whereColumn('sale_price', '<', 'regular_price');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Product::class, 'parent_id')
            ->where('is_active', true);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'sub_category_id');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /** Codes it is sold under besides its sku; the product sync replaces them on every sync. */
    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class)->orderBy('id');
    }

    /**
     * Products whose sku or any barcode is one of ProductBarcode::lookupCodes($code), compared whole
     * (MySQL's collation ignores case). A blank code matches nothing.
     */
    public function scopeWithCode($query, ?string $code)
    {
        return $query->where(self::codeMatcher($code));
    }

    /** scopeWithCode's condition, for plain query builders on the products table as well. */
    public static function codeMatcher(?string $code): \Closure
    {
        $codes = ProductBarcode::lookupCodes($code);

        return function ($q) use ($codes) {
            if ($codes === []) {
                $q->whereRaw('1 = 0');

                return;
            }

            $q->whereIn('sku', $codes)
                ->orWhereIn('id', ProductBarcode::query()->select('product_id')->whereIn('code', $codes));
        };
    }

    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable')->orderBy('sort_order');
    }

    public function primaryImage(): MorphOne
    {
        return $this->morphOne(Media::class, 'mediable')->where('is_primary', true);
    }
}
