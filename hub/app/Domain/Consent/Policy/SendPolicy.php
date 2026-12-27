<?php

declare(strict_types=1);

namespace App\Domain\Consent\Policy;

use App\Domain\Cases\Support\CaseMark;
use App\Domain\Cases\Watches\CaseDueSoon;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailReply;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Push\Models\ShopperPushSubscription;
use App\Domain\Messaging\Push\PushCaps;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Support\ChatBlock;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Messaging\Support\MetaMarketingLimit;
use App\Domain\Messaging\Support\SocialIdentity;
use App\Domain\Messaging\Support\WhatsAppUserId;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Motor de política de envío (cumplimiento.md §4.2, hub/CLAUDE.md §8). Decide
 * Allow, Defer(until) o Deny antes de cada mensaje, en este orden:
 *
 * 0. Negocio cerrado: nada sale. Las pruebas (`isTest`) salen sin más revisión.
 * 0b. Avisos del navegador (0.57.0, cumplimiento.md §10.8): un paso propio que decide todo el canal `push` (`push()`):
 *    la suscripción de `to` activa y del espacio de trabajo (si no, `push_not_subscribed`), el contacto si lo hay (vivo,
 *    sin una baja de `push` posterior al permiso y con relación de cliente), el horario legal del país del contacto o del
 *    negocio y los topes propios por suscripción (`PushCaps`). No gasta el cupo de marketing de los demás canales.
 * 1. Cuenta del canal: activa; la conexión no oficial (Zender, Imagina Whats) nunca envía
 *    marketing; con la calidad de WhatsApp en rojo no sale marketing y en amarillo
 *    se frenan las campañas.
 * 2. Contacto: tiene la dirección del canal; no está suprimido (rebote, queja,
 *    bloqueo: nada sale; baja o registro de exclusión: no sale marketing).
 * 3. Marketing: consentimiento `granted` del canal.
 * 4. WhatsApp de servicio: solo dentro de la ventana de 24 h de la conversación (la API oficial; el no oficial no la tiene), y
 *    si el chat lo tiene otro asistente en Meta (0.87.0, `OtherAssistant`) solo lo intenta una persona (deny `other_assistant`).
 *    Messenger e Instagram (Fase 5): nunca marketing; todo mensaje dentro de la
 *    ventana de 24 h, y una persona hasta 7 días con HUMAN_AGENT (Instagram desde la 0.69.9).
 * 4c. Marketing y los casos (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.6, `CaseMark`): con una queja, un reclamo, una devolución o una
 *    garantía sin resolver no sale (deny `open_case`; nunca se aplaza). Lo de su pedido, su cita, un cobro pendiente y la novedad de su caso
 *    sigue, y también la automatización que empieza porque se abrió o cambió un caso, o porque le falta poco para vencerse (0.93.0). Va también justo antes del proveedor (`recheck`), en los avisos del navegador y en las llamadas para vender. Se apaga en los
 *    ajustes de los casos (`cases.quiet`).
 * 5. Marketing: ventana legal del país del contacto (LegalWindow) → se aplaza.
 * 5b. Marketing por WhatsApp: si Meta no le entregó uno hace poco por su tope por persona (131049,
 *    `MetaMarketingLimit`), se aplaza hasta que pase la espera.
 * 5c. Marketing y los chats (0.47.0, `ChatGuard`): con una queja en un chat de los últimos 7 días no sale (deny
 *    `open_complaint`); con un chat abierto en el que escribió en las últimas 12 horas, espera a que pase (defer
 *    `active_chat`). Se apagan en «Reglas de envío» (`frequency.skip_complaints` y `frequency.pause_active_chat`).
 * 6. Marketing: frecuencia (por día sumando canales, por semana, un canal por
 *    semana opcional y la preferencia del contacto) → se aplaza.
 *
 * Los contadores de frecuencia viven en Redis por contacto y se reservan de forma
 * atómica (`checkAndReserve`), así dos envíos simultáneos no pasan los dos.
 *
 * El cupo es del día (de la persona) en que el mensaje **sale** (0.84.0): se aparta al prepararlo y, si sale otro día, el
 * job de envío lo muda a ese día justo antes del proveedor (`onDeparture`) o lo hace esperar si ese día ya recibió otra.
 */
final class SendPolicy
{
    private const HARD_SUPPRESSIONS = Suppression::HARD;

    /**
     * Revisa los contadores de frecuencia y, si `reserve` = 1, los incrementa en
     * la misma operación. Devuelve ok, day, week, channel o pref.
     */
    private const FREQUENCY_SCRIPT = <<<'LUA'
        local perDay = tonumber(ARGV[1])
        local perWeek = tonumber(ARGV[2])
        local d = tonumber(redis.call('GET', KEYS[1]) or '0')
        if d >= perDay then return 'day' end
        local w = tonumber(redis.call('GET', KEYS[2]) or '0')
        if w >= perWeek then return 'week' end
        if ARGV[3] == '1' then
          local chans = redis.call('SMEMBERS', KEYS[3])
          for _, c in ipairs(chans) do
            if c ~= ARGV[4] then return 'channel' end
          end
        end
        local perMonth = tonumber(ARGV[5])
        if perMonth > 0 then
          local m = tonumber(redis.call('GET', KEYS[4]) or '0')
          if m >= perMonth then return 'pref' end
        end
        if ARGV[6] == '1' then
          redis.call('INCR', KEYS[1]) redis.call('EXPIRE', KEYS[1], 691200)
          redis.call('INCR', KEYS[2]) redis.call('EXPIRE', KEYS[2], 1296000)
          redis.call('SADD', KEYS[3], ARGV[4]) redis.call('EXPIRE', KEYS[3], 1296000)
          redis.call('INCR', KEYS[4]) redis.call('EXPIRE', KEYS[4], 3456000)
        end
        return 'ok'
        LUA;

