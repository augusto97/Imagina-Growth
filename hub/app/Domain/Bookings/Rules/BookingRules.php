<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Rules;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Segments\Compiler\SegmentCompiler;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * **La** única que decide si una persona puede agendar un servicio y si lo paga (0.79.0,
 * docs/diseno/acciones-chat-citas-pago.md §6.1). La usan la página, el panel, el chat, el agente y `ScheduleAppointment`:
 * nadie más lee `access`, `free_rule`, `payment_mode` ni las demás reglas del servicio para decidir.
 *
 * El orden: plan → servicio activo → lugar → restricción → máximo por persona → pago. Ante la duda (un grupo que ya no
 * existe, una cuenta de cobros desconectada) la respuesta es no: un servicio nunca queda abierto ni gratis por un fallo.
 *
 * Quien tiene un paquete vigente para ese servicio (0.83.0, docs/diseno/paquetes-sesiones.md §4) usa una sesión (`payment = package`): va
 * después de «No lo pagan» y antes de «Se paga antes», cobre como cobre el servicio. Ya la pagó, así que no la frenan ni la
 * restricción, ni que el servicio no salga en la página, ni una cuenta de cobros desconectada, ni un máximo «una sola vez»; el máximo
 * por días sí, que es el ritmo que puso el negocio. Solo si sabemos quién es: lo que alguien escribe en la página nunca gasta el
 * paquete de otra persona.
 *
 * Sin `final` para que una prueba del cobro o del chat ponga la decisión que necesita.
 */
class BookingRules
{
    /**
     * Si `$contact` puede agendar `$service` y si lo paga. No lanza excepciones: el «no» va en `reason`. Aunque no pueda,
     * `payment`, `amount` y `total` dicen lo que pagaría: el panel lo necesita para «Agendar de todas formas». Corre con el espacio
     * de trabajo activo.
     *
     * @param  Contact|null  $contact  null: todavía no se sabe quién es (la página pública)
     * @param  'chat'|'link'|'team'|'typed'  $identity  de dónde sabemos quién es: su propio chat, su enlace personal, el equipo o lo que escribió en la página
     * @param  'page'|'link'|'chat'|'panel'|null  $place  dónde lo está agendando; null: no se mira el lugar
     */
    public function decide(Workspace $ws, BookingService $service, ?Contact $contact, string $identity, ?string $place = null): BookingDecision
    {
        $contact = self::current($ws, $contact);

        return $this->judge($ws, $service, $contact, $identity, $place, $this->matcher($ws, $contact), $this->inPlan($ws), self::packages($contact, $identity));
    }

    /**
     * Los servicios activos del negocio con su decisión para esa persona en ese lugar, por nombre. Corre con el espacio de
     * trabajo activo.
     *
     * @param  'chat'|'link'|'team'|'typed'  $identity
     * @param  'page'|'link'|'chat'|'panel'  $place
     * @return list<array{service: BookingService, decision: BookingDecision}>
     */
    public function offered(Workspace $ws, ?Contact $contact, string $identity, string $place): array
    {
        $contact = self::current($ws, $contact);
        $matcher = $this->matcher($ws, $contact);
        $plan = $this->inPlan($ws);
        $packages = self::packages($contact, $identity);
        $out = [];
        foreach (BookingService::query()->where('active', true)->orderBy('name')->get() as $service) {
            $out[] = ['service' => $service, 'decision' => $this->judge($ws, $service, $contact, $identity, $place, $matcher, $plan, $packages)];
        }

        return $out;
    }

    /**
     * ¿Ya llegó al máximo de este servicio? Cuentan sus citas activas, cumplidas y no asistidas, y las pagadas a las que les
     * falta hora. Una hora apartada sin pagar no cuenta: elegir otra la reemplaza (§8.1). Es solo base de datos: también
     * sirve dentro del candado de la agenda.
     */
    public function reachedMax(BookingService $service, Contact $contact): bool
    {
        $max = (int) $service->max_per_contact;

        return $max > 0 && $this->counted($service, $contact)->count()
            + BookingHold::query()->where('contact_id', $contact->id)->where('service_id', $service->id)->where('status', 'unplaced')->count() >= $max;
    }

    /** La última cita que cuenta para el máximo («ya la usó el 12 de diciembre»). */
    public function lastUse(BookingService $service, Contact $contact): ?CarbonInterface
    {
        return $this->counted($service, $contact)->orderByDesc('starts_at')->first()?->starts_at;
    }

