<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Actions;

use App\Domain\Bookings\Calendars\MeetingLinks;
use App\Domain\Bookings\Holds\RefundPolicy;
use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageReturn;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Support\AppointmentNoticeLog;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Mensajes de la cita (M18): confirmación, recordatorios (`reminder_{horas}`, a las horas que
 * eligió el negocio: 0.78.0), cambio y cancelación. No son publicidad (cumplimiento.md §4.1): la confirmación, el cambio
 * y la cancelación son transaccionales y los recordatorios de utilidad; no piden
 * consentimiento de marketing ni esperan la ventana legal, pero sí respetan la
 * supresión. Por WhatsApp oficial solo con una plantilla de utilidad aprobada elegida en
 * los ajustes (fuera de la ventana de 24 h no hay texto libre); con un WhatsApp no oficial
 * (Imagina Whats, Zender), que no usa plantillas, sale como texto (`whatsAppText`) con
 * «Confirmo» o «Reprogramar» como respuesta escrita (sin botones; la atiende
 * `AppointmentReply`), con la supresión y los topes de esa conexión. Si no, por correo.
 * Clave de idempotencia: `appt:{cita}:{tipo}:{inicio}`, así un cambio de hora vuelve
 * a avisar. Con `whatsapp: false` (lo que se agenda en el chat, que ya confirma ahí
 * mismo) solo sale el correo.
 */
final class AppointmentNotifier
{
    /** Un recordatorio es `reminder_{horas antes}`: así cada hora elegida sale una vez. */
    public const REMINDER = 'reminder_';