    /**
     * Muda el cupo de un mensaje al día en que sale (0.84.0). Solo mira y cuenta lo que cambia: si sigue en la misma semana o
     * el mismo mes, ahí ya estaba contado. KEYS: día de antes y de ahora, semana de antes y de ahora, canales de la semana de
     * ahora, mes de antes y de ahora. ARGV, como arriba. Devuelve ok, day, week, channel o pref.
     */
    private const MOVE_SCRIPT = <<<'LUA'
        local function count(key) return tonumber(redis.call('GET', key) or '0') end
        local week = KEYS[3] ~= KEYS[4]
        local month = KEYS[6] ~= KEYS[7]
        if count(KEYS[2]) >= tonumber(ARGV[1]) then return 'day' end
        if week and count(KEYS[4]) >= tonumber(ARGV[2]) then return 'week' end
        if week and ARGV[3] == '1' then
          for _, c in ipairs(redis.call('SMEMBERS', KEYS[5])) do
            if c ~= ARGV[4] then return 'channel' end
          end
        end
        local perMonth = tonumber(ARGV[5])
        if month and perMonth > 0 and count(KEYS[7]) >= perMonth then return 'pref' end
        local function move(from, to, ttl)
          if count(from) > 0 then redis.call('DECR', from) end
          redis.call('INCR', to) redis.call('EXPIRE', to, ttl)
        end
        move(KEYS[1], KEYS[2], 691200)
        if week then
          move(KEYS[3], KEYS[4], 1296000)
          redis.call('SADD', KEYS[5], ARGV[4]) redis.call('EXPIRE', KEYS[5], 1296000)
        end
        if month then move(KEYS[6], KEYS[7], 3456000) end
        return 'ok'
        LUA;

    /** Revisión sin reservar (vista previa, revisión de cumplimiento de una campaña). */
    public function check(PolicyRequest $request): PolicyDecision
    {
        return $this->evaluate($request, false);
    }

    /** Revisión que, si permite el envío, reserva el cupo de frecuencia. La usa MessageDispatcher. */
    public function checkAndReserve(PolicyRequest $request): PolicyDecision
    {
        return $this->evaluate($request, true);
    }

    /**
     * Un seguimiento del agente por un WhatsApp **no oficial** pasadas las 24 horas de lo último que escribió el cliente
     * (0.73.0, `FollowUpRoute`): sale por el mismo chat que la persona abrió, pero ya no es la respuesta a lo que
     * preguntó. Cumple las reglas del marketing (permiso del canal, sin baja, solo clientes, horario legal, chat en curso y
     * frecuencia) menos el bloqueo de marketing del número no oficial, que es para campañas y flujos: aquí se le escribe
     * a una persona que ya escribió, uno a uno. Un canal con ventana de Meta no pasa por aquí.
     */
    public function followUp(PolicyRequest $request, bool $reserve = false): PolicyDecision
    {
        return $this->evaluate($request->as(MessageKind::Marketing), $reserve, ownChat: true);
    }

    /**
     * «Recordar» un cobro pendiente por el chat de la persona (0.81.0, cumplimiento.md §4.1). Tiene que poder salir como
     * mensaje del chat (ventana, número y bloqueos) y, además, un recordatorio de pago nunca va a quien se dio de baja ni
     * fuera del horario legal, aunque acabe de escribir. Si hace más de 24 horas que no escribe (`$answering` falso) ya no es
     * parte de la conversación y cumple todas las reglas del marketing, como un seguimiento.
     *
     * También lo que manda una automatización que cobra (0.93.0, `Flows\Support\MoneyReminder`): va con una plantilla de aviso o por el
     * chat abierto, así que siempre con `$answering`.
     */
    public function reminder(PolicyRequest $request, bool $answering, bool $reserve = false): PolicyDecision
    {
        $chat = $this->check($request);
        if (! $chat->allowed()) {
            return $chat;
        }
        if (! $answering) {
            // Cumple lo mismo que un seguimiento, menos la espera de quien reclama (0.91.0): un cobro pendiente no es una promoción.
            return $this->evaluate($request->as(MessageKind::Marketing), $reserve, ownChat: true, sells: false);
        }
        $blocked = $this->recheckReminder($request);
        if ($blocked !== null) {
            return PolicyDecision::deny($blocked);
        }

        return $this->windowAllows($request->as(MessageKind::Marketing));
    }

