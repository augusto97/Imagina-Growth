<?php

declare(strict_types=1);

namespace App\Domain\Messaging\OtherAssistant;

use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Escribe lo que se va sabiendo del otro asistente (0.87.0; lo lee `OtherAssistant`). Meta no avisa «se encendió otro» ni deja
 * preguntarlo: se sabe por lo que llega y por lo que rechaza.
 *
 * **Del chat.** Es de otro si llega un mensaje en espera, si el otro lo contestó, si Meta avisa que lo tomó o si rechaza el nuestro
 * (131070). Vuelve si llega un mensaje directo, si nos lo pasan o si se entregó uno nuestro. Un aviso atrasado no cambia lo que
 * se supo después.
 *
 * **Del número.** Solo cuentan los chats que estaban libres, porque a esos Meta los reparte en el momento: uno que se fue con
 * otro (`TAKEN`) o uno que llegó aquí (`DIRECT`). Un cliente que ya hablaba aquí sigue aquí aunque el número ya sea de otro, y al
 * revés. Se avisa una vez cuando empieza y una cuando vuelven a llegar.
 */
final class OtherAssistantSignals
{
    /** Un chat que no tenía otro asistente se fue con él. */
    public const TAKEN = 'taken';

    /** Un chat libre llegó aquí. */
    public const DIRECT = 'direct';

    /** La misma señal del número se vuelve a escribir, como mucho, cada tantos minutos. */
    private const EVERY_MINUTES = 5;

    /** Días sin repetir el aviso del mismo número: con un reparto a propósito, empezaría otra vez cada pocos días. */
    private const TELL_AGAIN_DAYS = 7;

    /** «No avisarme más» (`OtherAssistantController`) vale mientras siga pasando: si pasó este tiempo sin otro asistente, se avisa de nuevo. */
    private const QUIET_DAYS = 30;

    public function __construct(private readonly ConnectionAlerts $alerts, private readonly EndChatTask $tasks) {}

    /**
     * La persona escribió: en espera, el chat es de otro; directo, es de aquí. Se llama al guardar el mensaje, con
     * `last_inbound_at` todavía sin cambiar, y guarda quien llama. Devuelve lo que dice del número (`after`), o null.
     */
    public static function message(ChannelAccount $account, Conversation $chat, InboundMessage $in): ?string
    {
        if (! OtherAssistant::applies($account)) {
            return null;
        }
        if ($in->standby) {
            return self::take($chat, $in->at) ? self::TAKEN : null;
        }
        $last = $chat->last_inbound_at;
        $free = $last === null || $last->lessThanOrEqualTo($in->at->subHours(OtherAssistant::HOURS));
        if ($chat->other_assistant_at !== null) {
            if ($chat->other_assistant_at->greaterThan($in->at)) {
                return null; // llegó tarde: después se supo que otro lo tiene
            }
            self::free($chat, 'returned');
            $free = true;
        }

        return $free ? self::DIRECT : null;
    }

    /**
     * El chat es de otro desde `$at`. No guarda. Devuelve true si estaba libre: es la señal que cuenta para el número.
     */
    public static function take(Conversation $chat, CarbonInterface $at, ?string $role = null): bool
    {
        $known = $chat->other_assistant_at;
        if ($known === null && $chat->last_inbound_at !== null && $chat->last_inbound_at->greaterThan($at)) {
            return false; // llegó tarde: la persona ya volvió a escribir aquí
        }
        $wasFree = ! OtherAssistant::holds($chat, $at);
        if ($known === null) {
            self::record($chat, self::TAKEN, $role);
        }
        if ($known === null || $known->lessThan($at)) {
            $chat->forceFill(['other_assistant_at' => $at]);
        }

        return $wasFree;
    }

    /** El chat vuelve a ser de aquí. No guarda. */
    public static function free(Conversation $chat, string $state, ?string $role = null, ?CarbonInterface $at = null): void
    {
        $chat->forceFill(['other_assistant_at' => null]);
        self::record($chat, $state, $role, $at);
    }

