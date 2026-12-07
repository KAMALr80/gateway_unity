<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Services\CacheService;
use App\Support\CatalogScope;
use Illuminate\Http\JsonResponse;

class CategoryController extends Controller
{
    public function __construct(protected CacheService $cache) {}

    public function index(): JsonResponse
    {
        $cached = $this->cache->getCategories();

        if ($cached) {
            return response()->json($this->withCounts($this->scoped($cached)));
        }

        $categories = Category::query()
            ->with(['children', 'primaryImage'])
            ->whereNull('parent_id')        // top-level only — children nested inside
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn($c) => $this->formatCategory($c))
            ->values()->all();

        $data = ['data' => $categories];

        $this->cache->putCategories($data);

        return response()->json($this->withCounts($this->scoped($data)));
    }

    /**
     * The tree a scoped user may see: their category and its sub-categories.
     * Filtered on the way out, so the shared cached tree stays whole.
     */
    private function scoped(array $data): array
    {
        $scope = CatalogScope::ids();
        if ($scope === null) {
            return $data;
        }

        $data['data'] = collect($data['data'])
            ->map(function (array $category) use ($scope) {
                $category['children'] = collect($category['children'])
                    ->filter(fn (array $child) => in_array($child['id'], $scope))
                    ->values()->all();

                return $category;
            })
            ->filter(fn (array $category) => in_array($category['id'], $scope) || ! empty($category['children']))
            ->values()->all();

        return $data;
    }

    public function show(int $id): JsonResponse
    {
        $scope = CatalogScope::ids();
        abort_if($scope !== null && ! in_array($id, $scope), 404);

        $cached = $this->cache->getCategory($id);

        if ($cached) {
            return response()->json($this->withChildCounts($cached, $id));
        }

        $category = Category::with(['parent', 'children', 'primaryImage'])
            ->where('is_active', true)
            ->findOrFail($id);

        $data = $this->formatCategory($category, detailed: true);

        $this->cache->putCategory($id, $data);

        return response()->json($this->withChildCounts($data, $id));
    }

    /** Adds products_count to every sub-category of the tree. */
    private function withCounts(array $data): array
    {
        $counts = $this->subCategoryCounts();
        $data['data'] = array_map(fn (array $category) => $this->withChildCounts($category, $category['id'], $counts), $data['data']);

        return $data;
    }

    /**
     * Adds products_count to each sub-category of one category: how many products /api/products lists for
     * ?category_id={parent}&sub_category_id={child}. The storefront only offers sub-categories that have products.
     */
    private function withChildCounts(array $category, int $parentId, ?array $counts = null): array
    {
        $counts ??= $this->subCategoryCounts();
        $category['children'] = array_map(
            fn (array $child) => ['products_count' => $counts[$parentId.':'.$child['id']] ?? 0] + $child,
            $category['children'] ?? []
        );

        return $category;
    }

    /**
     * Listed products per "category:sub-category" pair. Worked out from the products and renewed with product
     * lists (not with the 24-hour category cache). Live for a scoped user, whose hidden products must not count.
     *
     * @return array<string, int>
     */
    private function subCategoryCounts(): array
    {
        $scope = CatalogScope::ids();
        $compute = function () use ($scope) {
            $query = Product::query()
                ->where('is_active', true)
                ->whereNull('parent_id')
                ->whereNotNull('sub_category_id');
            if ($scope !== null) {
                CatalogScope::restrictProducts($query, $scope);
            }

            return $query->groupBy('category_id', 'sub_category_id')
                ->selectRaw('category_id, sub_category_id, COUNT(*) as aggregate')
                ->get()
                ->mapWithKeys(fn ($row) => [$row->category_id.':'.$row->sub_category_id => (int) $row->aggregate])
                ->all();
        };

        return $scope !== null ? $compute() : $this->cache->rememberForProducts('subcategory-counts', CacheService::TTL_PRODUCTS, $compute);
    }

    private function formatCategory(Category $category, bool $detailed = false): array
    {
        $data = [
            'id'          => $category->id,
            'name'        => $category->name,
            'slug'        => $category->slug,
            'sort_order'  => $category->sort_order,
            'image'       => $category->primaryImage?->public_url,
            'children'    => $category->children
                                ->where('is_active', true)
                                ->map(fn($c) => [
                                    'id'   => $c->id,
                                    'name' => $c->name,
                                    'slug' => $c->slug,
                                    'image' => $c->primaryImage?->public_url,
                                ])->values()->all(),
        ];

        if ($detailed) {
            $data['description'] = $category->description;
            $data['parent']      = $category->parent ? [
                'id'   => $category->parent->id,
                'name' => $category->parent->name,
                'slug' => $category->parent->slug,
            ] : null;
        }

        return $data;
    }
}
