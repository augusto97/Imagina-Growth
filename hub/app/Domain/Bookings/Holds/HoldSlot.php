<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Data\BookingOutcome;
use App\Domain\Bookings\Data\BookingRequest;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Jobs\CancelLinkAtGateway;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Aparta la hora de un servicio que se paga antes y le crea su enlace de pago (0.79.0,
 * docs/diseno/acciones-chat-citas-pago.md §8.1). La hora se guarda dentro del candado de la agenda; el lead y el enlace,
 * que llaman afuera, después. Si la pasarela no crea el enlace, la hora se suelta (`link_failed`).
 *
 * Una persona tiene una sola hora apartada: tocar otra del mismo servicio con 10 minutos o más por delante la mueve y sirve
 * el mismo enlace; en los demás casos la anterior se suelta (`replaced`). Tocar dos veces la misma devuelve la misma. Lo que
 * alguien escribe en la página no prueba quién es (`typed`): no ve ni mueve la hora que otro apartó, y solo reemplaza las
 * que también salieron de la página.
 *
 * Con anticipo (0.82.0, docs/diseno/anticipos-citas.md §5.2) el enlace cobra una parte (`price`) y el apartado guarda lo que
 * vale (`total`): mover la hora lo conserva. El lead nace con lo que cobra el enlace, no con el total.
 */
final class HoldSlot
{
    /** Con menos minutos que estos por delante no se mueve la misma hora: se aparta otra con el plazo completo. */
    private const MOVE_MIN = 10;

