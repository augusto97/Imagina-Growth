<?php

declare(strict_types=1);

namespace Tests\Feature\Sheets\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Sheets\Actions\SaveToSheet;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Sheets\Exports\Jobs\WriteSheet;
use App\Domain\Sheets\Exports\SheetWriter;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Testing\FakeSheets;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Agency\AgencyWorld;

/**
 * Un negocio con Google Sheets conectado (de mentira) para probar «Guardar en una hoja». `keep()` empieza a guardar algo, `write()` hace una
 * vuelta del escritor y `sheet()` dice qué quedó en la hoja.
 *
 * @property FakeSheets $sheets
 * @property User $owner
 * @property Workspace $ws
 */
trait SheetsWorld
{
    public function setUpSheets(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-02-10 10:00:00', 'America/Bogota'));
        Queue::fake([WriteSheet::class]);
        $this->sheets = FakeSheets::install();
        $this->owner = $this->userWith2fa(['name' => 'Laura Dueña']);
        $this->ws = $this->workspaceFor($this->owner, 'Pinturas La 14');
        $this->sheets->connect($this->ws->id);
        $this->api = "/api/w/{$this->ws->publicId()}";
    }

    /** @template T @param Closure(): T $do @return T */
    public function in(Closure $do, ?Workspace $ws = null): mixed
    {
        return app(CurrentWorkspace::class)->run($ws ?? $this->ws, $do);
    }

    /** @param list<string> $columns sin nada, las de fábrica */
    public function keep(string $subject = 'leads', array $columns = [], int $days = 0, ?string $file = null, array $options = [], ?Workspace $ws = null): SheetLink
    {
        $ws ??= $this->ws;
        $since = $days === 0 ? now()->toImmutable() : now()->toImmutable()->subDays($days);

        return $this->in(fn () => app(SaveToSheet::class)->handle(new ExportScope($ws, $subject, $since, $options['pipeline_id'] ?? null, $options['form'] ?? null, $options['form_id'] ?? null,
            $options['form_key'] ?? null), $columns, $file, $this->owner), $ws);
    }

    /** Una vuelta, como la que hace el trabajo de cada minuto. */
    public function write(SheetLink $link): SheetLink
    {
        $ws = Workspace::query()->findOrFail($link->workspace_id);
        $this->in(function () use ($link): void {
            $fresh = SheetLink::query()->find($link->id);
            if ($fresh !== null) {
                app(SheetWriter::class)->handle($fresh);
            }
        }, $ws);

        return SheetLink::withoutWorkspaceScope()->find($link->id) ?? $link;
    }

    /** @return list<list<string>> lo escrito en la hoja, con los títulos primero */
    public function sheet(SheetLink $link): array
    {
        return $this->sheets->read($link->file_id, $link->tab_id);
    }

    /** @return list<array<string, string>> cada fila por el título de sus columnas */
    public function lines(SheetLink $link): array
    {
        $rows = $this->sheet($link);
        $titles = array_shift($rows) ?? [];

        return array_map(fn (array $row): array => array_combine($titles, array_slice(array_pad($row, count($titles), ''), 0, count($titles))), $rows);
    }

    /** El registro cambió, como en otra petición: el que se acaba de crear en la prueba contaría como nuevo. Los eventos de la app lo dejan en la cola. */
    public function changed(Lead|Appointment|PaymentLink|Contact|Order $record, array $with): void
    {
        $this->in(function () use ($record, $with): void {
            $record->newQuery()->findOrFail($record->getKey())->forceFill($with)->save();
            $record->refresh();
        });
    }

    public function person(string $name = 'Ana María Gómez', ?string $phone = '+573001112233', ?string $email = 'ana@example.com', array $more = [], ?Workspace $ws = null): Contact
    {
        [$first, $last] = array_pad(explode(' ', $name, 2), 2, null);

        return $this->in(fn () => Contact::query()->create($more + ['workspace_id' => ($ws ?? $this->ws)->id, 'first_name' => $first, 'last_name' => $last, 'phone' => $phone, 'email' => $email]), $ws);
    }

    public function lead(array $more = [], ?Contact $contact = null, ?Workspace $ws = null): Lead
    {
        $contact ??= $this->person(ws: $ws);

        return $this->in(fn () => Lead::query()->create($more + ['workspace_id' => $contact->workspace_id, 'pipeline_id' => $this->pipeline($ws)->id, 'contact_id' => $contact->id, 'stage' => 'new',
            'origin' => 'whatsapp', 'value_ws' => 250000, 'last_activity_at' => now()]), $ws);
    }

    public function pipeline(?Workspace $ws = null): LeadPipeline
    {
        return $this->in(fn () => LeadPipeline::query()->where('is_default', true)->first() ?? LeadPipeline::query()->create(['workspace_id' => ($ws ?? $this->ws)->id, 'name' => 'Ventas', 'is_default' => true,
            'stages' => [['key' => 'new', 'label' => 'Nuevo', 'color' => 'gray'], ['key' => 'quoted', 'label' => 'Cotizado', 'color' => 'blue'], ['key' => 'won', 'label' => 'Ganado', 'color' => 'green', 'kind' => 'won'],
                ['key' => 'lost', 'label' => 'Perdido', 'color' => 'red', 'kind' => 'lost']]]), $ws);
    }

    public function order(float $total, array $more = [], ?Contact $contact = null): string
    {
        return AgencyWorld::order($this->ws, $total, $more + ['contact_id' => $contact?->id, 'paid_at' => now(), 'created_at' => now()]);
    }

    public function visit(?Contact $contact = null, array $more = []): Appointment
    {
        $contact ??= $this->person();

        return $this->in(function () use ($contact, $more): Appointment {
            $service = BookingService::query()->first() ?? BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Limpieza facial', 'slug' => 'limpieza', 'duration_min' => 60, 'price' => 90000]);

            return Appointment::query()->forceCreate($more + ['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'service_id' => $service->id, 'status' => 'booked', 'channel' => 'manual',
                'starts_at' => now()->addDay()->setTime(20, 0), 'ends_at' => now()->addDay()->setTime(21, 0)]);
        });
    }

    public function charge(?Contact $contact = null, array $more = []): PaymentLink
    {
        $contact ??= $this->person();

        return $this->in(function () use ($contact, $more): PaymentLink {
            $account = PaymentAccount::query()->first() ?? PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => PaymentAccount::MERCADO_PAGO, 'name' => 'Mercado Pago', 'status' => 'active', 'is_default' => true, 'config' => [], 'currency' => 'COP']);

            return PaymentLink::query()->create($more + ['workspace_id' => $this->ws->id, 'payment_account_id' => $account->id, 'provider' => PaymentAccount::MERCADO_PAGO, 'contact_id' => $contact->id,
                'concept' => 'Anticipo de obra', 'amount' => 120000, 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'inbox']);
        });
    }
}
