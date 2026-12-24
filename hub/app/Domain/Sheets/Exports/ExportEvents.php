<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Capture\Models\FormSubmission;
use App\Domain\Capture\Models\LandingSubmission;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Commerce\Models\Order;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Sheets\Models\SheetLink;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * De lo que ya se guarda en la app a la cola de cada hoja (0.90.0): un lead que cambia de etapa, un pedido que se paga, una cita que se mueve.
 * Venga de donde venga el cambio, sale del mismo sitio. Sin ninguna hoja es una lectura de la caché; nunca hace esperar ni falla lo que la
 * persona estaba haciendo.
 *
 * Quien cambia muchos a la vez por fuera del modelo avisa con `many()` o `sales()`; lo que no avise (el nombre de alguien del equipo) lo
 * encuentra el repaso de la noche (`ExportSweep`).
 */
final class ExportEvents
{
    private const LEAD = ['stage', 'pipeline_id', 'contact_id', 'service', 'value_ws', 'owner_id', 'source', 'origin', 'temperature', 'next_step', 'next_step_at', 'won_at', 'lost_at', 'lost_reason', 'lost_reason_key', 'won_order_id', 'won_by_payment'];

    /** `snapshot_hash`: lo que compró puede cambiar sin que cambie lo demás. */
    private const ORDER = ['number', 'status', 'is_paid', 'paid_at', 'currency', 'total', 'total_ws', 'refunded', 'coupon_codes', 'payment_method_title', 'contact_id', 'channel_last', 'channel_first', 'snapshot_hash'];

    private const CHARGE = ['status', 'concept', 'kind', 'amount', 'currency', 'paid_at', 'paid_amount', 'received_amount', 'refunded_amount', 'payment_method', 'provider_payment_id', 'counts_in', 'expires_at', 'contact_id', 'lead_id'];

    private const APPOINTMENT = ['starts_at', 'status', 'service_id', 'staff_id', 'contact_id', 'channel', 'price', 'total', 'balance_due', 'payment_status', 'payment_link_id'];

    /** Lo que se ve de una persona en cualquiera de las hojas. */
    private const PERSON = ['first_name', 'last_name', 'email', 'phone', 'city'];

    private const CONTACT = ['lifecycle_stage', 'orders_count', 'revenue_total_ws', 'last_order_at', 'tags', 'birthday', 'custom_attributes', 'relationship', 'first_source', 'first_seen_at'];

    public static function listen(): void
    {
        Lead::saved(fn (Lead $l) => self::when($l, self::LEAD, fn () => self::lead($l)));
        Lead::deleted(fn (Lead $l) => self::gone($l, 'lead'));
        Order::saved(fn (Order $o) => self::when($o, self::ORDER, fn () => ExportQueue::touch($o->workspace_id, 'order', $o->id, $o->contact_id, ['sales' => $o->is_paid ? $o->paid_at : null])));
        Appointment::saved(fn (Appointment $a) => self::when($a, self::APPOINTMENT, fn () => ExportQueue::touch($a->workspace_id, 'appointment', $a->id, $a->contact_id, ['appointments' => self::last($a->getAttribute('created_at'), $a->starts_at)])));
        Appointment::deleted(fn (Appointment $a) => self::gone($a, 'appointment'));
        PaymentLink::saved(fn (PaymentLink $l) => self::when($l, self::CHARGE, fn () => self::charge($l)));
        PaymentLink::deleted(fn (PaymentLink $l) => self::gone($l, 'charge'));
        Contact::saved(function (Contact $c): void {
            $person = $c->wasChanged(self::PERSON);
            self::when($c, [...self::PERSON, ...self::CONTACT], fn () => self::contact($c, $person));
        });
        ContactConsent::saved(fn (ContactConsent $c) => self::later($c->workspace_id, fn () => ExportQueue::touch($c->workspace_id, 'contact', $c->contact_id, $c->contact_id, [])));

        FormSubmission::saved(fn (FormSubmission $s) => self::later($s->workspace_id, fn () => self::form($s)));
        LandingSubmission::saved(fn (LandingSubmission $s) => self::later($s->workspace_id, fn () => ExportQueue::touch($s->workspace_id, 'landing', $s->id, $s->contact_id, ['form' => $s->created_at], fn (array $l): bool => $l['subject_id'] === $s->page_id)));
        WidgetCapture::saved(fn (WidgetCapture $c) => self::later($c->workspace_id, fn () => ExportQueue::touch($c->workspace_id, 'widget', (string) $c->id, $c->contact_id, ['form' => $c->captured_at], fn (array $l): bool => $l['subject_id'] === $c->widget_id)));
        LeadAdLead::saved(fn (LeadAdLead $a) => self::later($a->workspace_id, fn () => ExportQueue::touch($a->workspace_id, 'ad', $a->id, $a->contact_id, ['form' => $a->status === 'processed' && ! $a->is_test ? $a->received_at : null],
            fn (array $l): bool => $l['subject_id'] === $a->source_id && $l['form_key'] === $a->form_id)));

        // Cambió el nombre de una etapa, de un servicio o de quien atiende: todas las filas lo dicen.
        LeadPipeline::updated(fn (LeadPipeline $p) => self::when($p, ['name', 'stages'], fn () => self::refresh($p->workspace_id, 'leads')));
        BookingService::updated(fn (BookingService $s) => self::when($s, ['name'], fn () => self::refresh($s->workspace_id, 'appointments')));
        BookingStaff::updated(fn (BookingStaff $s) => self::when($s, ['name'], fn () => self::refresh($s->workspace_id, 'appointments')));
    }