    /** ¿Se dio de baja? Un recordatorio de pago no le llega, aunque salga como un aviso y no pida permiso. Devuelve el motivo, o null. */
    public function recheckReminder(PolicyRequest $request): ?string
    {
        $blocked = $this->recheck($request->as(MessageKind::Marketing));

        return in_array($blocked, [PolicyDecision::UNSUBSCRIBED, PolicyDecision::SUPPRESSED, PolicyDecision::EXCLUDED_REGISTRY], true) ? $blocked : null;
    }

    /**
     * El mensaje ya va a salir y su cupo se apartó en `$reservedAt` (0.84.0): si hoy es otro día para la persona, el cupo pasa
     * a hoy. Lo que se preparó el martes y sale el miércoles —por la noche, el tope de un dominio nuevo o del número, o una
     * campaña en pausa que se reanudó— cuenta el miércoles, y ese día no le llega otra promoción.
     *
     * null: no hay nada que mudar (sale el mismo día, no es comercial o es una prueba). `allow`: el cupo ya está en hoy; quien
     * llama guarda la fecha (`Message::quota_at`) para devolverlo bien. `defer`: hoy, o esa semana, ya recibió lo suyo; el
     * cupo se queda donde estaba y el mensaje espera hasta `until`, no se pierde.
     */
    public function onDeparture(PolicyRequest $request, CarbonImmutable $reservedAt): ?PolicyDecision
    {
        if ($request->isTest) {
            return null;
        }
        [$from, $to] = [$this->localTime($request, $reservedAt), $this->localTime($request, $request->at())];
        if ($from->toDateString() === $to->toDateString()) {
            return null;
        }
        if ($request->channel === Channel::Push) {
            $sub = ShopperPush::find($request->workspace->id, $request->to);

            return $sub === null ? null : $this->frequencyDecision($request, PushCaps::move($request->workspace->id, $sub->id, $from, $to), 'normal');
        }
        if ($request->contact === null || ! $request->kind->isCommercial()) {
            return null;
        }
        $limits = $this->frequencyLimits($request);
        $old = $this->frequencyKeys($request, $reservedAt);
        $new = $this->frequencyKeys($request, $request->at());
        $result = (string) Redis::connection()->eval(
            self::MOVE_SCRIPT, 7,
            $old['day'], $new['day'], $old['week'], $new['week'], $new['channels'], $old['month'], $new['month'],
            $limits['day'], $limits['week'], $limits['one_channel'] ? '1' : '0', $request->channel->value, $limits['month'],
        );

        return $this->frequencyDecision($request, $result, $limits['preference']);
    }

    /**
     * Devuelve el cupo de frecuencia reservado si el envío no llegó al proveedor (por ejemplo, la plantilla falló).
     * `reservedAt` es el momento al que está cargado: el de la reserva o, si salió otro día, ese (`Message::quotaAt`).
     */
    public function release(PolicyRequest $request, CarbonImmutable $reservedAt): void
    {
        // El aviso del navegador (0.57.0) devuelve su cupo propio, el de la suscripción.
        if ($request->channel === Channel::Push) {
            $sub = $request->isTest ? null : ShopperPush::find($request->workspace->id, $request->to);
            if ($sub !== null) {
                PushCaps::release($request->workspace->id, $sub->id, $this->localTime($request, $reservedAt));
            }

            return;
        }
        if ($request->contact === null || ! $request->kind->isCommercial()) {
            return;
        }
        $keys = $this->frequencyKeys($request, $reservedAt);
        $redis = Redis::connection();
        foreach ([$keys['day'], $keys['week'], $keys['month']] as $key) {
            if ((int) $redis->get($key) > 0) {
                $redis->decr($key);
            }
        }
    }

    /**
     * Solo la ventana legal: el job de envío la vuelve a mirar justo antes de
     * llamar al proveedor (una cola lenta no puede sacar un mensaje a las 19:01).
     */
    public function windowAllows(PolicyRequest $request, ?CarbonImmutable $at = null): PolicyDecision
    {
        // Un aviso del navegador es marketing aunque venga clasificado como utilidad (0.57.0): siempre con horario.
        if ($request->isTest || (! $request->kind->isCommercial() && $request->channel !== Channel::Push)) {
            return PolicyDecision::allow();
        }
        [$country, $tz] = $this->locale($request);
        $at = ($at ?? $request->at())->utc();
        $closed = LegalWindow::closedReason($country, $at, $tz);

        return $closed === null ? PolicyDecision::allow() : PolicyDecision::defer(LegalWindow::nextOpen($country, $at, $tz), $closed);
    }