    /**
     * Lo que sigue después de guardar el chat: si se lo llevó otro, termina la acción que corría en él; y el número, con su aviso.
     * Si algo falla se reporta y el mensaje sigue su camino.
     *
     * @param  bool  $visible  llegó algo en espera: esos chats se ven en la bandeja
     */
    public function after(ChannelAccount $account, ?Conversation $chat, ?string $signal, bool $visible = false): void
    {
        if ($signal === null && ! $visible) {
            return;
        }
        try {
            if ($signal === self::TAKEN && $chat !== null) {
                $this->tasks->inChat($chat, OtherAssistant::EVENT);
            }
            if (self::matters($account, $signal, $visible)) {
                $this->number($account, $signal, $visible);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Un mensaje nuestro no salió. Si Meta lo rechazó porque el chat lo tiene otra herramienta (131070), se anota; si no, nada. */
    public function rejected(Message $message, ?string $code): void
    {
        if ($code !== OtherAssistant::ERROR_CODE || $message->provider !== 'meta_cloud' || $message->channel_account_id === null) {
            return;
        }
        $account = ChannelAccount::query()->find($message->channel_account_id);
        if ($account === null) {
            return;
        }
        $chat = $message->conversation_id !== null ? Conversation::query()->find($message->conversation_id)
            : Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $message->contact_id)->first();
        $taken = true;
        if ($chat !== null) {
            $taken = self::take($chat, now());
            $chat->save();
            event(new InboxUpdated($chat->workspace_id, $chat->publicId(), OtherAssistant::EVENT, $chat->assignee_id));
        }
        $this->after($account, $chat, $taken ? self::TAKEN : null);
    }

    /** Se entregó un mensaje de servicio nuestro: solo puede mandarlo quien tiene el chat, así que volvió. */
    public function delivered(Message $message): void
    {
        if ($message->provider !== 'meta_cloud' || $message->conversation_id === null || $message->kind !== MessageKind::Service || $message->sent_at === null) {
            return;
        }
        $chat = Conversation::query()->whereKey($message->conversation_id)->where('other_assistant_at', '<', $message->sent_at)->first();
        if ($chat !== null) {
            self::free($chat, 'returned');
            $chat->save();
            event(new InboxUpdated($chat->workspace_id, $chat->publicId(), OtherAssistant::EVENT, $chat->assignee_id));
        }
    }

    private static function record(Conversation $chat, string $state, ?string $role = null, ?CarbonInterface $at = null): void
    {
        ConversationEvent::record($chat->workspace_id, $chat->id, OtherAssistant::EVENT, 'system',
            array_filter(['state' => $state, 'role' => $role, 'at' => $at?->getTimestamp()], fn ($v) => $v !== null));
    }

    /** ¿Esto cambia algo de lo que se sabe del número? En un día normal, casi nunca: sin candado ni escritura. */
    private static function matters(ChannelAccount $account, ?string $signal, bool $visible): bool
    {
        if (! OtherAssistant::applies($account)) {
            return false;
        }
        $level = OtherAssistant::level($account);
        $old = fn (string $key): bool => (OtherAssistant::date($account, $key)?->lessThan(now()->subMinutes(self::EVERY_MINUTES))) ?? true;

        return ($visible && $level !== null && ! OtherAssistant::flag($account, 'visible')) || match ($signal) {
            self::TAKEN => $level === null || $old('seen'),
            self::DIRECT => $level !== null && $old('direct'),
            default => false,
        };
    }

    private function number(ChannelAccount $account, ?string $signal, bool $visible): void
    {
        $tell = DB::transaction(function () use ($account, $signal, $visible): ?string {
            $fresh = ChannelAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            if ($fresh === null || ! $fresh->receives()) {
                return null;
            }
            $now = CarbonImmutable::now();
            $level = OtherAssistant::level($fresh);
            $told = OtherAssistant::date($fresh, 'told');
            $state = $fresh->other_assistant ?? [];
            $tell = null;
            if ($signal === self::TAKEN) {
                if ($level === null) {
                    if (OtherAssistant::date($fresh, 'seen')?->lessThan($now->subDays(self::QUIET_DAYS)) ?? false) {
                        unset($state['quiet']);
                    }
                    $state = ['since' => $now->toIso8601String(), 'visible' => false] + $state;
                    $tell = $told === null || $told->lessThan($now->subDays(self::TELL_AGAIN_DAYS)) ? ConnectionAlerts::OTHER_ASSISTANT : null;
                }
                $state['seen'] = $now->toIso8601String();
            } elseif ($signal === self::DIRECT && $level !== null) {
                $state['direct'] = $now->toIso8601String();
                // «Ya vuelven a llegar», una vez y solo si se había avisado lo contrario.
                $tell = $told !== null && ! isset($state['back']) ? ConnectionAlerts::OTHER_ASSISTANT_OK : null;
            }
            if ($visible && isset($state['since'])) {
                $state['visible'] = true;
            }
            if (($state['quiet'] ?? false) === true) {
                $tell = null; // el negocio lo sabe y pidió no avisar más
            }
            if ($tell === ConnectionAlerts::OTHER_ASSISTANT) {
                $state = array_diff_key(['told' => $now->toIso8601String()] + $state, ['back' => true]);
            } elseif ($tell !== null) {
                $state['back'] = $now->toIso8601String();
            }
            $fresh->forceFill(['other_assistant' => $state])->save();

            return $tell;
        }, 3);
        $account->refresh();
        if ($tell !== null) {
            $this->alerts->channelOtherAssistant($account, $tell);
        }
    }
}