    /** La cita sigue igual, pero cambió el enlace de la videollamada porque la atiende otra persona (0.78.0). */
    public const NEW_LINK = 'new_link';

    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly Branding $branding) {}

    /**
     * Un aviso que falla no deshace la cita: se reporta y sigue. Lo que salió (o por qué no) queda en `notice_log`
     * para la sección «Avisos» de la cita y la página de confirmación (lote 0.4.0, docs/avisos.md §4).
     */
    public function send(Workspace $workspace, Appointment $appointment, string $kind, bool $whatsapp = true): ?DispatchResult
    {
        try {
            $result = $this->deliver($workspace, $appointment, $kind, $whatsapp);
        } catch (Throwable $e) {
            report($e);
            $result = null;
        }
        app(AppointmentNoticeLog::class)->record($workspace, $appointment, $kind, self::key($appointment, $kind), $whatsapp, $result);

        return $result;
    }

    /** Clave de idempotencia del aviso (`appt:{cita}:{tipo}:{inicio}`): un cambio de hora vuelve a avisar. */
    public static function key(Appointment $appointment, string $kind): string
    {
        // A la misma hora puede haber más de un enlace nuevo: cada uno avisa.
        $link = $kind === self::NEW_LINK ? ':'.substr(sha1($appointment->staff_id.'|'.$appointment->meeting_url), 0, 10) : '';

        return 'appt:'.$appointment->id.':'.$kind.':'.CarbonImmutable::instance($appointment->starts_at)->getTimestamp().$link;
    }

    /** Qué plantilla aprobada de los ajustes usa el aviso: el enlace nuevo va con la de confirmación, que repite los datos. */
    public static function templateKey(string $kind): string
    {
        return match (true) {
            str_starts_with($kind, self::REMINDER) => 'reminder',
            $kind === self::NEW_LINK => 'confirmation',
            default => $kind,
        };
    }

    private function deliver(Workspace $workspace, Appointment $appointment, string $kind, bool $whatsapp): ?DispatchResult
    {
        $contact = Contact::query()->find($appointment->contact_id);
        $service = BookingService::query()->find($appointment->service_id);
        if ($contact === null || $service === null) {
            return null;
        }
        $settings = BookingSettings::for($workspace);
        $messageKind = str_starts_with($kind, self::REMINDER) ? MessageKind::Utility : MessageKind::Transactional;
        $vars = self::vars($workspace, $appointment, $service);
        $paid = self::payment($appointment, $service, $kind);
        $package = self::package($appointment, $kind);
        $key = self::key($appointment, $kind);
        $templateKey = self::templateKey($kind);
        $waTemplate = ($settings['whatsapp_templates'][$templateKey] ?? null);
        $template = is_string($waTemplate) ? Template::findByPublicId($waTemplate) : null;

        $waAccount = $whatsapp && $contact->phone !== null ? ChannelAccount::defaultFor(Channel::WhatsApp) : null;
        if ($waAccount !== null && $waAccount->isUnofficial()) {
            // WhatsApp no oficial: no hay plantillas de Meta, el aviso va como texto (transaccional o de utilidad, nunca marketing).
            $result = $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $workspace->id, contactId: $contact->id, channel: Channel::WhatsApp, kind: $messageKind,
                sourceType: 'system', sourceId: $appointment->publicId(), context: ['cita' => $vars, 'text' => self::whatsAppText($workspace, $kind, $vars, $service, $paid, $appointment->status === 'confirmed', $package)],
                idempotencyKey: $key.':wa', channelAccountId: $waAccount->id,
            ));
            if ($result->sent()) {
                return $result;
            }
        } elseif ($whatsapp && $template !== null && $contact->phone !== null) {
            $result = $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $workspace->id, contactId: $contact->id, channel: Channel::WhatsApp, kind: MessageKind::Utility,
                sourceType: 'system', sourceId: $appointment->publicId(), templateId: $template->id, context: ['cita' => $vars], idempotencyKey: $key.':wa',
            ));
            if ($result->sent()) {
                return $result;
            }
        }
        if ($contact->email === null) {
            return null;
        }
        [$subject, $text, $html] = $this->email($workspace, $kind, $vars, $service, CarbonImmutable::instance($appointment->starts_at), $paid ?? $package);

        return $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $contact->id, channel: Channel::Email, kind: $messageKind, sourceType: 'system',
            sourceId: $appointment->publicId(), context: ['cita' => $vars, 'subject' => $subject, 'text' => $text, 'html' => $html],
            idempotencyKey: $key.':email',
        ));
    }

    /**
     * El aviso por un WhatsApp no oficial, en texto: sin botones, los recordatorios piden responder «Confirmo» o
     * «Reprogramar» (AppointmentReply entiende esas palabras). A quien ya confirmó o pagó no se le vuelve a pedir (0.79.0).
     *
     * @param  array<string, string>  $v
     * @param  string|null  $paid  lo que se dice de su pago (`payment`)
     * @param  string|null  $package  qué sesión de su paquete es (0.83.0, `package`): va después de la hora
     */
    public static function whatsAppText(Workspace $workspace, string $kind, array $v, BookingService $service, ?string $paid = null, bool $confirmed = false, ?string $package = null): string
    {
        $paid = $paid !== null ? $paid.' ' : '';
        $business = (string) ($workspace->getAttribute('legal_name') ?: $workspace->name);
        $when = __(':fecha a las :hora (:lugar)', ['fecha' => $v['fecha'], 'hora' => $v['hora'], 'lugar' => self::place($kind, $v, $service)]).($package !== null ? '. '.rtrim($package, '.') : '');

        return match (str_starts_with($kind, self::REMINDER) ? self::REMINDER : $kind) {
            'confirmation' => __('¡Hola! :pagoTu cita con :business quedó agendada: :servicio, el :when. Para verla, cambiarla o cancelarla: :url',
                ['pago' => $paid, 'business' => $business, 'servicio' => $v['servicio'], 'when' => $when, 'url' => $v['enlace']]),
            // Si le falta pagar una parte (0.82.0), cuánto y dónde: el recordatorio no llevaba el enlace de la cita.
            self::REMINDER => __($confirmed ? 'Te recordamos tu cita con :business: :servicio, el :when. :pagoResponde «Reprogramar» si necesitas otra hora.'
                : 'Te recordamos tu cita con :business: :servicio, el :when. :pagoResponde «Confirmo» para confirmarla o «Reprogramar» si necesitas otra hora.',
                ['pago' => $paid !== '' ? $paid.__('Puedes pagarlos aquí: :url', ['url' => $v['enlace']]).' ' : '', 'business' => $business, 'servicio' => $v['servicio'], 'when' => $when]),
            'rescheduled' => __('Tu cita con :business cambió de hora: :servicio, el :when. Para verla o cambiarla: :url',
                ['business' => $business, 'servicio' => $v['servicio'], 'when' => $when, 'url' => $v['enlace']]),
            self::NEW_LINK => __('Tu cita con :business sigue a la misma hora: :servicio, el :when. El enlace que te enviamos antes ya no sirve; los datos de tu cita están aquí: :url',
                ['business' => $business, 'servicio' => $v['servicio'], 'when' => $when, 'url' => $v['enlace']]),
            default => __('Cancelamos tu cita con :business: :servicio, el :when. :pagoSi quieres agendar otra: :url',
                ['pago' => $paid, 'business' => $business, 'servicio' => $v['servicio'], 'when' => $when, 'url' => BookingSettings::pageUrl($workspace, $service->slug)]),
        };
    }

    /**
     * Lo que el aviso dice del dinero (0.79.0): que el pago entró, cuánto queda si fue un anticipo (0.82.0, también en los
     * recordatorios) o, si se cancela, si se le devuelve. Con una plantilla de WhatsApp no cabe, porque su texto lo aprobó Meta:
     * ahí va con la variable `cita.saldo`.
     */
    private static function payment(Appointment $appointment, BookingService $service, string $kind): ?string
    {
        $money = fn (string $amount): string => OrderActions::money($amount, (string) $appointment->currency);
        $left = (float) $appointment->balance_due > 0 ? (string) __('Quedan :left por pagar.', ['left' => $money((string) $appointment->balance_due)]) : null;

        return match (true) {
            // La de un paquete (0.83.0): si recuperó la sesión y cuántas le quedan.
            $kind === 'cancelled' => PackageReturn::after($appointment) ?? RefundPolicy::told($appointment, $service),
            $kind === 'confirmation' && RefundPolicy::paid($appointment) => trim(__('Recibimos tu pago de :amount.', ['amount' => $money(RefundPolicy::pending($appointment))]).' '.$left),
            str_starts_with($kind, self::REMINDER) => $left,
            default => null,
        };
    }

    /** «Es la 4 de 10 de tu paquete.», en la confirmación y los recordatorios (0.83.0); null si no usa un paquete. */
    private static function package(Appointment $appointment, string $kind): ?string
    {
        return $kind === 'confirmation' || str_starts_with($kind, self::REMINDER) ? PackageTexts::position($appointment) : null;
    }

    /**
     * Cómo es la cita, con la dirección, el número o el enlace de la videollamada si el servicio los tiene (0.59.0);
     * desde la 0.60.0, el de la reunión de Meet o Teams de esa cita. Al cancelar no se repite.
     *
     * @param  array<string, string>  $v
     */
    private static function place(string $kind, array $v, BookingService $service): string
    {
        $detail = $kind !== 'cancelled' ? (($v['reunion'] ?? '') !== '' ? $v['reunion'] : $service->locationDetail()) : null;

        return $v['lugar'].($detail !== null ? ': '.$detail : '');
    }

    /** @return array<string, string> variables `cita.*` de las plantillas */
    public static function vars(Workspace $workspace, Appointment $appointment, BookingService $service): array
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $start = PublicBooking::es(CarbonImmutable::instance($appointment->starts_at)->setTimezone($tz));
        $meeting = $appointment->meeting_url !== null ? MeetingLinks::label($appointment->meeting_provider) : null;

        return [
            'servicio' => $service->name,
            'fecha' => $start->isoFormat('dddd D [de] MMMM'),
            'hora' => $start->format('g:i a'),
            'duracion' => (string) $service->duration_min,
            'lugar' => $meeting !== null ? __('en línea por :app', ['app' => $meeting]) : __('booking.location.'.$service->location),
            // El enlace de la reunión de Meet o Teams de esta cita (0.60.0); vacío si no tiene.
            'reunion' => (string) ($appointment->meeting_url ?? ''),
            // Lo que falta por pagar si se reservó con un anticipo (0.82.0), para el filtro `moneda`; vacío si no debe nada.
            'saldo' => (float) $appointment->balance_due > 0 ? (string) $appointment->balance_due : '',
            // «Es la 4 de 10 de tu paquete.» (0.83.0): la frase completa; vacío si no usa un paquete.
            'paquete' => PackageTexts::position($appointment) ?? '',
            'enlace' => BookingSettings::manageUrl($workspace, (string) $appointment->manage_token),
            'calendario' => BookingSettings::manageUrl($workspace, (string) $appointment->manage_token).'/calendario.ics',
        ];
    }

    /**
     * Cuándo es la cita, dicho desde hoy en la zona del negocio (0.78.0): «Mañana es tu cita» solo si es mañana.
     *
     * @param  array<string, string>  $v
     */
    private static function reminderSubject(Workspace $workspace, CarbonImmutable $start, array $v): string
    {
        $local = $start->setTimezone($workspace->timezone ?: 'America/Bogota');
        $days = (int) CarbonImmutable::now($local->getTimezone())->startOfDay()->diffInDays($local->startOfDay());

        return match (true) {
            $days <= 0 => __('Tu cita es hoy a las :hora: :servicio', $v),
            $days === 1 => __('Mañana es tu cita: :servicio', $v),
            default => __('Tu cita es el :dia: :servicio', ['dia' => PublicBooking::es($local)->isoFormat('dddd'), 'servicio' => $v['servicio']]),
        };
    }

    /**
     * @param  array<string, string>  $v
     * @return array{0: string, 1: string, 2: string}
     */
    private function email(Workspace $workspace, string $kind, array $v, BookingService $service, CarbonImmutable $start, ?string $paid = null): array
    {
        $brand = $this->branding->for($workspace);
        $business = (string) ($workspace->getAttribute('legal_name') ?: $workspace->name);
        [$subject, $lead] = match (str_starts_with($kind, self::REMINDER) ? self::REMINDER : $kind) {
            'confirmation' => [__('Tu cita quedó agendada: :servicio', ['servicio' => $v['servicio']]), __('Te esperamos.')],
            self::REMINDER => [self::reminderSubject($workspace, $start, $v), __('Te recordamos tu cita.')],
            'rescheduled' => [__('Tu cita cambió de hora: :servicio', ['servicio' => $v['servicio']]), __('Esta es la nueva hora.')],
            self::NEW_LINK => [__('Cambió el enlace de tu cita: :servicio', ['servicio' => $v['servicio']]), __('Tu cita sigue a la misma hora. El enlace que te enviamos antes ya no sirve.')],
            default => [__('Tu cita fue cancelada: :servicio', ['servicio' => $v['servicio']]), __('Cancelamos tu cita.')],
        };
        $when = __(':fecha a las :hora (:lugar)', ['fecha' => $v['fecha'], 'hora' => $v['hora'], 'lugar' => self::place($kind, $v, $service)]);
        // Con algo por pagar (0.82.0), el botón también lo dice: se paga en la página de la cita.
        $action = $kind === 'cancelled' ? __('Agendar otra cita') : ($v['saldo'] !== '' ? __('Ver mi cita o pagar lo que falta') : __('Ver, reprogramar o cancelar'));
        $text = $lead."\n\n".$v['servicio']."\n".$when."\n\n".($paid !== null ? $paid."\n\n" : '').$action.': '.$v['enlace']."\n\n".$business;
        $color = $brand->primaryColor;
        $html = '<div style="font-family:Inter,Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#111827">'
            .'<p style="font-size:13px;color:#6B7280;margin:0 0 16px">'.e($business).'</p>'
            .'<h1 style="font-size:20px;margin:0 0 8px">'.e($lead).'</h1>'
            .'<p style="font-size:16px;font-weight:600;margin:16px 0 4px">'.e($v['servicio']).'</p>'
            .'<p style="font-size:15px;margin:0 0 20px">'.e($when).'</p>'
            .($paid !== null ? '<p style="font-size:15px;margin:0 0 20px">'.e($paid).'</p>' : '')
            .'<p style="margin:24px 0"><a href="'.e($v['enlace']).'" style="background:'.e($color).';color:#fff;padding:12px 20px;border-radius:8px;text-decoration:none;font-weight:600">'.e($action).'</a></p>'
            .($kind !== 'cancelled' ? '<p style="font-size:13px"><a href="'.e($v['calendario']).'">'.e(__('Agregar a mi calendario')).'</a></p>' : '')
            .'</div>';

        return [$subject, $text, $html];
    }
}