    /**
     * ¿Todavía se le puede escribir? (0.75.0) El job de envío lo pregunta justo antes del proveedor para lo comercial que
     * esperaba en la fila o aplazado: permiso, bajas, supresiones y registros de exclusión pueden haber cambiado desde que se
     * preparó. No mira la frecuencia (el cupo ya se apartó) ni el horario (`windowAllows`). Devuelve el motivo para no
     * enviarlo, o null. Los mensajes de servicio y las pruebas no cambian.
     */
    public function recheck(PolicyRequest $request): ?string
    {
        if ($request->isTest || (! $request->kind->isCommercial() && $request->channel !== Channel::Push)) {
            return null;
        }
        if (WorkspaceClosure::isClosed($request->workspace)) {
            return PolicyDecision::WORKSPACE_CLOSED;
        }
        $account = $request->account;
        if ($account === null || $request->hasExplicitRecipient && $request->channel !== Channel::Push) {
            return null; // sin cuenta lo cierra el job; un aviso al equipo no tiene contacto que revisar
        }
        if ($request->channel === Channel::Push) {
            return $this->pushBlock($request, ShopperPush::find($request->workspace->id, $request->to), $account);
        }
        $blocked = $this->contactBlock($request, $account);
        // Tenía permiso cuando se preparó: si lo retiró, se dio de baja.
        if ($blocked === PolicyDecision::NO_CONSENT && $request->contact !== null && ContactConsent::query()->where('contact_id', $request->contact->id)
            ->where('channel', $request->channel->value)->where('purpose', 'marketing')->where('status', 'revoked')->exists()) {
            return PolicyDecision::UNSUBSCRIBED;
        }

        // Abrió un caso mientras el mensaje esperaba (0.91.0).
        return $blocked ?? ($this->claiming($request) ? PolicyDecision::OPEN_CASE : null);
    }

    /**
     * Una llamada de WhatsApp que hace el negocio (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2, cumplimiento.md §4).
     * Se llama solo con permiso para llamar (`CallPermissions`), que hace las veces del consentimiento del canal; aquí van
     * las demás reglas:
     *
     * - Las dos: negocio abierto, número oficial activo, el teléfono del contacto sin supresión dura (rebote, queja,
     *   bloqueo o manual) y **siempre** la ventana legal del país del contacto (horario, domingos y festivos), también
     *   la de servicio: una llamada interrumpe más que un mensaje.
     * - La comercial (`kind` de marketing: llamar para vender): sin baja ni registro de exclusión, que no sea familia,
     *   equipo o proveedor, y el límite de frecuencia de marketing (`reserve` lo aparta, como un mensaje).
     * - La de servicio (devolver la llamada de quien acaba de llamar) no cuenta como marketing.
     *
     * La IA nunca llama: esto solo lo usa `PlaceCall`, desde la bandeja.
     */
    public function call(PolicyRequest $request, bool $reserve = false): PolicyDecision
    {
        if (WorkspaceClosure::isClosed($request->workspace)) {
            return PolicyDecision::deny(PolicyDecision::WORKSPACE_CLOSED);
        }
        $commercial = $request->kind->isCommercial();
        $account = $request->account;
        if ($account === null || ! $account->isActive() || $account->provider !== 'meta_cloud') {
            return PolicyDecision::deny(PolicyDecision::CHANNEL_UNAVAILABLE);
        }
        $contact = $request->contact;
        if ($contact === null || $contact->phone_bidx === null || $contact->phone_bidx === '') {
            return PolicyDecision::deny(PolicyDecision::NO_ADDRESS);
        }
        if (ChatBlock::of($account->workspace_id, $account->id, $contact->id) !== null) {
            return PolicyDecision::deny(PolicyDecision::CONTACT_BLOCKED);
        }
        $suppressions = DB::table('suppressions')->where('workspace_id', $request->workspace->id)
            ->where('channel', Channel::WhatsApp->value)->where('value_bidx', $contact->phone_bidx)->pluck('reason')->all();
        if (array_intersect($suppressions, self::HARD_SUPPRESSIONS) !== []) {
            return PolicyDecision::deny(PolicyDecision::SUPPRESSED);
        }
        if ($commercial) {
            if (strtoupper((string) $account->quality_rating) === 'RED') {
                return PolicyDecision::deny(PolicyDecision::QUALITY_LOW);
            }
            if (in_array('unsubscribe', $suppressions, true)) {
                return PolicyDecision::deny(PolicyDecision::UNSUBSCRIBED);
            }
            if (in_array(Suppression::ERASED, $suppressions, true)) {
                return PolicyDecision::deny(PolicyDecision::SUPPRESSED);
            }
            if (array_intersect($suppressions, ['rne', 'repep']) !== []) {
                return PolicyDecision::deny(PolicyDecision::EXCLUDED_REGISTRY);
            }
            if (! ContactRelationship::contactAllowsMarketing($contact)) {
                return PolicyDecision::deny(PolicyDecision::NOT_CUSTOMER);
            }
            if ($this->claiming($request)) {
                return PolicyDecision::deny(PolicyDecision::OPEN_CASE);
            }
        }
        [$country, $tz] = $this->locale($request);
        $at = $request->at();
        $closed = LegalWindow::closedReason($country, $at, $tz);
        if ($closed !== null) {
            return PolicyDecision::defer(LegalWindow::nextOpen($country, $at, $tz), $closed);
        }

        return $commercial ? $this->frequency($request, $reserve) : PolicyDecision::allow();
    }

    /** ¿La calidad de ese número en Meta frena el marketing? En rojo, todo; en amarillo, las campañas. */
    public static function lowQuality(ChannelAccount $account, ?string $sourceType): bool
    {
        $quality = strtoupper((string) $account->quality_rating);

        return $quality === 'RED' || ($quality === 'YELLOW' && $sourceType === 'campaign');
    }