    public function __construct(
        private readonly SlotFinder $slots,
        private readonly BookingRules $rules,
        private readonly LeadIntake $leads,
        private readonly CreatePaymentLink $links,
        private readonly HoldNotifier $tell,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  BookingDecision  $decision  la de `BookingRules`, con `payment = before`
     *
     * @throws SlotTaken
     * @throws BookingNotAllowed
     * @throws BookingBusy
     * @throws PaymentLinkFailed
     */
    public function handle(Workspace $ws, BookingService $service, CarbonImmutable $start, Contact $contact, BookingRequest $request, BookingDecision $decision): BookingOutcome
    {
        $start = $start->utc()->startOfMinute();
        $slots = ($request->teamSlots ? $this->slots->forTeam() : $this->slots)->askingOnce();
        self::free($slots, $ws, $service, $start, $request); // los calendarios se consultan antes del candado

        [$hold, $isNew, $dropped] = AgendaLock::run($ws->id, function () use ($ws, $service, $start, $contact, $request, $decision, $slots): array {
            if (! $request->skipRule && $this->rules->reachedMax($service, $contact)) {
                throw new BookingNotAllowed($decision->denied('max_reached'));
            }
            $live = $this->liveOf($contact, $request);
            // En el chat de la web tampoco se sabe quién es, pero sigue siendo el mismo chat: sus horas de ahí sí se mueven.
            $unknown = $request->identity === 'typed' && $request->conversation === null;
            $same = $live->first(fn (BookingHold $h) => $h->service_id === $service->id && $h->starts_at->equalTo($start)
                && ($request->staffId === null || $h->staff_id === $request->staffId)
                && (! $unknown || $h->created_at?->gt(now()->subMinutes(self::MOVE_MIN)) === true));
            if ($same !== null) {
                return [$same, false, []];
            }
            // Con un anticipo, también tiene que valer lo mismo (0.82.0): si subieron el precio, lo que se le acaba de decir es lo nuevo.
            $total = (float) $decision->balance() > 0 ? $decision->total : null;
            $moved = $unknown ? null : $live->first(fn (BookingHold $h) => $h->service_id === $service->id && $h->payment_link_id !== null
                && $h->pay_until->gte(now()->addMinutes(self::MOVE_MIN)) && $h->currency === $decision->currency && (float) $h->price === (float) $decision->amount
                && (float) $h->total === (float) $total);
            $dropped = $live->reject(fn (BookingHold $h) => $h->is($moved))->values();
            foreach ($dropped as $old) {
                $old->forceFill(['status' => 'released', 'end_reason' => 'replaced'])->save();
            }
            $payUntil = $moved !== null ? CarbonImmutable::instance($moved->pay_until) : CarbonImmutable::now()->addMinutes($decision->holdMinutes);
            if ($start->isFuture() && $start->lessThanOrEqualTo($payUntil)) {
                throw new SlotTaken(__('Esa hora empieza antes de que se acabe el tiempo para pagar. Elige una más tarde.'));
            }
            $finder = $slots->ignoring($moved);
            $free = self::free($finder, $ws, $service, $start, $request);
            if ($free === false || $finder->clashes($service, $start, $free)) {
                throw $request->teamSlots && $request->otherTime ? SlotTaken::otherTime($start) : new SlotTaken(__('Ese horario ya no está disponible. Elige otro.'));
            }
            $at = ['starts_at' => $start, 'ends_at' => $start->addMinutes($service->duration_min), 'staff_id' => $free];
            $said = array_filter(['notes' => $request->notes, 'answers' => $request->answers !== [] ? $request->answers : null, 'conversation_id' => $request->conversation?->id],
                fn ($v) => $v !== null && $v !== '');
            if ($moved !== null) {
                $moved->forceFill($at + $said)->save();

                return [$moved, false, $dropped->all()];
            }

            return [BookingHold::query()->create($at + $said + [
                'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'service_id' => $service->id, 'site_id' => $request->siteId, 'created_by' => $request->userId,
                'status' => 'held', 'channel' => $request->channel, 'price' => (string) $decision->amount, 'currency' => (string) $decision->currency,
                'total' => $total,
                'pay_until' => $payUntil, 'held_until' => $payUntil->addMinutes((int) config('igr-bookings.holds.margin_min', 5)),
                'source' => $request->source !== [] ? $request->source : null, 'manage_token' => ManageToken::generate(),
            ]), true, $dropped->all()];
        });

        foreach ($dropped as $old) {
            CancelLinkAtGateway::for($old->workspace_id, $old->payment_link_id);
            $this->audit->handle('booking_hold.released', $old, ['reason' => 'replaced'], $ws->id, null, $request->userId);
        }
        if ($isNew) {
            $this->audit->handle('booking_hold.created', $hold, ['service' => $service->publicId(), 'channel' => $hold->channel, 'price' => $hold->price, 'currency' => $hold->currency], $ws->id, null, $request->userId);
        }
        $link = $this->link($ws, $service, $contact, $hold, $request);

        return BookingOutcome::held($hold, $link, $this->tell->held($ws, $hold, $link));
    }

    /** @return Collection<int, BookingHold> las horas apartadas vigentes de esa persona que este pedido puede tocar */
    private function liveOf(Contact $contact, BookingRequest $request): Collection
    {
        return BookingHold::query()->live()->where('contact_id', $contact->id)
            ->when($request->identity === 'typed', fn ($q) => $request->conversation !== null ? $q->where('conversation_id', $request->conversation->id) : $q->where('channel', 'page'))->orderByDesc('created_at')->lockForUpdate()->get();
    }

    private static function free(SlotFinder $slots, Workspace $ws, BookingService $service, CarbonImmutable $start, BookingRequest $request): string|null|false
    {
        if ($request->teamSlots && $request->otherTime) {
            return $start->isPast() ? false : $slots->openAt($ws, $service, $start, $request->staffId);
        }

        return $slots->freeAt($ws, $service, $start, $request->staffId);
    }

    /** El enlace del apartado: el que ya tiene o uno nuevo. Dos toques a la vez esperan al mismo. */
    private function link(Workspace $ws, BookingService $service, Contact $contact, BookingHold $hold, BookingRequest $request): PaymentLink
    {
        return AgendaLock::hold($hold->id, function () use ($ws, $service, $contact, $hold, $request): PaymentLink {
            $hold->refresh();
            // Por `booking_id` si el proceso murió después de crearlo y antes de anotarlo en el apartado.
            $link = $hold->payment_link_id !== null ? PaymentLink::query()->find($hold->payment_link_id)
                : PaymentLink::query()->where('workspace_id', $ws->id)->where('booking_id', $hold->id)->whereNotNull('url')->first();
            if ($link !== null) {
                $hold->forceFill(['payment_link_id' => $link->id])->save();

                return $link;
            }
            if ($hold->status !== 'held') {
                throw new PaymentLinkFailed(__('No pudimos crear el enlace de pago. Inténtalo de nuevo.'));
            }
            $lead = $this->lead($ws, $service, $contact, $hold, $request);
            try {
                $link = $this->links->handle($contact, $request->conversation, $lead, [
                    ...($hold->total !== null ? ['kind' => 'deposit', 'concept' => __('Anticipo · :service', ['service' => $service->name])] : ['concept' => $service->name]),
                    'amount' => $hold->price, 'account_id' => $this->rules->account($service)?->publicId(), 'expires_at' => $hold->pay_until,
                    'booking_id' => $hold->id, 'return_url' => BookingSettings::manageUrl($ws, (string) $hold->manage_token), 'lead' => false,
                ], 'booking', $request->userId);
            } catch (Throwable $e) {
                $hold->forceFill(['status' => 'released', 'end_reason' => 'link_failed'])->save();
                $this->audit->handle('booking_hold.released', $hold, ['reason' => 'link_failed'], $ws->id, null, $request->userId);
                Log::warning('igr.bookings.link_failed', ['workspace' => $ws->id, 'hold' => $hold->id, 'error' => class_basename($e)]);
                HoldTeamNotice::linkFailed($ws, $service, $e, $request->userId);
                throw new PaymentLinkFailed(HoldTeamNotice::whyLinkFailed($e), previous: $e);
            }
            $hold->forceFill(['payment_link_id' => $link->id])->save();

            return $link;
        });
    }

    /**
     * El lead de esta hora, con la referencia que tendrá su cita. Solo lleva el cobro si nació aquí o de otra hora del mismo
     * servicio que apartó y no pagó: el de «Página web nueva» sigue abierto y el pago cuenta aparte (§8.4).
     */
    private function lead(Workspace $ws, BookingService $service, Contact $contact, BookingHold $hold, BookingRequest $request): ?Lead
    {
        $ref = Appointment::ID_PREFIX.'_';
        $captured = rescue(fn () => $this->leads->capture(new LeadIntakeInput(workspaceId: $ws->id, contactId: $contact->id, origin: 'booking', originRef: $ref.$hold->id,
            service: $service->name, value: $hold->price, source: $request->source, siteId: $request->siteId)));
        $id = is_string($captured) ? (string) preg_replace('/^[a-z]+_/', '', $captured) : '';
        if (strlen($id) !== 26) {
            return null;
        }
        $hold->forceFill(['lead_id' => $id])->save();
        $lead = Lead::query()->where('origin', 'booking')->find($id);
        if ($lead === null || $lead->origin_ref === $ref.$hold->id) {
            return $lead;
        }
        $from = str_starts_with((string) $lead->origin_ref, $ref) ? substr((string) $lead->origin_ref, strlen($ref)) : '';

        return BookingHold::query()->where('contact_id', $contact->id)->where('service_id', $service->id)->whereIn('status', ['held', 'expired', 'released'])->find($from) !== null ? $lead : null;
    }
}
