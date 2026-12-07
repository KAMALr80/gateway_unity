<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\User;
use App\Services\CacheService;
use App\Services\MediaThumbnails;
use App\Support\CatalogScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function __construct(protected CacheService $cache, protected MediaThumbnails $thumbnails) {}

    public function index(Request $request): JsonResponse
    {
        // Bad paging/search input is a 422; it used to reach the query as LIMIT -5 or an array (HTTP 500).
        // An oversized per_page is still capped below, as documented.
        $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string'],
            'barcode' => ['nullable', 'string', 'max:191'],
            'featured' => ['nullable', 'boolean'],
            'best_seller' => ['nullable', 'boolean'],
            'on_sale' => ['nullable', 'boolean'],
            'contact_id' => ['nullable', 'integer'],
            // Ids only: an array or text here used to reach the query.
            'category_id' => ['nullable', 'integer', 'min:1'],
            'sub_category_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $brandIds = self::brandIds($request);

        $taxCustomer = $this->taxCustomer($request);
        if ($taxCustomer instanceof JsonResponse) {
            return $taxCustomer;
        }

        $showPrices = $this->canSeePrices();
        $scope = CatalogScope::ids();

        // Build a fingerprint from query params so each
        // unique filter combination has its own cache entry.
        // Price visibility is included so guests get their own cached variant.
        $fingerprint = md5(json_encode(array_merge(
            $request->only([
                'category_id',
                'sub_category_id',
                'type',
                'in_stock',
                'featured',
                'best_seller',
                'on_sale',
                'search',
                'barcode',
                'include_children',
                'sort',
                'per_page',
                'page',
                'ids',
            ]),
            // Sorted and de-duplicated, so "2,1" and "1&2" share an entry.
            ['brand_id' => $brandIds],
            ['prices' => $showPrices ? '1' : '0'],
            // A scoped user gets cache entries of their own, never the shared ones.
            ['scope' => CatalogScope::fingerprint($scope)]
        )));

        $cached = $this->cache->getProductList($fingerprint);

        if ($cached) {
            return response()->json($this->withTax($cached, $taxCustomer));
        }

        $query = Product::query()
            ->with(['category', 'subCategory', 'brand', 'primaryImage', 'barcodes'])
            ->where('is_active', true);

        if ($scope !== null) {
            CatalogScope::restrictProducts($query, $scope);
        }

        // Filters
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('sub_category_id')) {
            $query->where('sub_category_id', $request->sub_category_id);
        }

        // One brand or several (?brand_id=3, ?brand_id=3,7 or ?brand_id[]=3&brand_id[]=7): products of any of them.
        if ($brandIds !== null) {
            $query->whereIn('brand_id', $brandIds);
        }

        $rawIds = $request->input('ids');
        $requestedIds = collect(is_string($rawIds) ? explode(',', $rawIds) : [])
            ->filter(fn ($id) => ctype_digit($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->take(200)
            ->values();
        // An explicit id list never falls back to the unfiltered catalogue.
        if ($request->has('ids')) {
            $query->whereIn('id', $requestedIds);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        // ?in_stock=true: only products in stock; ?in_stock=false: only those out of stock. Left out, or not a
        // true/false value ("1"/"0", "yes"/"no" also count), it lists both. A group is in stock when a variation is.
        $inStock = $request->filled('in_stock')
            ? filter_var($request->input('in_stock'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;
        if ($inStock !== null) {
            $query->where('in_stock', $inStock);
        }

        // The storefront's "Feature Product" page (?featured=1).
        // A featured variant puts its parent product on the page, because variants are listed under their parent.
        if ($request->boolean('featured')) {
            $query->where(function ($q) {
                $q->where('is_featured', true)
                    ->orWhereIn('id', Product::query()->select('parent_id')->where('is_featured', true)->whereNotNull('parent_id'));
            });
        }

        // The storefront's "Sale" page (?on_sale=1): a sale price below the regular price (Product::isOnSale(), the
        // homepage's "on_sale" source). A variant on sale puts its parent on the page, as with featured.
        if ($request->boolean('on_sale')) {
            $query->where(function ($q) {
                $q->where(fn ($p) => Product::constrainToOnSale($p))
                    ->orWhereIn('id', Product::query()->select('parent_id')->whereNotNull('parent_id')->where(fn ($p) => Product::constrainToOnSale($p)));
            });
        }

        $includeChildren = filter_var($request->input('include_children', false), FILTER_VALIDATE_BOOLEAN);
        $search = $request->filled('search') ? $request->search : null;

        // ?barcode=: products sold under exactly this code (sku or any barcode, leading-0 variants included).
        // Without include_children, a variation's code lists its group, as a search does.
        if ($request->filled('barcode')) {
            $matchesCode = Product::codeMatcher($request->barcode);

            if ($includeChildren) {
                $query->where($matchesCode);
            } else {
                $query->where(function ($q) use ($matchesCode) {
                    $q->where(fn ($own) => $own->whereNull('parent_id')->where($matchesCode))
                        ->orWhereIn('id', Product::query()->select('parent_id')->whereNotNull('parent_id')->where($matchesCode));
                });
            }
        }

        if (! $includeChildren) {
            if ($search) {
                // Show top-level products that match the search, OR grouped parents
                // whose children match — so a child hit always surfaces the parent.
                $query->where(function ($outerQ) use ($search) {
                    $outerQ->where(function ($q) use ($search) {
                        $q->whereNull('parent_id')
                            ->where(function ($sq) use ($search) {
                                $sq->where('name', 'like', "%{$search}%")
                                    ->orWhere('sku', 'like', "%{$search}%")
                                    ->orWhere('description', 'like', "%{$search}%")
                                    ->orWhere(Product::codeMatcher($search));
                            });
                    })
                        ->orWhereIn('id', function ($sub) use ($search) {
                            $sub->select('parent_id')
                                ->from('products')
                                ->whereNotNull('parent_id')
                                ->where(function ($sq) use ($search) {
                                    $sq->where('name', 'like', "%{$search}%")
                                        ->orWhere('sku', 'like', "%{$search}%")
                                        ->orWhere('description', 'like', "%{$search}%")
                                        ->orWhere(Product::codeMatcher($search));
                                });
                        });
                });
                $search = null; // handled above, skip the block below
            } else {
                $query->whereNull('parent_id');
            }
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere(Product::codeMatcher($search));
            });
        }

        // The storefront's "Best Sellers" page (?best_seller=1): ranked products, a ranked variant counting for its parent.
        if ($request->boolean('best_seller')) {
            $query->whereIn('id', array_keys($this->bestSellerRanks()));
        }

        // Sorting
        match ($request->get('sort', 'default')) {
            'best_selling' => $this->orderByBestSellerRank($query),
            'price_asc' => $query->orderByRaw('COALESCE(sale_price, regular_price) ASC'),
            'price_desc' => $query->orderByRaw('COALESCE(sale_price, regular_price) DESC'),
            'newest' => $query->orderBy('created_at', 'desc'),
            'name_asc' => $query->orderBy('name', 'asc'),
            default => $query->orderBy('name', 'asc'),
        };

        $perPageCap = $requestedIds->isNotEmpty() ? 200 : 100;
        $perPage = min((int) $request->get('per_page', 20), $perPageCap);
        $products = $query->paginate($perPage);

        $data = [
            'data' => $products->map(fn ($p) => $this->formatProduct($p, showPrices: $showPrices))->values()->all(),
            'meta' => [
                'current_page' => $products->currentPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
                'last_page' => $products->lastPage(),
                // Positions of the first and last product on this page; null when the page is empty.
                'from' => $products->firstItem(),
                'to' => $products->lastItem(),
            ],
        ];

        $this->cache->putProductList($fingerprint, $data);

        return response()->json($this->withTax($data, $taxCustomer));
    }

    /** Suggestions returned for one search. */
    public const SUGGEST_LIMIT = 8;

    /**
     * GET /api/products/suggest?q= — a few products for the header search box, matched on name, SKU or barcode.
     *
     * Deliberately light: id, name, SKU, brand and image only. No price for anyone (the box is shown to guests
     * and buyers alike, and the list page still applies price visibility), no stock or ERP fields.
     * A variation that matches suggests its group, as the product list does. The same products are listed by
     * /shop?search=, except that the list also searches descriptions.
     */
    public function suggest(Request $request): JsonResponse
    {
        $validated = $request->validate(['q' => ['required', 'string', 'max:100']]);
        $q = trim((string) preg_replace('/\s+/u', ' ', $validated['q']));
        if (mb_strlen($q) < 2) {
            return response()->json(['data' => [], 'query' => $q]);
        }

        $scope = CatalogScope::ids();
        // The same for guests and buyers (no prices); a scoped user gets entries of their own.
        $key = 'suggest:'.md5(mb_strtolower($q).'|'.CatalogScope::fingerprint($scope));
        $data = $this->cache->rememberForProducts($key, 600, fn () => $this->suggestions($q, $scope));

        return response()->json(['data' => $data, 'query' => $q]);
    }

    /** @return list<array<string, mixed>> */
    private function suggestions(string $q, ?array $scope): array
    {
        $escaped = addcslashes($q, '\\%_');
        $contains = '%'.$escaped.'%';
        $startsWith = $escaped.'%';
        $codes = ProductBarcode::lookupCodes($q);

        $codeHits = fn ($query) => $query->select('product_id')->from('product_barcodes')->whereIn('code', $codes);

        // Matching products (variations included), best first: exact code, then name starting with the text, then the rest.
        $candidates = Product::query()
            ->where('is_active', true)
            ->where(function ($m) use ($contains, $codes, $codeHits) {
                $m->where('name', 'like', $contains)->orWhere('sku', 'like', $contains);
                if ($codes !== []) {
                    // A scanned code with or without its leading 0, as the list search does.
                    $m->orWhereIn('sku', $codes)->orWhereIn('id', $codeHits);
                }
            });
        if ($scope !== null) {
            CatalogScope::restrictProducts($candidates, $scope);
        }

        $exact = $codes === []
            ? '0 = 1'
            : '(sku IN ('.implode(',', array_fill(0, count($codes), '?')).') OR id IN (SELECT product_id FROM product_barcodes WHERE code IN ('.implode(',', array_fill(0, count($codes), '?')).')))';
        $candidates->orderByRaw("CASE WHEN {$exact} THEN 0 WHEN name LIKE ? THEN 1 ELSE 2 END", [...$codes, ...$codes, $startsWith])
            ->orderBy('name')
            ->limit(60);

        // Each hit counts for the product that is listed: a variation for its group.
        $topIds = $candidates->get(['id', 'parent_id'])
            ->map(fn ($p) => (int) ($p->parent_id ?? $p->id))
            ->unique()
            ->values();
        if ($topIds->isEmpty()) {
            return [];
        }

        $tops = Product::query()
            ->with(['brand', 'primaryImage'])
            ->where('is_active', true)
            ->whereNull('parent_id')
            ->whereIn('id', $topIds->all());
        if ($scope !== null) {
            CatalogScope::restrictProducts($tops, $scope);
        }
        $byId = $tops->get()->keyBy('id');

        return $topIds
            ->map(fn (int $id) => $byId->get($id))
            ->filter()
            ->take(self::SUGGEST_LIMIT)
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'brand' => $p->brand?->name,
                'image' => $p->primaryImage?->public_url,
                'image_variants' => $this->thumbnails->variantsFor($p->primaryImage),
            ])
            ->values()
            ->all();
    }

    /** Most brands a list can be filtered by at once. */
    public const MAX_BRANDS = 50;

    /**
     * The brand ids asked for: null when none, else a sorted list of distinct ids. Accepts one id, a comma list or
     * an array. Anything that is not a positive whole number is a 422.
     *
     * @return list<int>|null
     */
    public static function brandIds(Request $request): ?array
    {
        $raw = $request->input('brand_id');
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }

        $parts = collect(is_array($raw) ? $raw : explode(',', (string) $raw))
            ->map(fn ($part) => is_scalar($part) ? trim((string) $part) : null)
            ->filter(fn ($part) => $part !== '');

        if ($parts->contains(fn ($part) => $part === null || ! ctype_digit($part) || (int) $part < 1 || strlen($part) > 18)) {
            throw ValidationException::withMessages(['brand_id' => 'brand_id must be one or more brand ids.']);
        }

        $ids = $parts->map(fn ($part) => (int) $part)->unique()->sort()->values();
        if ($ids->count() > self::MAX_BRANDS) {
            throw ValidationException::withMessages(['brand_id' => 'Choose at most '.self::MAX_BRANDS.' brands.']);
        }

        return $ids->isEmpty() ? null : $ids->all();
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $request->validate(['contact_id' => ['nullable', 'integer']]);

        $taxCustomer = $this->taxCustomer($request);
        if ($taxCustomer instanceof JsonResponse) {
            return $taxCustomer;
        }

        $showPrices = $this->canSeePrices();
        $withSiblings = filter_var($request->input('with_siblings', false), FILTER_VALIDATE_BOOLEAN);

        // Checked before the cache: the cached detail is shared by everyone.
        $scope = CatalogScope::ids();
        if ($scope !== null) {
            $product = Product::find($id, ['id', 'parent_id', 'category_id', 'sub_category_id']);
            abort_if(! $product || ! CatalogScope::allowsProduct($product, $scope), 404);
        }

        $cacheKey = $id.($withSiblings ? ':siblings' : '').($showPrices ? ':p' : ':np');
        $cached = $this->cache->getProduct($cacheKey);

        if ($cached) {
            return response()->json($this->withTax($cached, $taxCustomer, list: false));
        }

        $product = Product::with([
            'category',
            'subCategory',
            'brand',
            'media',
            'barcodes',
        ])
            ->where('is_active', true)
            ->findOrFail($id);

        $groupData = ['parent' => null, 'children' => []];

        if ($product->type === 'grouped') {
            $kids = $product->children()->with(['primaryImage', 'barcodes'])->get();
            $groupData['children'] = $kids->map(fn ($p) => $this->formatProduct($p, showPrices: $showPrices))->values()->all();
        } elseif ($product->parent_id && $withSiblings) {
            $parentProduct = $product->parent()->with('primaryImage')->first();
            $siblings = $parentProduct
                ? $parentProduct->children()->with(['primaryImage', 'barcodes'])->where('id', '!=', $product->id)->get()
                : collect();

            $groupData['parent'] = $parentProduct ? [
                'id' => $parentProduct->id,
                'name' => $parentProduct->name,
                'slug' => $parentProduct->slug,
            ] : null;

            $groupData['children'] = $siblings->map(fn ($p) => $this->formatProduct($p, showPrices: $showPrices))->values()->all();
        }

        $data = $this->formatProduct($product, detailed: true, groupData: $groupData, showPrices: $showPrices);

        $this->cache->putProduct($cacheKey, $data);

        return response()->json($this->withTax($data, $taxCustomer, list: false));
    }

    /** Also used by HomepageController, so homepage products match /api/products. */
    public function formatProduct(Product $product, bool $detailed = false, array $groupData = [], bool $showPrices = true): array
    {
        $data = [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'website_url' => $product->website_url,
            'type' => $product->type,
            // The grouped product a variation belongs to (null otherwise), for grouping in carts.
            'parent_id' => $product->parent_id,
            'sku' => $product->sku,
            // Every other code it is sold under (ERP sku_1/sku_2/barcode_number, variation barcodes), for scanning.
            'barcodes' => $product->barcodes->pluck('code')->values()->all(),
            'regular_price' => $showPrices ? $product->regular_price : null,
            'sale_price' => $showPrices ? $product->sale_price : null,
            'current_price' => $showPrices ? $product->current_price : null,
            'on_sale' => $showPrices ? $product->isOnSale() : null,
            'prices_visible' => $showPrices,
            'in_stock' => $product->in_stock,
            'stock_quantity' => $product->manage_stock ? $product->stock_quantity : null,
            'image' => $product->primaryImage?->public_url,
            // Optional WebP variants keyed by size (64/256/512/1024) plus "original"; null when there are none.
            'image_variants' => $this->thumbnails->variantsFor($product->primaryImage),
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->name,
                'slug' => $product->category->slug,
            ] : null,
            'sub_category' => $product->subCategory ? [
                'id' => $product->subCategory->id,
                'name' => $product->subCategory->name,
                'slug' => $product->subCategory->slug,
            ] : null,
            'brand' => $product->brand ? [
                'id' => $product->brand->id,
                'name' => $product->brand->name,
                'slug' => $product->brand->slug,
            ] : null,
        ];

        if ($detailed) {
            $data['description'] = $product->description;
            $data['short_description'] = $product->short_description;
            $data['attributes'] = $product->attributes;
            $data['images'] = $product->media->map(fn ($m) => [
                'url' => $m->public_url,
                'thumbnail' => $m->thumbnail_url,
                'alt' => $m->alt,
                'is_primary' => $m->is_primary,
                'variants' => $this->thumbnails->variantsFor($m),
            ])->values()->all();
            $data['parent'] = $groupData['parent'] ?? null;
            $data['children'] = $groupData['children'] ?? [];
        }

        return $data;
    }

    /**
     * ?contact_id= asks for each product's state tax for that customer. It has to be the signed-in, approved
     * account's own ERP contact id (`erp_contact_id`): the tax tells their state and follows from their prices.
     * Without it: null, and products come back as before.
     */
    private function taxCustomer(Request $request): User|JsonResponse|null
    {
        if (! $request->filled('contact_id')) {
            return null;
        }

        $user = auth('api')->user();

        if (! $user) {
            return response()->json(['message' => 'Sign in to see tax.'], 401);
        }
        if ($user->approval_status !== 'approved') {
            return response()->json(['message' => 'Your account is pending approval.'], 403);
        }
        if ($user->erp_contact_id === null || (string) $user->erp_contact_id !== (string) $request->input('contact_id')) {
            return response()->json(['message' => 'contact_id must be your own account\'s erp_contact_id.'], 403);
        }

        return $user;
    }

    /**
     * Adds `tax` to each product of a list (and `meta.tax`), or to a product and its children: the state tax the
     * ERP would charge this customer (Product::taxFor), null when none. Done after the cache, which stays the same
     * for everyone.
     */
    private function withTax(array $payload, ?User $customer, bool $list = true): array
    {
        if (! $customer) {
            return $payload;
        }

        $products = $list ? $payload['data'] : array_merge([$payload], $payload['children'] ?? []);
        $rules = Product::query()
            ->whereIn('id', array_column($products, 'id'))
            ->get(['id', 'tax_rule_id', 'tax_name', 'tax_state', 'tax_amount', 'tax_per_quantity'])
            ->keyBy('id');
        $add = fn (array $product) => $product + ['tax' => $rules->get($product['id'])?->taxFor($customer->state)];

        if ($list) {
            $payload['data'] = array_map($add, $payload['data']);
            $payload['meta']['tax'] = ['contact_id' => $customer->erp_contact_id, 'state' => $customer->state];
        } else {
            $payload = $add($payload);
            $payload['children'] = array_map($add, $payload['children'] ?? []);
        }

        return $payload;
    }

    public function canSeePrices(): bool
    {
        $user = auth('api')->user();

        return $user && $user->approval_status === 'approved';
    }

    /**
     * Best-seller rank per listed product id (1 = best). A ranked variant gives its parent its rank, because variants
     * are listed under their parent; the best rank wins.
     *
     * @return array<int, int>
     */
    private function bestSellerRanks(): array
    {
        $ranks = [];
        foreach (Product::query()->whereNotNull('best_seller_rank')->get(['id', 'parent_id', 'best_seller_rank']) as $product) {
            $id = (int) ($product->parent_id ?? $product->id);
            $ranks[$id] = min($ranks[$id] ?? PHP_INT_MAX, (int) $product->best_seller_rank);
        }
        asort($ranks);

        return $ranks;
    }

    /** Ranked best sellers first, in rank order, then everything else by name. */
    private function orderByBestSellerRank($query): void
    {
        $ranks = array_slice($this->bestSellerRanks(), 0, 500, true);
        if ($ranks !== []) {
            $cases = implode(' ', array_map(fn (int $id, int $rank) => "WHEN {$id} THEN {$rank}", array_keys($ranks), $ranks));
            $query->orderByRaw("CASE id {$cases} ELSE 2147483647 END");
        }
        $query->orderBy('name');
    }
}