    /** `$sells` falso: cumple las reglas del marketing, pero no es una promoción (recordar un cobro). */
    private function evaluate(PolicyRequest $request, bool $reserve, bool $ownChat = false, bool $sells = true): PolicyDecision
    {
        if (WorkspaceClosure::isClosed($request->workspace)) {
            return PolicyDecision::deny(PolicyDecision::WORKSPACE_CLOSED);
        }
        if ($request->isTest) {
            return PolicyDecision::allow();
        }

        // 0b. Avisos del navegador (0.57.0): su propio consentimiento, horario y topes.
        if ($request->channel === Channel::Push) {
            return $this->push($request, $reserve);
        }
        $commercial = $request->kind->isCommercial();

        // 1. Cuenta del canal. Una que Meta está reconectando recibe los envíos y los guarda para cuando vuelva (0.75.0).
        $account = $request->account ?? ChannelAccount::defaultFor($request->channel);
        if ($account === null || ! $account->acceptsSends()) {
            return PolicyDecision::deny(PolicyDecision::CHANNEL_UNAVAILABLE);
        }
        if ($commercial && $account->isUnofficial() && ! $ownChat) {
            return PolicyDecision::deny(PolicyDecision::UNOFFICIAL_MARKETING);
        }
        if ($commercial && $request->channel->isSocial()) {
            return PolicyDecision::deny(PolicyDecision::CHANNEL_NO_MARKETING);
        }
        if ($commercial && $request->channel === Channel::WhatsApp) {
            if (self::lowQuality($account, $request->sourceType)) {
                return PolicyDecision::deny(PolicyDecision::QUALITY_LOW);
            }
        }

        // 1a. Una dirección que recibe correos (0.96.0, docs/diseno/correo-que-entra.md §4): solo se le responde a quien ya escribió. No envía ella,
        // sino el correo del negocio: el despachador revisa después esa cuenta y la dirección de la persona (`MailReply`).
        if ($account->isMailbox()) {
            if ($commercial || $request->contact === null) {
                return PolicyDecision::deny(PolicyDecision::EMAIL_CHAT_SERVICE_ONLY);
            }
            $box = Mailboxes::of($account);
            $open = DB::table('conversations')->where('workspace_id', $request->workspace->id)
                ->where('contact_id', $request->contact->id)->where('channel_account_id', $account->id)->exists();

            return match (true) {
                ! $open => PolicyDecision::deny(PolicyDecision::NO_ADDRESS),
                ChatBlock::of($account->workspace_id, $account->id, $request->contact->id) !== null => PolicyDecision::deny(PolicyDecision::CONTACT_BLOCKED),
                $box === null || MailReply::sender($request->workspace, $box) === null => PolicyDecision::deny(PolicyDecision::EMAIL_NO_SENDER),
                default => PolicyDecision::allow(),
            };
        }

        // 1b. Chat de la web (0.21.0, docs/diseno/chat-web.md §3.3): solo servicio desde la bandeja o el agente, a una
        // conversación que el visitante abrió. Ni campañas, ni flujos, ni avisos; sin ventana ni lista de supresión propia.
        if ($request->channel === Channel::Web) {
            if ($commercial || $request->sourceType !== 'inbox' || $request->contact === null) {
                return PolicyDecision::deny(PolicyDecision::WEB_CHAT_SERVICE_ONLY);
            }
            $open = DB::table('conversations')->where('workspace_id', $request->workspace->id)
                ->where('contact_id', $request->contact->id)->where('channel_account_id', $account->id)->exists();

            return match (true) {
                ! $open => PolicyDecision::deny(PolicyDecision::NO_ADDRESS),
                ChatBlock::of($account->workspace_id, $account->id, $request->contact->id) !== null => PolicyDecision::deny(PolicyDecision::CONTACT_BLOCKED),
                default => PolicyDecision::allow(),
            };
        }

        // Avisos al equipo y destinos explícitos: sin contacto que revisar.
        if ($request->hasExplicitRecipient) {
            return $commercial ? $this->windowAllows($request) : PolicyDecision::allow();
        }

        // 2, 2b y 3. El contacto: dirección, supresión, bajas, registros de exclusión, relación y permiso.
        $contact = $request->contact;
        $blocked = $this->contactBlock($request, $account);
        if ($blocked !== null || $contact === null) {
            return PolicyDecision::deny($blocked ?? PolicyDecision::NO_ADDRESS);
        }

        // 4. Mensaje libre de WhatsApp: solo con la ventana de 24 h abierta. Es una regla de la API oficial de Meta:
        // un WhatsApp no oficial (WhatsApp Web: Imagina Whats, Zender) no la tiene (ChannelCapabilities), y sus
        // límites son los topes fijos y el bloqueo de marketing de arriba.
        if ($request->channel === Channel::WhatsApp && $request->kind->value === 'service' && ! $account->isUnofficial()) {
            $chats = DB::table('conversations')->where('workspace_id', $request->workspace->id)
                ->where('contact_id', $contact->id)->where('channel_account_id', $account->id)
                ->where('window_expires_at', '>', $request->at())->get(['other_assistant_at', 'last_inbound_at']);
            if ($chats->isEmpty()) {
                return PolicyDecision::deny(PolicyDecision::OUTSIDE_24H_WINDOW);
            }
            // El chat lo tiene otro asistente en Meta (0.87.0): ni la IA ni una automatización le contestan encima. Una persona del
            // equipo sí puede intentarlo: si Meta no lo deja salir, el chat le dice por qué.
            if (! $request->humanAgent && $chats->contains(fn (object $c): bool => OtherAssistant::held(self::date($c->other_assistant_at), self::date($c->last_inbound_at), $request->at()))) {
                return PolicyDecision::deny(PolicyDecision::OTHER_ASSISTANT);
            }
        }

        // 4b. Messenger e Instagram: todo mensaje va dentro de la ventana; una persona de la bandeja puede responder hasta
        // 7 días con HUMAN_AGENT (Instagram desde la 0.69.9).
        if ($request->channel->isSocial()) {
            $state = ConversationWindow::forContact($request->workspace->id, $contact->id, $account, $request->at());
            if ($state === ConversationWindow::HUMAN_AGENT && ! ($request->humanAgent && $request->kind->value === 'service')) {
                return PolicyDecision::deny(PolicyDecision::OUTSIDE_24H_WINDOW);
            }
            if ($state === ConversationWindow::CLOSED) {
                return PolicyDecision::deny(ConversationWindow::allowsHumanAgent($request->channel) && $request->humanAgent
                    ? PolicyDecision::OUTSIDE_HUMAN_AGENT_WINDOW : PolicyDecision::OUTSIDE_24H_WINDOW);
            }
        }

        if (! $commercial) {
            return PolicyDecision::allow();
        }

        // 4c. Está reclamando (0.91.0): antes que el horario, para que no quede esperando.
        if ($sells && $this->claiming($request)) {
            return PolicyDecision::deny(PolicyDecision::OPEN_CASE);
        }

        // 5. Ventana legal.
        $window = $this->windowAllows($request);
        if (! $window->allowed()) {
            return $window;
        }

        // 5b. Tope de Meta por persona (131049, 0.45.0): el próximo marketing por WhatsApp espera.
        if ($request->channel === Channel::WhatsApp && ($held = MetaMarketingLimit::until($request->workspace->id, $contact->id)) !== null) {
            return PolicyDecision::defer($held, PolicyDecision::META_MARKETING_LIMIT);
        }

        // 5c. Una queja reciente o un chat en curso (0.47.0).
        $chat = ChatGuard::check($request->workspace, $contact->id, $request->at());
        if ($chat !== null) {
            return $chat;
        }

        // 6. Frecuencia.
        return $this->frequency($request, $reserve);
    }

