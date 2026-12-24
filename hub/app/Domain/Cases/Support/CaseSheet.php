<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Support\Xlsx;
use Generator;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Descargar el registro» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): **todos** los casos que entraron en el periodo, uno por fila, con la
 * fecha y la hora en que entraron, su plazo y su respuesta. También los anulados, con su motivo: es el libro de los casos y no se le quita
 * nada. Los filtros de la pantalla no lo recortan. Corre con el espacio de trabajo activo.
 */
final class CaseSheet
{
    private const BATCH = 300;

    /**
     * Los que entraron en los últimos `$days` días (0 = todos).
     *
     * @return Builder<SupportCase>
     */
    public static function query(int $days): Builder
    {
        return SupportCase::query()->when($days > 0, fn (Builder $q) => $q->where('received_at', '>=', now()->subDays($days)));
    }

    /** @return int cuántos casos lleva el archivo */
    public static function write(Workspace $ws, int $days, string $path): int
    {
        $business = trim(BusinessProfile::for($ws)['name']) ?: $ws->name;
        $today = CaseRecord::day(CaseDeadline::local($ws, now())->toDateString());
        $period = $days > 0 ? __('Los que entraron del :from al :until.', ['from' => CaseRecord::day(CaseDeadline::local($ws, now()->subDays($days))->toDateString()), 'until' => $today]) : __('Todos los que han entrado hasta el :until.', ['until' => $today]);

        return Xlsx::write($path, (string) __('Casos'), self::columns(), self::rows($ws, $days), [
            (string) __('Casos de :business', ['business' => $business]),
            $period.' '.__('Las horas son las del negocio (:zone).', ['zone' => 'UTC'.CaseDeadline::local($ws, now())->format('P')]),
        ], BrandKit::color($ws) ?? '#1F2937');
    }

    /** @return list<array{label: string, width?: int, type?: 'text'|'number'|'date'|'datetime'}> */
    private static function columns(): array
    {
        $of = fn (string $label, int $width, string $type = 'text'): array => ['label' => $label, 'width' => $width, 'type' => $type];

        /** @var list<array{label: string, width?: int, type?: 'text'|'number'|'date'|'datetime'}> $columns */
        $columns = [
            $of(__('Número'), 10, 'number'), $of(__('De qué es'), 14), $of(__('Estado'), 22), $of(__('Entró'), 18, 'datetime'), $of(__('Por dónde'), 26),
            $of(__('Cliente'), 26), $of(__('Correo'), 28), $of(__('Teléfono'), 18), $of(__('Asunto'), 34), $of(__('Qué pasó'), 50), $of(__('Pedido o cita'), 24),
            $of(__('Responsable'), 22), $of(__('Equipo'), 18), $of(__('Responder a más tardar'), 22, 'date'), $of(__('Fecha antes de darle más tiempo'), 30, 'date'), $of(__('Respondido'), 18, 'datetime'),
            $of(__('¿A tiempo?'), 12), $of(__('Días hábiles que tardó'), 22, 'number'), $of(__('La respuesta'), 50), $of(__('Veces que se volvió a abrir'), 26, 'number'), $of(__('La última vez'), 18, 'datetime'),
            $of(__('Calificación (1 a 5)'), 20, 'number'), $of(__('Por qué se anuló'), 34),
        ];

        return $columns;
    }

    /** @return Generator<int, list<string|int|bool|\DateTimeInterface|null>> */
    private static function rows(Workspace $ws, int $days): Generator
    {
        $services = BookingService::query()->pluck('name', 'id')->all();
        $teams = InboxTeam::query()->pluck('name', 'id')->all();
        foreach (self::query($days)->lazyById(self::BATCH, 'number')->chunk(self::BATCH) as $cases) {
            $of = fn (string $column): array => $cases->pluck($column)->filter()->unique()->values()->all();
            $people = Contact::query()->whereIn('id', $of('contact_id'))->get()->keyBy('id');
            $users = User::query()->whereIn('id', $of('owner_id'))->pluck('name', 'id')->all();
            $orders = Order::query()->whereIn('id', $of('order_id'))->pluck('number', 'id')->all();
            $appointments = Appointment::query()->whereIn('id', $of('appointment_id'))->get(['id', 'service_id', 'starts_at'])->keyBy('id');
            foreach ($cases as $c) {
                /** @var SupportCase $c */
                $contact = $people->get($c->contact_id);
                $appointment = $appointments->get($c->appointment_id);
                $wrote = fn (string $key, mixed $own): ?string => is_string($own) && $own !== '' ? $own : ($c->sender[$key] ?? null);
                yield [
                    $c->number, CaseRecord::kind($c->kind), CaseRecord::status($c->status, $c->waiting_on), CaseDeadline::local($ws, $c->received_at), CaseRecord::via($c->created_via),
                    $wrote('name', $contact?->displayName()), $wrote('email', $contact?->email), $wrote('phone', $contact?->phone), $c->subject, self::line($c->what),
                    match (true) {
                        isset($orders[$c->order_id ?? '']) => '#'.ltrim((string) $orders[$c->order_id], '#'),
                        $appointment !== null => trim(($services[$appointment->service_id] ?? '').' '.CaseDeadline::local($ws, $appointment->starts_at)->format('d/m/Y')),
                        default => $c->reference,
                    },
                    $users[$c->owner_id ?? ''] ?? null, $teams[$c->team_id ?? ''] ?? null, CaseDeadline::local($ws, $c->due_at)->startOfDay(),
                    $c->first_due_at !== null ? CaseDeadline::local($ws, $c->first_due_at)->startOfDay() : null, $c->resolved_at !== null ? CaseDeadline::local($ws, $c->resolved_at) : null,
                    $c->onTime(), $c->took, self::line($c->answer), $c->reopened, $c->reopened_at !== null ? CaseDeadline::local($ws, $c->reopened_at) : null, $c->rating, self::line($c->cancel_reason),
                ];
            }
        }
    }

    /** En una celda, un salto de línea pega las palabras. Tal como se escribió está en el PDF del caso. */
    private static function line(?string $text): string
    {
        return trim((string) preg_replace('/\s*\R\s*/u', ' ', (string) $text));
    }
}