    /** La cuenta con la que se cobra este servicio: la elegida o, si no eligieron, la preferida. Null si no hay una activa. */
    public function account(BookingService $service): ?PaymentAccount
    {
        return $service->payment_account_id === null ? PaymentAccount::preferred()
            : PaymentAccount::query()->where('status', 'active')->find($service->payment_account_id);
    }

    /**
     * Qué impide cobrar un servicio que se paga antes.
     *
     * @return 'price'|'account'|'currency'|null
     */
    public function paymentProblem(Workspace $ws, BookingService $service): ?string
    {
        if ((float) $service->price <= 0) {
            return 'price';
        }
        $account = $this->account($service);

        return $account === null ? 'account' : ($account->currency !== self::currency($ws) ? 'currency' : null);
    }

    /**
     * Qué hay que arreglar en el servicio, para avisarlo en su tarjeta: no se puede cobrar o su regla quedó sin a quién
     * mirar (un grupo que se borró).
     *
     * @return 'payment_off'|'missing_rule'|null
     */
    public function issue(Workspace $ws, BookingService $service): ?string
    {
        $paid = $service->payment_mode === 'before';
        if ($paid && $this->paymentProblem($ws, $service) !== null) {
            return 'payment_off';
        }
        $restricted = self::restricted($service);
        if ($restricted && self::emptyRule($service->access_rule)) {
            return 'missing_rule';
        }
        $groups = array_values(array_unique([
            ...($restricted ? ContactRuleMatcher::segmentIds($service->access_rule) : []),
            ...($paid ? ContactRuleMatcher::segmentIds($service->free_rule) : []),
        ]));

        return $groups !== [] && Segment::query()->whereKey($groups)->count() < count($groups) ? 'missing_rule' : null;
    }

    /** ¿El negocio tiene algo que solo abre un enlace personal, o alguien con un paquete por usar (0.83.0)? Entonces la página ofrece «Pide tu enlace». */
    public function usesLinks(bool $withPackages = true): bool
    {
        return ($withPackages && $this->packagesInUse()) || BookingService::query()->where('active', true)->get()->contains(fn (BookingService $s) => self::restricted($s) || ($s->payment_mode === 'before' && $s->on_page && ! self::emptyRule($s->free_rule)));
    }

    /** ¿Alguien tiene un paquete por usar (0.83.0)? */
    public function packagesInUse(): bool
    {
        return PackagePurchase::query()->usable()->exists();
    }