    /**
     * Lo que impide escribirle a esta persona, sin mirar horario ni frecuencia (pasos 2, 2b y 3), o null: sin dirección,
     * suprimida, dada de baja, en un registro de exclusión, no es cliente o sin permiso de marketing del canal.
     */
    private function contactBlock(PolicyRequest $request, ChannelAccount $account): ?string
    {
        $commercial = $request->kind->isCommercial();
        // 2. Contacto: dirección y supresión.
        $contact = $request->contact;
        $bidx = $contact === null ? null : match (true) {
            // A quien escribió un correo se le responde a esa dirección, que puede no ser la de su ficha (0.96.0).
            $request->channel === Channel::Email => $request->to !== null ? BlindIndex::email($request->workspace->id, $request->to) : $contact->email_bidx,
            $request->channel->isSocial() => self::socialBidx($request, $contact, $account),
            // Sin teléfono, el BSUID de quien escribió con nombre de usuario (0.69.9), solo por un número oficial.
            $request->channel === Channel::WhatsApp && $account->provider === 'meta_cloud' => WhatsAppUserId::addressBidx($request->workspace->id, $contact),
            default => $contact->phone_bidx,
        };
        if ($contact === null || $bidx === null || $bidx === '') {
            return PolicyDecision::NO_ADDRESS;
        }
        // El equipo la bloqueó en esta cuenta (0.80.0): por ahí no le sale nada, ni un aviso de su pedido. Solo se bloquea en
        // las cuentas con chats; el correo de la plataforma ni siquiera es una cuenta guardada.
        if ($account->holdsChats() && ChatBlock::of($account->workspace_id, $account->id, $contact->id) !== null) {
            return PolicyDecision::CONTACT_BLOCKED;
        }
        $suppressions = DB::table('suppressions')->where('workspace_id', $request->workspace->id)
            ->where('channel', $request->channel->value)->where('value_bidx', $bidx)->pluck('created_at', 'reason');
        $since = $suppressions->get('bounce');
        $suppressions = $suppressions->keys()->all();
        // Un correo suyo volvió hace tiempo y hoy escribió desde esa dirección, con la firma de su dominio: existe, y se le responde (0.96.0). Lo
        // que la persona pidió, o si lo marcó como spam, no cambia.
        if (! $commercial && $request->channel === Channel::Email && $request->to !== null && is_string($since) && InboundEmail::wroteSince($request->workspace->id, (string) $bidx, $since)) {
            $suppressions = array_values(array_diff($suppressions, ['bounce']));
        }
        if (array_intersect($suppressions, self::HARD_SUPPRESSIONS) !== []) {
            return PolicyDecision::SUPPRESSED;
        }
        if ($commercial && in_array('unsubscribe', $suppressions, true)) {
            return PolicyDecision::UNSUBSCRIBED;
        }
        if ($commercial && in_array(Suppression::ERASED, $suppressions, true)) {
            return PolicyDecision::SUPPRESSED; // pidió borrar sus datos (0.78.0): si vuelve, se le responde, pero sin marketing
        }
        if ($commercial && array_intersect($suppressions, ['rne', 'repep']) !== []) {
            return PolicyDecision::EXCLUDED_REGISTRY;
        }

        // 2b. Familia, amigos, equipo o proveedores (lote 0.4.2) y los tipos propios sin marketing (0.11.0): ni campañas
        // ni flujos de marketing; lo transaccional (la confirmación de una cita que agendaron) sí.
        if ($commercial && ! ContactRelationship::contactAllowsMarketing($contact)) {
            return PolicyDecision::NOT_CUSTOMER;
        }

        // 3. Consentimiento de marketing del canal.
        return $commercial && ! $this->hasMarketingConsent($contact, $request->channel) ? PolicyDecision::NO_CONSENT : null;
    }

