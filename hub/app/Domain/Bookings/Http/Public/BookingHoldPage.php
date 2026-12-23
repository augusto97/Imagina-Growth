<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Payments\Actions\CheckPaymentLink;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * La página de una hora apartada (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.2): el botón de pago con su cuenta
 * regresiva, el pago en proceso, el tiempo que se acabó y elegir hora cuando el pago llegó tarde. Vive en la misma dirección
 * que tendrá la cita (`BookingManageController`), que la muestra apenas nace. Corre con el espacio de trabajo activo.
 */
final class BookingHoldPage
{
    public function __construct(
        private readonly PublicBooking $public,
        private readonly SlotFinder $finder,
        private readonly BookingPageParts $parts,
        private readonly BookingRules $rules,
        private readonly CheckPaymentLink $check,
    ) {}

    /** @param array<string, string> $errors */
    public function show(Request $request, Workspace $workspace, string $key, BookingHold $hold, array $errors = [], int $status = 200): Response
    {
        $service = BookingService::query()->find($hold->service_id);
        $settings = BookingSettings::for($workspace);
        $tz = $workspace->timezone ?: 'America/Bogota';
        $start = CarbonImmutable::instance($hold->starts_at);
        $until = CarbonImmutable::instance($hold->pay_until);
        $base = BookingPageParts::base($key).'/cita/'.$hold->manage_token;
        $link = self::link($hold);
        $state = self::state($hold, $link);
        $name = $service->name ?? (string) __('Cita');
        $day = PublicBooking::day($start, $tz);
        $time = PublicBooking::time($start, $tz);

        $picker = $carry = [];
        $newStart = null;
        if ($state === 'unplaced' && $service !== null) {
            $options = $this->parts->staffOptions($service);
            // Arranca con la persona que tenía (0.84.0), como al cambiar una cita.
            $keeper = $this->finder->keeper($service, $hold->staff_id);
            $staff = BookingPageParts::chosenPerson($request, $options, $keeper);
            $carry = BookingPageParts::choice($options, $staff, $keeper);
            try {
                $hora = $request->query('hora');
                $newStart = is_string($hora) && $hora !== '' && ! isset($errors['start']) ? BookingPageParts::instant($hora) : null;
            } catch (InvalidArgumentException) {
                $newStart = null;
            }
            $who = $newStart !== null ? BookingPageParts::whoAt($this->finder, $workspace, $service, $newStart, $staff, $keeper) : null;
            if ($newStart !== null && $who === false) {
                $request->query->set('dia', $newStart->setTimezone($tz)->format('Y-m-d'));
                $errors['start'] = __('Ese horario ya no está disponible. Elige otro.');
                $newStart = null;
            }
            $picker = $this->parts->picker($request, $workspace, $service, $staff, $options, $base, $carry);
            $picker = ($newStart !== null ? BookingPageParts::attends(is_string($who) ? $who : null, $hold->staff_id, paid: true) : []) + $picker
                + ['pickUrl' => $base.BookingPageParts::query($carry), 'listChoice' => BookingPageParts::query($carry)];
        }

        return $this->public->view('bookings.hold', $workspace, $picker + $this->parts->brand($workspace, $key) + [
            'state' => $state,
            'released' => $hold->status === 'released',
            'service' => $service !== null ? $this->parts->serviceCard($workspace, $service, $settings) : [
                'name' => $name, 'description' => null, 'duration' => null, 'price' => null,
                'location' => Str::ucfirst((string) __('booking.location.onsite')), 'location_kind' => 'onsite', 'location_detail' => null, 'color' => null,
            ],
            'day' => Str::ucfirst($day),
            'time' => $time,
            'staffName' => $hold->staff_id !== null ? BookingStaff::query()->find($hold->staff_id)?->name : null,
            'amount' => BookingPageParts::money((string) ($hold->status === 'held' || $link === null ? $hold->price : $link->paid_amount ?? $hold->price), $hold->currency),
            // Con un anticipo (0.82.0), lo que queda para después de reservar.
            'left' => (float) $hold->balance() > 0 ? BookingPageParts::money($hold->balance(), $hold->currency) : null,
            'provider' => $link !== null ? PaymentTexts::provider($link->provider) : null,
            // Con el enlace cerrado no se ofrece pagar.
            'payUrl' => $state === 'held' && $link?->status === 'pending' ? $link->url : null,
            'payUntil' => $until->toIso8601ZuluString(),
            'payUntilLabel' => ($until->setTimezone($tz)->isSameDay(CarbonImmutable::now($tz)) ? '' : PublicBooking::day($until, $tz).', ').PublicBooking::time($until, $tz),
            // Vuelve de la pasarela: puede tardar un momento en confirmar y nadie debe pagar dos veces.
            'back' => self::isBack($request),
            'refund' => $service !== null ? BookingPageParts::refund($service) : null,
            'policy' => $settings['policy'],
            'privacyUrl' => is_string($privacy = $workspace->getAttribute('privacy_policy_url')) && str_starts_with($privacy, 'https://') ? $privacy : null,
            'bookUrl' => $service !== null && $this->public->bookable($workspace) && $this->rules->decide($workspace, $service, null, 'typed', 'page')->allowed
                ? BookingPageParts::base($key).'/reservar/'.$service->slug : null,
            'whatsappUrl' => BookingTicket::whatsappUrl($workspace, match ($state) {
                'unplaced' => __('Hola, ya pagué :service y necesito elegir la hora.', ['service' => $name]),
                'expired', 'refunded' => __('Hola, quiero agendar :service.', ['service' => $name]),
                default => __('Hola, aparté :service para el :day a las :time.', ['service' => $name, 'day' => $day, 'time' => $time]),
            }),
            'newStart' => $newStart?->toIso8601ZuluString(),
            'newLabel' => $newStart !== null ? Str::ucfirst(PublicBooking::day($newStart, $tz)).' · '.PublicBooking::time($newStart, $tz) : null,
            'base' => $base,
            'errors' => $errors,
            'carry' => $carry,
        ], $status);
    }