    /**
     * ¿Su enlace personal le abre a esta persona algo que la página no: un servicio para algunas personas, uno que a ella no
     * se le cobra o una sesión de su paquete (0.83.0)? Si no, no hay enlace que mandarle.
     */
    public function linkHelps(Workspace $ws, Contact $contact): bool
    {
        foreach ($this->offered($ws, $contact, 'link', 'link') as $row) {
            if (in_array($row['decision']->payment, ['free', 'package'], true) || (self::restricted($row['service']) && in_array($row['decision']->reason, [null, 'max_reached'], true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sin etiquetas ni grupos: nadie la cumple.
     *
     * @param  array{tags?: list<string>, segments?: list<string>}|null  $rule
     */
    public static function emptyRule(?array $rule): bool
    {
        return array_filter((array) ($rule['tags'] ?? []), fn ($t) => is_string($t) && trim($t) !== '') === [] && ContactRuleMatcher::segmentIds($rule) === [];
    }

    /**
     * @param  'chat'|'link'|'team'|'typed'  $identity
     * @param  list<PackagePurchase>  $packages  los de esa persona que se pueden usar hoy
     */
    private function judge(Workspace $ws, BookingService $service, ?Contact $contact, string $identity, ?string $place, ContactRuleMatcher $who, bool $plan, array $packages = []): BookingDecision
    {
        $mine = array_values(array_filter($packages, fn (PackagePurchase $p): bool => $p->covers($service->id)));
        if ($mine !== [] && $contact !== null) {
            $plain = $this->judge($ws, $service, $contact, $identity, $place, $who, $plan);
            if ($plain->payment !== 'free') {
                $reason = match (true) {
                    ! $plan => 'plan',
                    ! $service->active => 'inactive',
                    $place === 'chat' && ! $service->on_chat => 'place',
                    $service->max_per_contact_days !== null && $this->reachedMax($service, $contact) => 'max_reached',
                    default => null,
                };

                return new BookingDecision(allowed: $reason === null, reason: $reason, payment: 'package', packages: $mine, otherwise: $plain,
                    holdMinutes: $plain->holdMinutes, because: $plain->because);
            }
        }
        // Lo que alguien escribe en la página no prueba quién es: ni abre un servicio restringido ni deja de pagar.
        $known = $identity !== 'typed';
        $access = $known && self::restricted($service) ? $who->match($service->access_rule) : null;
        $paid = $service->payment_mode === 'before';
        $free = $paid && $known ? $who->match($service->free_rule) : null;
        $reason = match (true) {
            ! $plan => 'plan',
            ! $service->active => 'inactive',
            ! self::offeredAt($service, $place) => 'place',
            self::restricted($service) && $access === null => 'restricted',
            $contact !== null && $this->reachedMax($service, $contact) => 'max_reached',
            $paid && $free === null && $this->paymentProblem($ws, $service) !== null => 'payment_off',
            default => null,
        };
        $charged = $paid && $free === null;

        return new BookingDecision(
            allowed: $reason === null,
            reason: $reason,
            payment: ! $paid ? 'none' : ($charged ? 'before' : 'free'),
            // Un anticipo (0.82.0) cobra ahora una parte; sin precio no hay nada que cobrar (`payment_off`).
            amount: $charged ? DepositAmount::for($service, $ws) ?? $service->price : null,
            currency: $charged ? self::currency($ws) : null,
            holdMinutes: (int) ($service->hold_minutes ?: BookingService::HOLD_MINUTES),
            because: $free ?? $access,
            total: $charged ? $service->price : null,
        );
    }

    /**
     * Dónde se ofrece. Uno restringido nunca sale en la página pública: esas personas lo agendan por el chat o con su
     * enlace personal. En el panel el equipo ve todos.
     */
    private static function offeredAt(BookingService $service, ?string $place): bool
    {
        return match ($place) {
            'page' => ! self::restricted($service) && $service->on_page,
            'link' => self::restricted($service) || $service->on_page,
            'chat' => $service->on_chat,
            default => true,
        };
    }

    private static function restricted(BookingService $service): bool
    {
        return $service->access !== 'public';
    }

    private static function currency(Workspace $ws): string
    {
        return strtoupper((string) ($ws->currency ?: 'COP'));
    }

    /** @return Builder<Appointment> las citas de esa persona que cuentan para el máximo del servicio */
    private function counted(BookingService $service, Contact $contact): Builder
    {
        $days = $service->max_per_contact_days;

        return Appointment::query()->where('contact_id', $contact->id)->where('service_id', $service->id)->where('status', '!=', 'cancelled')
            // Sin días es «una sola vez»: las sesiones de un paquete (0.83.0) no la gastan. Con días es un ritmo, y cuentan todas.
            ->when($days !== null, fn (Builder $q) => $q->where('starts_at', '>', now()->subDays((int) $days)), fn (Builder $q) => $q->whereNull('package_purchase_id'));
    }

    /**
     * Los paquetes que esa persona puede usar hoy, primero el que vence antes. Lo que alguien escribe en la página no prueba quién es.
     *
     * @return list<PackagePurchase>
     */
    private static function packages(?Contact $contact, string $identity): array
    {
        return $contact === null || $identity === 'typed' ? [] : array_values(PackagePurchase::query()->where('contact_id', $contact->id)->usable()->get()->all());
    }

    /** El perfil que quedó si a esa persona la unieron con otra; null si no es de este negocio. */
    public static function current(Workspace $ws, ?Contact $contact): ?Contact
    {
        for ($i = 0; $contact !== null && is_string($next = $contact->getAttribute('merged_into_id')) && $i < 5; $i++) {
            $contact = Contact::query()->find($next);
        }

        return $contact !== null && $contact->workspace_id === $ws->id ? $contact : null;
    }

    private function matcher(Workspace $ws, ?Contact $contact): ContactRuleMatcher
    {
        return new ContactRuleMatcher(app(SegmentCompiler::class), $ws, $contact);
    }

    /** Se resuelve en cada llamada: quien usa esta clase puede quedar en caché en la ruta. */
    private function inPlan(Workspace $ws): bool
    {
        return app(Entitlements::class)->allows($ws, 'bookings');
    }
}