    /**
     * 0b. El canal de los avisos del navegador (0.57.0, cumplimiento.md §10.8). Solo marketing o utilidad (no hay
     * conversación que responder). El permiso es la suscripción: activa, del espacio de trabajo y de la cuenta del sitio
     * de `to`; con contacto, además, que siga vivo (sin borrar ni fusionar), que no haya revocado `push` después de
     * aceptar y que sea un cliente (`ContactRelationship`). Después, el horario legal y festivos (del contacto o del
     * negocio) y los topes por suscripción: pasado el del día espera al día siguiente y el de la semana, a la otra.
     */
    private function push(PolicyRequest $request, bool $reserve): PolicyDecision
    {
        if (! in_array($request->kind->value, ['marketing', 'utility'], true)) {
            return PolicyDecision::deny(PolicyDecision::CHANNEL_UNAVAILABLE);
        }
        $account = $request->account;
        if ($account === null || ! $account->isActive() || $account->channel !== Channel::Push) {
            return PolicyDecision::deny(PolicyDecision::CHANNEL_UNAVAILABLE);
        }
        $sub = ShopperPush::find($request->workspace->id, $request->to);
        $blocked = $this->pushBlock($request, $sub, $account);
        if ($blocked !== null || $sub === null) {
            return PolicyDecision::deny($blocked ?? PolicyDecision::PUSH_NOT_SUBSCRIBED);
        }
        $window = $this->windowAllows($request);
        if (! $window->allowed()) {
            return $window;
        }

        return $this->frequencyDecision($request, PushCaps::check($request->workspace->id, $sub->id, $this->localTime($request, $request->at()), $reserve), 'normal');
    }

    /** Lo que impide un aviso a este navegador, sin mirar horario ni topes, o null. */
    private function pushBlock(PolicyRequest $request, ?ShopperPushSubscription $sub, ChannelAccount $account): ?string
    {
        if ($sub === null || ! $sub->isActive() || $sub->site_id !== $account->external_id) {
            return PolicyDecision::PUSH_NOT_SUBSCRIBED;
        }
        $contact = $request->contact;
        if ($contact === null) {
            return null;
        }

        return match (true) {
            $contact->trashed() || $contact->getAttribute('merged_into_id') !== null => PolicyDecision::NO_ADDRESS,
            $this->pushRevokedAfter($contact, $sub) => PolicyDecision::PUSH_NOT_SUBSCRIBED,
            ! ContactRelationship::contactAllowsMarketing($contact) => PolicyDecision::NOT_CUSTOMER,
            // Un aviso de su pedido («va en camino») le llega aunque reclame; una promoción, no (0.91.0).
            $request->kind->isCommercial() && $this->claiming($request) => PolicyDecision::OPEN_CASE,
            default => null,
        };
    }

    /**
     * 4c. ¿Está reclamando y por eso no le llega una promoción? Sale de su ficha: no cuesta una consulta. Solo con quien reclama se mira la automatización:
     * la que empieza porque se abrió o cambió un caso le habla de ese caso, y sin esto nunca saldría.
     */
    private function claiming(PolicyRequest $request): bool
    {
        if ($request->contact === null || ! CaseMark::quiet($request->workspace, $request->contact)) {
            return false;
        }

        $trigger = $request->flowId !== null ? Flow::query()->find($request->flowId, ['id', 'workspace_id', 'trigger'])?->trigger : null;

        // También la que empieza porque a su caso le falta poco para vencerse (0.93.0).
        return ! in_array($trigger['event'] ?? $trigger['moment'] ?? null, ['case.opened', 'case.updated', CaseDueSoon::KEY], true);
    }

    /** ¿La persona revocó `push` después de que este navegador aceptó? (Una baja más vieja la deja atrás el permiso.) */
    private function pushRevokedAfter(Contact $contact, ShopperPushSubscription $sub): bool
    {
        $revokedAt = ContactConsent::query()->where('contact_id', $contact->id)->where('channel', 'push')->where('purpose', 'marketing')
            ->where('status', 'revoked')->value('revoked_at');
        if ($revokedAt === null) {
            return false;
        }
        $granted = $sub->consent['granted_at'] ?? null;
        $grantedAt = is_string($granted) ? CarbonImmutable::parse($granted) : CarbonImmutable::instance($sub->updated_at ?? now());

        return CarbonImmutable::parse((string) $revokedAt)->greaterThan($grantedAt);
    }

