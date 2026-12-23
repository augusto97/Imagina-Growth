<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Contracts\BookingChatMessages;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * Los mensajes de una hora apartada en el chat donde se pidió (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.1 y
 * §13). Son de servicio y con textos fijos: la hora, el valor y el enlace salen del apartado, nunca de la IA. Pasan por el
 * despachador, así que con la ventana de 24 horas cerrada (o el número caído, o la persona bloqueada) no salen y responden
 * false: quien llama manda el correo.
 *
 * Repetir la llamada no repite el mensaje: cada uno lleva su clave. «Aparté tu hora» sí vuelve a salir si la hora cambió o
 * si pasaron `RESEND_MINUTES` (el equipo lo reenvía o la persona toca otra vez la misma hora).
 */
final class HoldChatMessages implements BookingChatMessages
{
    private const KEY = 'bkh:';

    /** Dentro de estos minutos, el mismo «Aparté tu hora» es una repetición (dos toques seguidos, un reintento). */
    private const RESEND_MINUTES = 2;

    public function __construct(private readonly AiServiceMessage $messages, private readonly ChatSlots $slots) {}

    public function held(Workspace $ws, BookingHold $hold, PaymentLink $link): bool
    {
        return $this->safely(function () use ($ws, $hold, $link): bool {
            $prefix = self::KEY.$hold->id.':held:';
            $start = CarbonImmutable::instance($hold->starts_at)->getTimestamp();
            $sent = Message::query()->where('workspace_id', $ws->id)->where('idempotency_key', 'like', $prefix.'%');
            $count = (clone $sent)->count();
            $last = $count > 0 ? $sent->orderByDesc('created_at')->orderByDesc('id')->first(['id', 'idempotency_key', 'created_at']) : null;
            $moved = $last !== null && ! str_starts_with((string) $last->idempotency_key, $prefix.$start.':');
            if ($last !== null && ! $moved && $last->created_at?->gt(now()->subMinutes(self::RESEND_MINUTES)) === true) {
                return true;
            }

            return $this->send($ws, $hold, $prefix.$start.':'.$count, self::heldText($ws, $hold, $link, $moved), answers: true);
        });
    }

    /** «Aparté tu hora…» con el valor, hasta cuándo pagar y el enlace. `$moved`: ya tenía una y la cambió. */
    public static function heldText(Workspace $ws, BookingHold $hold, PaymentLink $link, bool $moved = false): string
    {
        $vars = self::vars($ws, $hold) + ['until' => self::until($ws, CarbonImmutable::instance($hold->pay_until)), 'url' => (string) $link->url];

        $left = ($later = self::later($hold)) !== null ? "\n".$later : '';

        return $moved
            ? __('Listo, cambié tu hora al :when. El enlace de pago es el mismo: para confirmarla, paga :amount aquí :until: :url', $vars).$left
            : __('Aparté tu hora: :service, el :when. Para confirmarla, paga :amount aquí :until: :url', $vars).$left."\n".__('Cuando entre el pago te confirmo por aquí.');
    }

    public function reminder(Workspace $ws, BookingHold $hold, PaymentLink $link): bool
    {
        return $this->safely(function () use ($ws, $hold, $link): bool {
            $left = max(1, (int) ceil(now()->diffInSeconds($hold->pay_until) / 60));

            return $this->send($ws, $hold, self::key($hold, 'reminder'), trans_choice(
                '{1} Tu hora del :when se libera en 1 minuto. Si todavía la quieres, paga aquí: :url|[2,*] Tu hora del :when se libera en :count minutos. Si todavía la quieres, paga aquí: :url',
                $left, self::vars($ws, $hold) + ['url' => (string) $link->url]));
        });
    }

    public function extended(Workspace $ws, BookingHold $hold): bool
    {
        return $this->safely(fn (): bool => $this->send($ws, $hold, self::key($hold, 'extended'),
            __('Tu pago está en proceso. Te guardo la hora :until.', ['until' => self::until($ws, CarbonImmutable::instance($hold->pay_until), __('hasta'))])));
    }

    public function confirmed(Workspace $ws, BookingHold $hold, Appointment $appointment): bool
    {
        return $this->safely(function () use ($ws, $hold, $appointment): bool {
            $service = BookingService::query()->find($appointment->service_id);
            if ($service === null) {
                return false;
            }
            // Si ya le dijimos que entró el pago y que eligiera otra hora, no se le repite.
            $lead = $this->sent($ws, self::key($hold, 'unplaced'))
                ? __('¡Listo! Tu cita quedó confirmada:')
                : __('¡Recibimos tu pago de :amount! Tu cita quedó confirmada:', self::vars($ws, $hold));

            return $this->send($ws, $hold, self::key($hold, 'confirmed'), $lead.' '.ChatSlots::details($ws, $service, $appointment));
        });
    }

