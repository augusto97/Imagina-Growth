<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Http;

use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackagePrices;
use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Commerce\Support\ProductTax;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Precios con IVA» (0.98.0): en un solo lugar, qué productos, servicios y paquetes muestran «+ IVA» al final. No cambia lo que se cobra. La marca de
 * un servicio o de un paquete también está en su propio editor.
 */
final class PlusTaxController
{
    private const FOUND = 20;

    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET plus-tax */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json($this->all());
    }

    /** PUT plus-tax {products?: {mode, categories, items}, services?: [id…], packages?: [id…]} — las listas son los que lo llevan; los demás quedan sin él */
    public function update(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'products' => ['sometimes', 'array'], 'products.mode' => ['required_with:products', Rule::in(ProductTax::MODES)],
            'products.categories' => ['sometimes', 'array', 'max:'.ProductTax::MAX], 'products.categories.*' => ['string', 'max:40'],
            'products.items' => ['sometimes', 'array', 'max:'.ProductTax::MAX], 'products.items.*' => ['string', 'max:40'],
            'services' => ['sometimes', 'array', 'max:500'], 'services.*' => ['string', 'max:40'],
            'packages' => ['sometimes', 'array', 'max:500'], 'packages.*' => ['string', 'max:40'],
        ], ['products.categories.max' => __('Puedes elegir hasta :n categorías.', ['n' => ProductTax::MAX]), 'products.items.max' => __('Puedes elegir hasta :n productos.', ['n' => ProductTax::MAX])]);

        DB::transaction(function () use ($data): void {
            if (isset($data['products'])) {
                $some = $data['products']['mode'] === 'some';
                ProductTax::save($this->current->get(), [
                    'mode' => $data['products']['mode'],
                    'categories' => $some ? self::mine(ProductCategory::query(), ProductCategory::ID_PREFIX, $data['products']['categories'] ?? []) : [],
                    'items' => $some ? self::mine(Product::query(), Product::ID_PREFIX, $data['products']['items'] ?? []) : [],
                ]);
            }
            if (isset($data['services'])) {
                self::mark(BookingService::query(), self::mine(BookingService::query(), BookingService::ID_PREFIX, $data['services']));
            }
            if (isset($data['packages'])) {
                self::mark(BookingPackage::query(), self::mine(BookingPackage::query(), BookingPackage::ID_PREFIX, $data['packages']));
            }
        });
        $this->audit->handle('workspace.plus_tax_updated', $this->current->get(), ['fields' => array_keys($data)], $this->current->id());

        return response()->json($this->all());
    }

    /** GET plus-tax/options?type=products|categories&q= — para elegir unos cuantos; una variación hace lo de su producto y no sale aquí */
    public function options(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['type' => ['required', Rule::in(['products', 'categories'])], 'q' => ['nullable', 'string', 'max:80']]);
        $q = trim((string) ($data['q'] ?? ''));
        $like = '%'.addcslashes($q, '%_\\').'%';
        if ($data['type'] === 'categories') {
            return response()->json(['data' => self::named(ProductCategory::query()->whereNull('deleted_at')->when($q !== '', fn (Builder $w) => $w->where('name', 'like', $like))->orderBy('name')->limit(self::FOUND)->get(['id', 'name'])->all())]);
        }
        $rows = self::catalog()->when($q !== '', fn (Builder $w) => $w->where(fn (Builder $x) => $x->where('name', 'like', $like)->orWhere('sku', $q)->orWhere('external_id', $q)))
            ->orderByDesc('purchases_90d')->orderBy('name')->limit(self::FOUND)->get(['id', 'name']);

        return response()->json(['data' => self::named($rows->all())]);
    }

    /** @return array<string, mixed> */
    private function all(): array
    {
        $ws = $this->current->get();
        $rule = ProductTax::rule($ws);
        $count = self::catalog()->toBase()->selectRaw('COUNT(*) AS total, COALESCE(SUM(plus_tax), 0) AS marked')->first();
        $row = fn (BookingService|BookingPackage $m): array => ['id' => $m->publicId(), 'name' => $m->name, 'price' => $m->price !== null ? (string) $m->price : null, 'plus_tax' => $m->plus_tax];

        return [
            'products' => [
                'mode' => $rule['mode'], 'total' => (int) ($count->total ?? 0), 'marked' => (int) ($count->marked ?? 0),
                'categories' => $rule['categories'] === [] ? [] : self::named(ProductCategory::query()->whereIn('id', $rule['categories'])->orderBy('name')->get(['id', 'name'])->all()),
                'items' => $rule['items'] === [] ? [] : self::named(Product::query()->whereIn('id', $rule['items'])->orderBy('name')->get(['id', 'name'])->all()),
            ],
            // Uno sin precio no tiene dónde decirlo.
            'services' => array_values(BookingService::query()->where('price', '>', 0)->orderByDesc('active')->orderBy('name')->get()->map($row)->all()),
            'packages' => array_values(BookingPackage::query()->whereNull('archived_at')->orderBy('name')->get()->map($row)->all()),
            'currency' => PackagePrices::currency($ws),
        ];
    }

    /** @return Builder<Product> los publicados, sin sus variaciones */
    private static function catalog(): Builder
    {
        return Product::query()->whereNull('deleted_at')->whereNull('parent_external_id')->where('status', 'publish');
    }

    /**
     * Los ID internos de los que sí son de este negocio.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query  ya con su negocio
     * @param  array<mixed>  $ids
     * @return list<string>
     */
    private static function mine(Builder $query, string $prefix, array $ids): array
    {
        $ids = array_values(array_filter(array_map(fn ($id): ?string => PrefixedId::decode($prefix, (string) $id), $ids)));

        return $ids === [] ? [] : array_values(array_map(strval(...), $query->whereIn('id', $ids)->pluck('id')->all()));
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $ids
     */
    private static function mark(Builder $query, array $ids): void
    {
        (clone $query)->where('plus_tax', false)->whereIn('id', $ids)->update(['plus_tax' => true]);
        $query->where('plus_tax', true)->whereNotIn('id', $ids)->update(['plus_tax' => false]);
    }

    /**
     * @param  array<array-key, Product|ProductCategory>  $rows
     * @return list<array{id: string, name: string}>
     */
    private static function named(array $rows): array
    {
        return array_values(array_map(fn (Product|ProductCategory $r): array => ['id' => $r->publicId(), 'name' => (string) $r->getAttribute('name')], $rows));
    }
}
