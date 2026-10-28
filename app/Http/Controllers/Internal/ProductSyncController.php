<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Services\CacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductSyncController extends Controller
{
    public function __construct(protected CacheService $cache) {}

    public function sync(Request $request): JsonResponse
    {
        $request->validate([
            'products'                    => ['required', 'array'],
            'products.*.erp_product_id'      => ['required', 'string'],
            'products.*.parent_erp_id'       => ['sometimes', 'nullable', 'string'],
            'products.*.type'                => ['sometimes', 'string'],
            'products.*.name'                => ['required', 'string'],
            'products.*.regular_price'       => ['required', 'numeric'],
            'products.*.is_active'           => ['sometimes', 'boolean'],
            'products.*.website_url'         => ['sometimes', 'nullable', 'string', 'max:500'],
            'products.*.images'              => ['sometimes', 'array'],
            'products.*.images.*.url'        => ['required_with:products.*.images', 'string'],
            'products.*.images.*.is_primary' => ['sometimes', 'boolean'],
            // Strings or {code, source} objects; cleaned and de-duplicated in ProductBarcode::normalize().
            'products.*.barcodes'            => ['sometimes', 'nullable', 'array', 'max:50'],
            // The state tax rule the ERP would apply (OrderTax::catalogTax); null: none.
            'products.*.tax'                 => ['sometimes', 'nullable', 'array'],
            'products.*.tax.id'              => ['required_with:products.*.tax', 'integer'],
            'products.*.tax.amount'          => ['required_with:products.*.tax', 'numeric', 'min:0'],
            'products.*.tax.per_quantity'    => ['sometimes', 'integer', 'min:1'],
            'products.*.tax.name'            => ['sometimes', 'nullable', 'string', 'max:191'],
            'products.*.tax.state'           => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $synced = 0;
        $errors = [];

        foreach ($request->products as $data) {
            try {
                // Resolve category by ERP ID
                $category = !empty($data['erp_category_id'])
                    ? Category::where('erp_category_id', $data['erp_category_id'])->first()
                    : null;

                // Resolve sub category by ERP ID
                $subCategory = !empty($data['erp_sub_category_id'])
                    ? Category::where('erp_category_id', $data['erp_sub_category_id'])->first()
                    : null;

                // Resolve brand by ERP ID
                $brand = !empty($data['erp_brand_id'])
                    ? Brand::where('erp_brand_id', $data['erp_brand_id'])->first()
                    : null;

                // Resolve parent by ERP ID
                $parentId = null;
                if (!empty($data['parent_erp_id'])) {
                    $parentId = Product::where('erp_product_id', $data['parent_erp_id'])->value('id');
                }

                $product = Product::updateOrCreate(
                    ['erp_product_id' => $data['erp_product_id']],
                    $this->taxColumns($data) + [
                        'parent_id'        => $parentId,
                        'category_id'      => $category?->id,
                        'sub_category_id'  => $subCategory?->id,
                        'brand_id'         => $brand?->id,
                        'name'             => $data['name'],
                        'type'             => $data['type']              ?? 'simple',
                        'description'      => $data['description']       ?? null,
                        'short_description'=> $data['short_description'] ?? null,
                        'sku'              => $data['sku']               ?? null,
                        'regular_price'    => $data['regular_price'],
                        'sale_price'       => $data['sale_price']        ?? null,
                        'manage_stock'     => $data['manage_stock']      ?? true,
                        'stock_quantity'   => $data['stock_quantity']    ?? 0,
                        'in_stock'         => $data['in_stock']          ?? true,
                        'is_active'        => $data['is_active']         ?? true,
                        'attributes'       => $data['attributes']        ?? null,
                        'website_url'      => $data['website_url']       ?? null,
                        'synced_at'        => now(),
                    ]
                );

                // Sync images if provided
                if (!empty($data['images'])) {
                    $this->syncImages($product, $data['images']);
                }

                // Sent → replaces the product's codes (an empty list clears them). Not sent (an older ERP
                // module) → the codes stay as they are.
                if (array_key_exists('barcodes', $data)) {
                    $this->syncBarcodes($product, $data['barcodes'] ?? []);
                }

                $this->cache->invalidateProduct($product->id);
                $synced++;

            } catch (\Throwable $e) {
                $errors[] = [
                    'erp_product_id' => $data['erp_product_id'],
                    'error'          => $e->getMessage(),
                ];
            }
        }

        $this->cache->invalidateProductLists();

        return response()->json([
            'message' => "Synced {$synced} products",
            'errors'  => $errors,
        ]);
    }

    /** The tax columns when the ERP sent `tax` (null clears them); none when it didn't (an older module). */
    private function taxColumns(array $data): array
    {
        if (! array_key_exists('tax', $data)) {
            return [];
        }

        $tax = $data['tax'];

        return [
            'tax_rule_id'      => $tax['id'] ?? null,
            'tax_name'         => isset($tax['name']) ? mb_substr(trim((string) $tax['name']), 0, 191) : null,
            'tax_state'        => isset($tax['state']) && trim((string) $tax['state']) !== '' ? trim((string) $tax['state']) : null,
            'tax_amount'       => $tax['amount'] ?? null,
            'tax_per_quantity' => $tax === null ? null : (int) ($tax['per_quantity'] ?? 1),
        ];
    }

    private function syncBarcodes(Product $product, array $barcodes): void
    {
        $codes = ProductBarcode::normalize($barcodes, $product->sku);

        DB::transaction(function () use ($product, $codes) {
            ProductBarcode::where('product_id', $product->id)->delete();
            $product->barcodes()->createMany($codes);
        });
    }

    private function syncImages(Product $product, array $images): void
    {
        // Remove old images and replace with fresh set from ERP
        $product->media()->delete();

        foreach ($images as $index => $image) {
            Media::create([
                'mediable_type' => Product::class,
                'mediable_id'   => $product->id,
                'url'           => $image['url'],
                'disk'          => 'external',
                'path'          => $image['url'],
                'alt'           => $image['alt']        ?? $product->name,
                'is_primary'    => $image['is_primary'] ?? ($index === 0),
                'sort_order'    => $index,
            ]);
        }
    }
}