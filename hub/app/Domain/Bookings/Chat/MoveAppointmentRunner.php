<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PackageExpires;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Mover una cita del cliente a otra hora (0.90.0). Quien la autoriza puede elegir otra, con las reglas del equipo: dentro del horario y
 * libre, sin la anticipación mínima que se le pide al cliente. Si la hora se ocupó mientras tanto, se dice cuáles quedan ese día.
 */
final class MoveAppointmentRunner extends AppointmentRunner
{
    /** Las que se nombran cuando la que quería no se puede. */
    private const OTHERS = 4;

    public function __construct(private readonly ChangeAppointment $change, private readonly ChatSlots $slots, private readonly SlotFinder $finder) {}

    public function type(): string
    {
        return OwnThings::type(OwnThings::MOVE);
    }

    /** @return array<string, mixed> */
    public static function data(Appointment $appointment, BookingService $service, CarbonImmutable $to): array
    {
        return self::about($appointment, $service) + ['to' => $to->setTimezone(ChatSlots::timezone(self::workspace()))->format('Y-m-d\TH:i')];
    }

    /** Con la hora que eligió una persona: tiene que estar libre. */
    public function values(AgentAction $action, array $input): array
    {
        $to = is_string($input['to'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $input['to']) === 1 ? self::local($input['to']) : null;
        $appointment = is_string($input['appointment'] ?? null) ? Appointment::query()->find($input['appointment']) : null;
        $service = $appointment !== null ? BookingService::query()->find($appointment->service_id) : null;
        $problem = match (true) {
            $to === null => (string) __('Elige el día y la hora.'),
            $to->isPast() => (string) __('Esa hora ya pasó. Elige otra.'),
            $appointment === null || $service === null || ! $appointment->isActive() => (string) __('Esa cita ya no se puede cambiar.'),
            $this->free($appointment, $service, $to) => null,
            default => (string) __('Esa hora no está libre.').$this->others($appointment, $service, $to),
        };

        return [$input, $problem !== null ? ['field' => 'to', 'message' => $problem, 'missing' => $to === null] : null];
    }

    public function summary(ActionCall $call): string
    {
        return (string) __('¿Confirmas que movemos tu cita de :service para el :when?', ['service' => self::str($call, 'service'), 'when' => ChatSlots::when(self::workspace(), self::to($call))]);
    }

    public function fields(ActionCall $call): array
    {
        return [
            self::serviceField($call),
            self::field('starts_at', (string) __('Cita de ahora'), ChatSlots::when(self::workspace(), self::startsAt($call))),
            self::field('to', (string) __('Nueva hora'), ChatSlots::when(self::workspace(), self::to($call)), 'datetime', self::str($call, 'to')),
        ];
    }

    public function cannot(ActionCall $call): ?string
    {
        return self::changedSince($call, self::appointment($call));
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $started = hrtime(true);
        $ms = fn (): int => intdiv(hrtime(true) - $started, 1_000_000);
        $appointment = self::appointment($call);
        $service = $appointment !== null ? BookingService::query()->find($appointment->service_id) : null;
        if (($why = $this->cannot($call)) !== null || $appointment === null || $service === null) {
            return ActionOutcome::failed('gone', $ms(), why: $why ?? (string) __('Ese servicio ya no existe.'));
        }
        // Lo que autoriza una persona va con las reglas del equipo: pudo responder cuando ya faltaba menos de lo que se le pide al cliente.
        $team = $call->runId !== null && AgentActionRun::query()->whereKey($call->runId)->whereNotNull('decided_by')->exists();
        try {
            $this->change->reschedule(self::workspace(), $appointment, self::to($call), 'contact', confirmedInChat: true, team: $team);
        } catch (SlotTaken) {
            return ActionOutcome::failed('refused', $ms(), why: (string) __('Esa hora ya se ocupó.').$this->others($appointment, $service, self::to($call)));
        } catch (BookingBusy) {
            return ActionOutcome::failed('busy', $ms(), why: (string) __('Hay varias reservas a la vez. Inténtalo otra vez en un momento.'));
        } catch (PackageExpires) {
            return ActionOutcome::failed('refused', $ms(), why: (string) __('La sesión es de un paquete que vence antes de esa hora. Tiene que ser antes.'));
        } catch (InvalidArgumentException $e) {
            return ActionOutcome::failed('gone', $ms(), why: $e->getMessage());
        }

        return new ActionOutcome(true, null, $ms(), [(string) __('Servicio') => self::str($call, 'service'), (string) __('Nueva hora') => ChatSlots::when(self::workspace(), self::to($call))],
            left: ['say' => AppointmentTexts::moved(self::workspace(), $appointment->fresh() ?? $appointment, $service)]);
    }

    private function free(Appointment $appointment, BookingService $service, CarbonImmutable $to): bool
    {
        $finder = $this->finder->forTeam()->ignoring($appointment)->askingOnce();

        return $finder->freeAt(self::workspace(), $service, $to, $finder->keeper($service, $appointment->staff_id)) !== false;
    }

    /** « Ese día quedan: 3:00 p. m., 4:00 p. m.»; si no queda ninguna, cuándo hay. */
    private function others(Appointment $appointment, BookingService $service, CarbonImmutable $to): string
    {
        $ws = self::workspace();
        $day = ChatSlots::labels($ws, $this->slots->find($ws, $service, $to->setTimezone(ChatSlots::timezone($ws))->toDateString(), moving: $appointment, max: self::OTHERS));
        if ($day !== []) {
            return ' '.__('Ese día quedan: :times.', ['times' => implode(', ', array_column($day, 'time'))]);
        }
        $next = ChatSlots::labels($ws, $this->slots->find($ws, $service, moving: $appointment, max: self::OTHERS));

        return $next === [] ? '' : ' '.__('Quedan: :times.', ['times' => implode(', ', array_map(fn (array $s): string => $s['day'].' '.$s['time'], $next))]);
    }

    private static function to(ActionCall $call): CarbonImmutable
    {
        return self::local(self::str($call, 'to')) ?? self::startsAt($call);
    }

    /** «2027-01-11T15:00» en la hora del negocio. */
    private static function local(string $value): ?CarbonImmutable
    {
        $at = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $value, ChatSlots::timezone(self::workspace()));

        return $at instanceof CarbonImmutable && $at->format('Y-m-d\TH:i') === $value ? $at->utc() : null;
    }
}