    public function expired(Workspace $ws, BookingHold $hold): bool
    {
        return $this->safely(function () use ($ws, $hold): bool {
            $interactive = WhatsAppInteractive::buttons(
                __('No alcanzó a entrar el pago y liberamos tu hora del :when. Si todavía la quieres, toca «Ver horarios».', self::vars($ws, $hold)),
                [['id' => ChatBookingIds::service($hold->service_id), 'title' => __('Ver horarios')]]);

            return $this->send($ws, $hold, self::key($hold, 'expired'), WhatsAppInteractive::asText($interactive), $interactive);
        });
    }

    public function unplaced(Workspace $ws, BookingHold $hold): bool
    {
        return $this->safely(function () use ($ws, $hold): bool {
            $text = __('¡Recibimos tu pago de :amount! Tu hora del :when se ocupó mientras llegaba. No tienes que pagar otra vez: elige otra aquí.', self::vars($ws, $hold));
            $left = ($later = self::later($hold)) !== null ? ' '.$later : '';
            $service = BookingService::query()->find($hold->service_id);
            $offer = $service !== null ? $this->slots->offer($ws, $service, new BookingDecision(allowed: true), paid: $hold) : null;
            if ($offer === null) {
                return $this->send($ws, $hold, self::key($hold, 'unplaced'), $text.' '.BookingSettings::manageUrl($ws, (string) $hold->manage_token).$left);
            }
            $interactive = WhatsAppInteractive::withBody($offer['interactive'], $text.$left);

            return $this->send($ws, $hold, self::key($hold, 'unplaced'), WhatsAppInteractive::asText($interactive), $interactive);
        });
    }

    /**
     * @param  array<string, mixed>|null  $interactive
     * @param  bool  $answers  responde lo que acaba de pedir; los demás salen solos y, si el chat esperaba respuesta, la sigue esperando
     */
    private function send(Workspace $ws, BookingHold $hold, string $key, string $text, ?array $interactive = null, bool $answers = false): bool
    {
        $conversation = $hold->conversation_id !== null ? Conversation::query()->find($hold->conversation_id) : null;
        if ($conversation === null || $conversation->contact_id !== $hold->contact_id) {
            return false;
        }

        if ($this->sent($ws, $key)) {
            return true;
        }
        $waiting = $conversation->awaiting_since;
        $sent = $this->messages->send($conversation, $text, $key, $interactive) !== null;
        if ($sent && ! $answers && $waiting !== null) {
            $conversation->forceFill(['awaiting_since' => $waiting])->save();
        }

        return $sent;
    }

    private function sent(Workspace $ws, string $key): bool
    {
        return Message::query()->where('workspace_id', $ws->id)->where('idempotency_key', $key)->exists();
    }

    private static function key(BookingHold $hold, string $what): string
    {
        return self::KEY.$hold->id.':'.$what;
    }

    /** @return array{service: string, when: string, amount: string} */
    private static function vars(Workspace $ws, BookingHold $hold): array
    {
        return [
            'service' => (string) BookingService::query()->whereKey($hold->service_id)->value('name'),
            'when' => ChatSlots::when($ws, CarbonImmutable::instance($hold->starts_at)),
            'amount' => ChatSlots::money($hold->price, $hold->currency),
        ];
    }

    /** Con un anticipo (0.82.0), lo que queda para después; null si el enlace cobra todo. */
    private static function later(BookingHold $hold): ?string
    {
        return (float) $hold->balance() > 0 ? (string) __('Los :left que faltan los pagas después.', ['left' => ChatSlots::money($hold->balance(), $hold->currency)]) : null;
    }

    /** «antes de las 10:45 am»; si ya es otro día, «antes del viernes 8 de enero a las 10:45 am». */
    private static function until(Workspace $ws, CarbonImmutable $at, ?string $word = null): string
    {
        $local = $at->setTimezone(ChatSlots::timezone($ws));
        $word ??= __('antes de');
        if (! $local->isSameDay(CarbonImmutable::now($local->getTimezone()))) {
            return str_replace([' de el ', ' a el '], [' del ', ' al '], $word.' el '.ChatSlots::when($ws, $at));
        }

        return $word.' '.($local->format('g') === '1' ? 'la' : 'las').' '.$local->format('g:i a');
    }

    /** @param Closure(): bool $send */
    private function safely(Closure $send): bool
    {
        try {
            return $send();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