    /** Todas las hojas del negocio, o las de un tema, se vuelven a comparar. */
    public static function refresh(string $workspaceId, ?string $subject = null): void
    {
        foreach (ExportIndex::for($workspaceId) as $entry) {
            if ($subject === null || $entry['subject'] === $subject) {
                $link = SheetLink::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->find($entry['id']);
                $link === null ?: ExportQueue::refresh($link);
            }
        }
    }

    /**
     * Cambiaron muchos a la vez y por fuera del modelo: una etiqueta puesta a quinientos clientes, los cobros de una cuenta que se quitó.
     *
     * @param  list<string>  $ids
     */
    public static function many(string $workspaceId, string $record, array $ids): void
    {
        self::later($workspaceId, fn () => ExportQueue::many($workspaceId, $record, $ids));
    }

    /**
     * Cambió cuáles pedidos cuentan o cuánto valen, muchos a la vez y por fuera del modelo: qué estados son una venta, una tienda que se quitó, una
     * tasa que faltaba. Se vuelven a comparar los que están y se buscan los que ahora entran, desde donde empieza la hoja. Un cliente interesado
     * que compró vale lo de su pedido.
     */
    public static function sales(string $workspaceId): void
    {
        self::later($workspaceId, function () use ($workspaceId): void {
            foreach (SheetLink::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('use', 'export')->whereIn('subject', ['sales', 'leads'])->whereIn('status', ['on', 'broken'])->get() as $link) {
                ExportQueue::refresh($link);
                $link->subject === 'leads' ?: $link->forceFill(['filled_at' => null])->save();
            }
        });
    }

    /**
     * El negocio cambió de moneda (`ChangeCurrency`): las cifras de las columnas de dinero son otras, y también su título («Valor en COP») y sus
     * centavos, que se ponen al escribir (`SheetWriter::restyle`).
     */
    public static function currency(string $workspaceId): void
    {
        foreach (SheetLink::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('use', 'export')->get() as $link) {
            if (in_array('money', array_column((array) $link->columns, 'kind'), true)) {
                $link->forceFill(['options' => ['restyle' => true] + (array) $link->options])->save();
                ExportQueue::refresh($link, true);
            }
        }
    }

    private static function lead(Lead $lead): void
    {
        $sold = $lead->won_at !== null && $lead->won_order_id === null && ! $lead->won_by_payment;
        ExportQueue::touch($lead->workspace_id, 'lead', $lead->id, $lead->contact_id, ['leads' => $lead->created_at, 'sales' => $sold ? $lead->won_at : null]);
        // Si el lead se gana o se reabre, sus pagos dejan de contar por su cuenta, o vuelven a contar.
        if (ExportIndex::of($lead->workspace_id, 'charge') !== []) {
            foreach (PaymentLink::withoutWorkspaceScope()->where('workspace_id', $lead->workspace_id)->where('lead_id', $lead->id)->whereNotNull('paid_at')->limit(50)->get() as $charge) {
                ExportQueue::touch($charge->workspace_id, 'charge', $charge->id, $charge->contact_id, ['sales' => $charge->paid_at]);
            }
        }
    }

    private static function charge(PaymentLink $charge): void
    {
        ExportQueue::touch($charge->workspace_id, 'charge', $charge->id, $charge->contact_id, [
            'charges' => self::last($charge->created_at, $charge->paid_at), 'sales' => $charge->status === 'paid' && $charge->counts_in !== null ? $charge->paid_at : null,
        ]);
        foreach (array_filter([$charge->booking_id, $charge->balance_for]) as $id) {
            ExportQueue::touch($charge->workspace_id, 'appointment', $id, null, []);   // lo que falta por pagar de esa cita
        }
    }

    private static function contact(Contact $contact, bool $person): void
    {
        if ($contact->getAttribute('merged_into_id') !== null) {
            return;   // lo suyo pasa al que queda (`ExportQueue::merged`)
        }
        ExportQueue::touch($contact->workspace_id, 'contact', $contact->id, $contact->id, ['contacts' => $contact->first_seen_at ?? $contact->created_at]);
        if ($person) {
            ExportQueue::person($contact->workspace_id, [$contact->id]);
        }
    }

    private static function form(FormSubmission $sent): void
    {
        if (ExportIndex::of($sent->workspace_id, 'submission') === []) {
            return;
        }
        $form = SiteForm::withoutWorkspaceScope()->where('workspace_id', $sent->workspace_id)->where('site_id', $sent->site_id)->where('form_plugin', $sent->form_plugin)->where('form_id', $sent->form_id)->value('id');
        ExportQueue::touch($sent->workspace_id, 'submission', $sent->id, $sent->contact_id, ['form' => $sent->created_at], fn (array $l): bool => $l['subject_id'] === $form);
    }

    private static function gone(Model $model, string $record): void
    {
        self::later((string) $model->getAttribute('workspace_id'), fn () => ExportQueue::touch((string) $model->getAttribute('workspace_id'), $record, (string) $model->getKey(), null, []));
    }

    /** @param list<string> $fields */
    private static function when(Model $model, array $fields, callable $do): void
    {
        if ($model->wasRecentlyCreated || $model->wasChanged($fields)) {
            self::later((string) $model->getAttribute('workspace_id'), $do);
        }
    }

    private static function later(string $workspaceId, callable $do): void
    {
        DB::afterCommit(fn () => rescue(function () use ($workspaceId, $do): void {
            if (ExportIndex::for($workspaceId) !== []) {
                $do();
            }
        }));
    }

    private static function last(?CarbonInterface $a, ?CarbonInterface $b): ?CarbonInterface
    {
        return $a === null || ($b !== null && $b->greaterThan($a)) ? $b : $a;
    }
}