    /** La hora en la zona del destinatario (el contacto o el negocio): el «día» y la «semana» de los topes. */
    private function localTime(PolicyRequest $request, CarbonImmutable $at): CarbonImmutable
    {
        [$country, $tz] = $this->locale($request);

        return $at->setTimezone(LegalWindow::timezoneFor($country, $tz));
    }

    /** Índice de la identidad del contacto en la página (Messenger/Instagram) para las supresiones. */
    private static function socialBidx(PolicyRequest $request, Contact $contact, ChannelAccount $account): ?string
    {
        $identity = SocialIdentity::identityFor($request->channel, $contact->id, $account);

        return $identity === null ? null : SocialIdentity::bidx($request->workspace->id, $identity);
    }

    private function hasMarketingConsent(Contact $contact, Channel $channel): bool
    {
        return ContactConsent::query()->where('contact_id', $contact->id)->where('channel', $channel->value)
            ->where('purpose', 'marketing')->where('status', 'granted')->exists();
    }

    private function frequency(PolicyRequest $request, bool $reserve): PolicyDecision
    {
        $limits = $this->frequencyLimits($request);
        $keys = $this->frequencyKeys($request, $request->at());
        $result = (string) Redis::connection()->eval(
            self::FREQUENCY_SCRIPT, 4,
            $keys['day'], $keys['week'], $keys['channels'], $keys['month'],
            $limits['day'], $limits['week'], $limits['one_channel'] ? '1' : '0', $request->channel->value, $limits['month'], $reserve ? '1' : '0',
        );

        return $this->frequencyDecision($request, $result, $limits['preference']);
    }

    /**
     * Los topes de esta persona: los del negocio y su preferencia (una a la semana o una al mes; `month` 0 = sin tope).
     *
     * @return array{day: int, week: int, month: int, one_channel: bool, preference: string}
     */
    private function frequencyLimits(PolicyRequest $request): array
    {
        /** @var array{marketing_per_day?: int, marketing_per_week?: int, one_channel_per_week?: bool} $limits */
        $limits = (array) $request->workspace->setting('frequency', []);
        $preference = $request->contact !== null
            ? (string) (DB::table('contact_preferences')->where('contact_id', $request->contact->id)->value('frequency') ?? 'normal')
            : 'normal';

        return [
            'day' => max(1, (int) ($limits['marketing_per_day'] ?? 1)),
            'week' => $preference === 'weekly' ? 1 : max(1, (int) ($limits['marketing_per_week'] ?? 3)),
            'month' => $preference === 'monthly' ? 1 : 0,
            'one_channel' => ! empty($limits['one_channel_per_week']),
            'preference' => $preference,
        ];
    }

    /** Lo que respondió el contador (`ok`, `day`, `week`, `channel` o `pref`) como decisión, con cuándo vuelve a haber cupo. */
    private function frequencyDecision(PolicyRequest $request, string $result, string $preference): PolicyDecision
    {
        $at = $request->at();
        [$country, $tz] = $this->locale($request);

        return match ($result) {
            'ok' => PolicyDecision::allow(),
            'day' => PolicyDecision::defer(LegalWindow::nextDayOpen($country, $at, $tz), PolicyDecision::FREQUENCY_DAY),
            'week' => PolicyDecision::defer(LegalWindow::nextWeekOpen($country, $at, $tz), $preference === 'weekly' ? PolicyDecision::FREQUENCY_PREFERENCE : PolicyDecision::FREQUENCY_WEEK),
            'channel' => PolicyDecision::defer(LegalWindow::nextWeekOpen($country, $at, $tz), PolicyDecision::FREQUENCY_CHANNEL_WEEK),
            default => PolicyDecision::defer(
                LegalWindow::nextOpen($country, $at->setTimezone(LegalWindow::timezoneFor($country, $tz))->startOfMonth()->addMonth(), $tz),
                PolicyDecision::FREQUENCY_PREFERENCE,
            ),
        };
    }

    /**
     * Claves por contacto con fechas locales (el «día» es el del contacto).
     *
     * @return array{day: string, week: string, channels: string, month: string}
     */
    private function frequencyKeys(PolicyRequest $request, CarbonImmutable $at): array
    {
        [$country, $tz] = $this->locale($request);
        $local = $at->setTimezone(LegalWindow::timezoneFor($country, $tz));
        $base = 'ws:'.$request->workspace->id.':freq:'.($request->contact->id ?? 'none');

        return [
            'day' => $base.':d:'.$local->format('Ymd'),
            'week' => $base.':w:'.$local->format('oW'),
            'channels' => $base.':wc:'.$local->format('oW'),
            'month' => $base.':m:'.$local->format('Ym'),
        ];
    }

    private static function date(?string $value): ?CarbonImmutable
    {
        return $value !== null ? CarbonImmutable::parse($value, 'UTC') : null;
    }

    /** @return array{0: string, 1: string|null} país y zona horaria del contacto */
    private function locale(PolicyRequest $request): array
    {
        $country = strtoupper((string) ($request->contact?->getAttribute('country') ?: $request->workspace->country ?: 'CO'));
        $tz = $request->contact?->getAttribute('timezone');

        return [$country, is_string($tz) && $tz !== '' ? $tz : null];
    }
}