    /**
     * Lo que pregunta la página cada 5 segundos. Si la persona ya volvió de la pasarela y el aviso no llega, se le pregunta a
     * la pasarela (cada 20 segundos como mucho): lo que diga la dirección no cuenta.
     *
     * @return array{state: string, pay_until: string}
     */
    public function status(Request $request, Workspace $workspace, BookingHold $hold): array
    {
        $link = self::link($hold);
        if ($link !== null && $request->query('volvio') === '1' && in_array(self::state($hold, $link), ['held', 'processing', 'closing'], true)
            && in_array($link->status, ['pending', 'expired'], true) && Cache::add('igr-hold-check:'.$workspace->id.':'.$link->id, 1, 20)) {
            try {
                $this->check->handle($link);
            } catch (PaymentGatewayException) {
                // La pasarela no responde: queda la tarea de cada minuto.
            }
            $hold->refresh();
            $link->refresh();
        }

        return ['state' => self::state($hold, $link), 'pay_until' => $hold->pay_until->toIso8601ZuluString()];
    }

    /** ¿Volvió de la pasarela? Mercado Pago agrega `payment_id` (el texto «null» si no pagó) y Wompi, `id`. */
    public static function isBack(Request $request): bool
    {
        $id = $request->query('payment_id') ?? $request->query('id');

        return is_string($id) && ! in_array($id, ['', 'null'], true);
    }

    /**
     * `closing`: se acabó el tiempo para pagar y la hora se guarda unos minutos más, por si el pago viene en camino.
     *
     * @return 'held'|'processing'|'closing'|'confirmed'|'unplaced'|'refunded'|'expired'
     */
    private static function state(BookingHold $hold, ?PaymentLink $link): string
    {
        $live = $hold->isLive();

        return match (true) {
            $hold->status === 'booked' => 'confirmed',
            $hold->status === 'unplaced' => 'unplaced',
            $hold->status === 'refunded' => 'refunded',
            // Pagado y a un paso de tener su cita (`ConfirmPaidHold`), aunque se haya vencido.
            $link?->status === 'paid', $live && $link?->processing_at !== null => 'processing',
            $live && $hold->pay_until->isFuture() && $link !== null && in_array($link->status, ['pending', 'expired'], true) => 'held',
            $live && $link !== null => 'closing',
            default => 'expired',
        };
    }

    private static function link(BookingHold $hold): ?PaymentLink
    {
        return $hold->payment_link_id !== null ? PaymentLink::query()->find($hold->payment_link_id) : null;
    }
}
