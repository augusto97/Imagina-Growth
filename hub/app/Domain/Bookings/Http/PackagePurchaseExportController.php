<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackagePresenter;
use App\Domain\Bookings\Packages\PurchaseList;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Csv;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * El archivo de los paquetes vendidos (0.83.0, docs/diseno/paquetes-sesiones.md §5): las mismas filas y cifras de la pantalla, con sus
 * filtros. Lleva correos y teléfonos completos: pide `ws.exportContacts`, como las demás descargas de personas.
 */
final class PackagePurchaseExportController
{
    private const CHUNK = 500;

    public function __construct(private readonly CurrentWorkspace $current, private readonly PurchaseList $list, private readonly PackagePresenter $present) {}

    /** GET bookings/package-purchases/export?state=&package=&q= */
    public function __invoke(Request $request, RecordAuditLog $audit): StreamedResponse
    {
        Gate::authorize('ws.useLeads');
        Gate::authorize('ws.exportContacts');
        $data = $request->validate(['state' => ['sometimes', Rule::in(PurchaseList::STATES)], 'package' => ['sometimes', 'nullable', 'string', 'max:40'], 'q' => ['sometimes', 'nullable', 'string', 'max:120']]);
        $ws = $this->current->get();
        $package = isset($data['package']) ? (BookingPackage::findByPublicId((string) $data['package']) ?? abort(404)) : null;
        $state = (string) ($data['state'] ?? 'all');
        $query = $this->list->query($ws, $state, $package, (string) ($data['q'] ?? ''));
        $audit->handle('package.exported', null, ['count' => (clone $query)->count(), 'state' => $state], $ws->id);

        return response()->streamDownload(fn () => $this->current->run($ws, fn () => WorkspaceLocale::run($ws, function () use ($ws, $query): void {
            $this->write($ws, $query);
        })), 'paquetes-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param  Builder<PackagePurchase>  $query */
    private function write(Workspace $ws, Builder $query): void
    {
        $out = fopen('php://output', 'wb');
        if ($out === false) {
            return;
        }
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['id', 'paquete', 'nombre', 'correo', 'telefono', 'estado', 'sesiones', 'usadas', 'disponibles', 'perdidas', 'valor', 'moneda', 'comprado_el', 'vence', 'medio_de_pago',
            'cuenta_como_venta', 'devuelto', 'devuelto_el', 'lo_vendio', 'nota'], ',', '"', '');
        $tz = (string) ($ws->timezone ?: 'America/Bogota');
        $day = fn ($at): string => $at !== null ? $at->copy()->setTimezone($tz)->format('Y-m-d') : '';
        $query->reorder()->chunkById(self::CHUNK, function ($purchases) use ($out, $ws, $day): void {
            $people = Contact::query()->whereIn('id', $purchases->pluck('contact_id')->unique()->values()->all())->get()->keyBy('id');
            $users = User::query()->whereIn('id', $purchases->pluck('created_by')->filter()->unique()->values()->all())->pluck('name', 'id');
            $rows = $this->present->purchases($ws, $purchases);
            foreach ($purchases->values() as $i => $p) {
                /** @var PackagePurchase $p */
                $row = $rows[$i];
                $c = $people->get($p->contact_id);
                fputcsv($out, Csv::row([
                    $p->publicId(), $p->name, $c instanceof Contact ? $c->displayName() : '', (string) ($c->email ?? ''), (string) ($c->phone ?? ''),
                    self::state($p), (int) $row['total'], (int) $row['used'], (int) $row['available'], (int) $row['lost'], (string) $p->price, $p->currency, $day($p->paid_at), $day($p->expires_at),
                    (string) ($row['method'] ?? ''), $p->status === 'pending' ? '' : ($p->counts ? __('Sí') : __('No')), (string) ($p->refunded_amount ?? ''), $day($p->refunded_at),
                    $p->created_by !== null ? (string) $users->get($p->created_by, '') : '', (string) ($p->note ?? ''),
                ]), ',', '"', '');
            }
        });
        fclose($out);
    }

    private static function state(PackagePurchase $p): string
    {
        return match (true) {
            $p->status === 'pending' => __('Sin pagar'), $p->status === 'refunded' => __('Devuelto'), $p->status === 'used' => __('Terminado'),
            $p->status === 'expired', $p->isExpired() => __('Vencido'), default => __('Vigente'),
        };
    }
}
