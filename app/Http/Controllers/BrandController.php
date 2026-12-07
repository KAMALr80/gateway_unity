<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Product;
use App\Services\CacheService;
use App\Support\CatalogScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    public function __construct(protected CacheService $cache) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'category_id' => ['nullable', 'integer', 'min:1'],
            'sub_category_id' => ['nullable', 'integer', 'min:1'],
            // The storefront's Featured, Best Sellers and Sale pages: only brands with a product on that page.
            'featured' => ['nullable', 'boolean'],
            'best_seller' => ['nullable', 'boolean'],
            'on_sale' => ['nullable', 'boolean'],
        ]);
        $flags = array_keys(array_filter([
            'featured' => $request->boolean('featured'),
            'best_seller' => $request->boolean('best_seller'),
            'on_sale' => $request->boolean('on_sale'),
        ]));
        if ($request->filled('category_id') || $request->filled('sub_category_id') || $flags !== []) {
            return response()->json(['data' => $this->brandsIn(
                $request->filled('category_id') ? (int) $request->input('category_id') : null,
                $request->filled('sub_category_id') ? (int) $request->input('sub_category_id') : null,
                $flags,
            )]);
        }

        // A scoped user sees only brands they have products of; worked out
        // live, outside the shared cache.
        if (($scope = CatalogScope::ids()) !== null) {
            $brandIds = CatalogScope::restrictProducts(Product::query()->where('is_active', true), $scope)
                ->whereNotNull('brand_id')
                ->distinct()
                ->pluck('brand_id');

            return response()->json(['data' => $this->formatBrands(
                Brand::with('primaryImage')->where('is_active', true)->whereIn('id', $brandIds)->orderBy('name')->get()
            )]);
        }

        $cached = $this->cache->getBrands();

        if ($cached) {
            return response()->json($cached);
        }

        $brands = $this->formatBrands(Brand::with('primaryImage')
            ->where('is_active', true)
            ->orderBy('name')
            ->get());

        $data = ['data' => $brands];

        $this->cache->putBrands($data);

        return response()->json($data);
    }

    /**
     * GET /api/brands?category_id=&sub_category_id=&featured=&best_seller=&on_sale= — the active brands that have an
     * active product listed for those filters, for the storefront's brand filter. The same products /api/products
     * lists for them: top-level products (variations share their group's brand and category), where a featured,
     * ranked or on-sale variation counts for its group. Unknown ids give an empty list.
     *
     * @param  list<string>  $flags  any of featured, best_seller, on_sale
     */
    private function brandsIn(?int $categoryId, ?int $subCategoryId, array $flags = []): array
    {
        $scope = CatalogScope::ids();
        $compute = function () use ($categoryId, $subCategoryId, $flags, $scope) {
            $products = Product::query()
                ->where('is_active', true)
                ->whereNull('parent_id')
                ->whereNotNull('brand_id')
                ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
                ->when($subCategoryId, fn ($q) => $q->where('sub_category_id', $subCategoryId));
            // A product qualifies itself, or through one of its variations (as on the product list).
            $withVariations = fn (callable $condition) => fn ($q) => $q->where($condition)
                ->orWhereIn('id', Product::query()->select('parent_id')->whereNotNull('parent_id')->where($condition));
            if (in_array('featured', $flags, true)) {
                $products->where($withVariations(fn ($q) => $q->where('is_featured', true)));
            }
            if (in_array('best_seller', $flags, true)) {
                $products->where($withVariations(fn ($q) => $q->whereNotNull('best_seller_rank')));
            }
            if (in_array('on_sale', $flags, true)) {
                $products->where($withVariations(fn ($q) => Product::constrainToOnSale($q)));
            }
            if ($scope !== null) {
                CatalogScope::restrictProducts($products, $scope);
            }

            return $this->formatBrands(Brand::with('primaryImage')
                ->where('is_active', true)
                ->whereIn('id', $products->select('brand_id')->distinct())
                ->orderBy('name')
                ->get());
        };

        $key = "brands:category:{$categoryId}:{$subCategoryId}:".implode(',', $flags).':'.CatalogScope::fingerprint($scope);

        return $this->cache->rememberForProducts($key, CacheService::TTL_PRODUCTS, $compute);
    }

    private function formatBrands($brands): array
    {
        return $brands->map(fn($b) => [
            'id'    => $b->id,
            'name'  => $b->name,
            'slug'  => $b->slug,
            'image' => $b->primaryImage?->public_url,
        ])->values()->all();
    }

    public function show(int $id): JsonResponse
    {
        $cached = $this->cache->getBrand($id);

        if ($cached) {
            return response()->json($cached);
        }

        $brand = Brand::with(['primaryImage', 'media'])
            ->where('is_active', true)
            ->findOrFail($id);

        $data = [
            'id'          => $brand->id,
            'name'        => $brand->name,
            'slug'        => $brand->slug,
            'description' => $brand->description,
            'image'       => $brand->primaryImage?->public_url,
        ];

        $this->cache->putBrand($id, $data);

        return response()->json($data);
    }
}
