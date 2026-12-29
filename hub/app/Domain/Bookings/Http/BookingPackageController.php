<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackagePresenter;
use App\Domain\Bookings\Packages\PackagePrices;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Los paquetes de sesiones que vende el negocio (0.83.0, docs/diseno/paquetes-sesiones.md §2): crear, cambiar, pausar y archivar
 * (`manageServices`). Verlos, quien usa la agenda. Venderlos y lo ya vendido van en `PackagePurchaseController`.
 */
final class BookingPackageController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly PackagePresenter $present, private readonly RecordAuditLog $audit) {}

    /** GET bookings/packages — todos, con lo que se ha vendido de cada uno; primero los que se venden y al final los archivados */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $rows = BookingPackage::query()->orderByRaw('archived_at IS NOT NULL')->orderByDesc('active')->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => $this->present->packages($this->current->get(), $rows), 'currency' => PackagePrices::currency($this->current->get()),
            'can_manage' => Gate::allows('ws.manageServices')]);
    }

    /** POST bookings/packages · PATCH bookings/packages/{package} — cambiarlo no toca lo ya vendido */
    public function save(Request $request, ?string $package = null): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = $package !== null ? (BookingPackage::findByPublicId($package) ?? abort(404)) : new BookingPackage;
        $need = $model->exists ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$need, 'string', 'max:120'],
            ...self::terms($need),
            // Null significa «no vence» y «no la recupera»: al crearlo se dice, no se adivina.
            'valid_days' => [$model->exists ? 'sometimes' : 'present', 'nullable', 'integer', Rule::in(BookingPackage::VALID_DAYS)],
            'return_hours' => [$model->exists ? 'sometimes' : 'present', 'nullable', 'integer', 'min:0', 'max:720'],
            'book_after_expiry' => ['sometimes', 'boolean'], 'on_page' => ['sometimes', 'boolean'], 'on_chat' => ['sometimes', 'boolean'],
            'offer_when' => ['sometimes', 'nullable', 'string', 'max:300'], 'plus_tax' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('service_ids', $data)) {
            $data['service_ids'] = array_map(fn (BookingService $s): string => $s->id, $this->services((array) $data['service_ids']));
        }
        if (array_key_exists('price', $data)) {
            $data['price'] = Decimal::of((string) $data['price']);
        }
        if (array_key_exists('offer_when', $data)) {
            $data['offer_when'] = trim((string) $data['offer_when']) ?: null;
        }
        if (! $model->exists) {
            self::room();
            $data['workspace_id'] = $this->current->id();
        }
        $model->fill($data)->save();
        $this->audit->handle($package === null ? 'package.created' : 'package.updated', $model, ['package' => $model->name, 'fields' => array_values(array_diff(array_keys($data), ['workspace_id']))], $this->current->id());

        return response()->json(['data' => $this->one($model)], $package === null ? 201 : 200);
    }

    /** POST bookings/packages/preview {service_ids, sessions, price} — lo que sale cada sesión y lo que se ahorra, mientras lo escribe */
    public function preview(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $data = $request->validate(self::terms('required'));
        $currency = PackagePrices::currency($this->current->get());
        $services = $this->services((array) $data['service_ids']);
        $package = (new BookingPackage)->forceFill(['sessions' => (int) $data['sessions'], 'price' => Decimal::of((string) $data['price'])]);

        return response()->json(['per_session' => PackagePrices::perSession($package->price, $package->sessions, $currency), 'savings' => PackagePrices::savings($package, $services, $currency), 'currency' => $currency]);
    }

    /** POST bookings/packages/{package}/state {state: pause|resume|archive|restore} */
    public function state(Request $request, string $package): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = BookingPackage::findByPublicId($package) ?? abort(404);
        $state = (string) $request->validate(['state' => ['required', Rule::in(['pause', 'resume', 'archive', 'restore'])]])['state'];
        if ($state === 'restore' && $model->archived_at !== null) {
            self::room();
        }
        if ($state === 'resume' && $model->archived_at !== null) {
            throw ValidationException::withMessages(['state' => __('Este paquete está archivado. Sácalo del archivo primero.')]);
        }
        $model->forceFill(match ($state) {
            'pause' => ['active' => false],
            'resume' => ['active' => true],
            'archive' => ['archived_at' => $model->archived_at ?? now()],
            // Vuelve en pausa: que se venda otra vez lo decide una persona.
            default => $model->archived_at !== null ? ['archived_at' => null, 'active' => false] : [],
        });
        if ($model->isDirty()) {
            $model->save();
            $this->audit->handle(['pause' => 'package.paused', 'resume' => 'package.resumed', 'archive' => 'package.archived', 'restore' => 'package.restored'][$state], $model, ['package' => $model->name], $this->current->id());
        }

        return response()->json(['data' => $this->one($model)]);
    }

    /** DELETE bookings/packages/{package} — si alguien lo compró o tiene un enlace para comprarlo, se archiva */
    public function destroy(string $package): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $model = BookingPackage::findByPublicId($package) ?? abort(404);
        if (PackagePurchase::query()->where('package_id', $model->id)->exists()) {
            $model->forceFill(['archived_at' => $model->archived_at ?? now()])->save();
            $this->audit->handle('package.archived', $model, ['package' => $model->name], $this->current->id());

            return response()->json(['deleted' => false, 'data' => $this->one($model), 'message' => __('Ya se vendió, así que quedó archivado: lo comprado sigue sirviendo.')]);
        }
        $model->delete();
        $this->audit->handle('package.deleted', $model, ['package' => $model->name], $this->current->id());

        return response()->json(['deleted' => true]);
    }

    /** @return array<string, mixed> */
    private function one(BookingPackage $model): array
    {
        return $this->present->packages($this->current->get(), [$model->refresh()])[0];
    }

    /** @return array<string, list<mixed>> */
    private static function terms(string $need): array
    {
        return [
            'service_ids' => [$need, 'array', 'min:1', 'max:30'], 'service_ids.*' => ['string', 'max:40'],
            'sessions' => [$need, 'integer', 'min:'.BookingPackage::SESSIONS[0], 'max:'.BookingPackage::SESSIONS[1]],
            'price' => [$need, 'numeric', 'gt:0', 'max:999999999'],
        ];
    }

    /**
     * Los servicios elegidos, sin repetir.
     *
     * @param  array<mixed>  $ids
     * @return list<BookingService>
     */
    private function services(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $service = BookingService::findByPublicId((string) $id) ?? throw ValidationException::withMessages(['service_ids' => __('Ese servicio ya no existe. Elige otro.')]);
            $out[$service->id] = $service;
        }

        return array_values($out);
    }

    private static function room(): void
    {
        if (BookingPackage::query()->whereNull('archived_at')->count() >= BookingPackage::MAX) {
            throw ValidationException::withMessages(['name' => __('Puedes tener hasta :count paquetes. Archiva uno que ya no vendas.', ['count' => BookingPackage::MAX])]);
        }
    }
}
