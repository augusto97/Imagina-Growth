<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Connections\Actions\AttachWhatsAppNumber;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Actions\RestrictWhatsAppAccount;
use App\Domain\Messaging\Calls\Support\CallCost;
use App\Domain\Messaging\Calls\Support\MetaCalling;
use App\Domain\Messaging\Channels\BlocksPeople;
use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\BusinessAppMessage;
use App\Domain\Messaging\Channels\Data\CallEvent;
use App\Domain\Messaging\Channels\Data\CallPermissionReply;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\StatusUpdate;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\LostAnswer;
use App\Domain\Messaging\Channels\ShowsSeen;
use App\Domain\Messaging\Channels\ShowsTyping;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\RefreshWaTemplateJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\OtherAssistant\ChatHandover;
use App\Domain\Messaging\OtherAssistant\OtherAssistantReply;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ChatBlock;
use App\Domain\Messaging\Support\MetaHeaderSample;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Messaging\Support\WaMessageId;
use App\Domain\Messaging\Support\WaRates;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Domain\Messaging\Support\WhatsAppUserId;
use App\Support\Pii\Pii;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp Cloud API de Meta (M07, cumplimiento.md §5.1). El marketing sale por
 * la Marketing Messages API (`/marketing_messages`, entrega optimizada) y lo
 * demás por `/messages` **[verificar]** la ruta y la versión vigentes.
 */
final class MetaCloudDriver implements BlocksPeople, ChannelDriver, ShowsSeen, ShowsTyping
{
    /**
     * `account_update` que dejan el número fuera de la plataforma: la cuenta se dejó de compartir (`PARTNER_REMOVED`,
     * también cuando el número en coexistencia se desconecta desde la app), se quitó la app o se borró la cuenta.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/account_update
     */
    public const OFFBOARDING_EVENTS = ['PARTNER_REMOVED', 'PARTNER_APP_UNINSTALLED', 'ACCOUNT_DELETED'];

    /**
     * El dueño de un número en coexistencia cambió de celular o reinstaló la app (0.75.0): Meta lo saca (`OFFBOARDED`) y lo
     * vuelve a conectar solo, casi siempre en minutos (`RECONNECTED`). Solo traen `event`; la cuenta es `entry.id`.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/reconnect-offboarded-coexistence-clients/
     */
    public const OFFBOARDED = 'ACCOUNT_OFFBOARDED';

    public const RECONNECTED = 'ACCOUNT_RECONNECTED';

    /** Error del historial cuando el negocio no quiso compartirlo desde la app. */
    public const HISTORY_DECLINED = '2593109';

    /**
     * Errores de Meta que se reintentan: límites de velocidad, fallas temporales (`2`, caída o sobrecarga) y la plantilla
     * nueva que todavía se sincroniza con anuncios (`134101`, hasta 10 minutos: los reintentos llegan a unos 42).
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes
     */
    private const RETRYABLE = ['2', '4', '80007', '130429', '131000', '131016', '131056', '133004', '134101'];

    /** En `/marketing_messages`, `131009` también es «la sincronización con anuncios no terminó; espera 10 minutos». */
    private const MARKETING_RETRYABLE = ['131009'];

    /**
     * El endpoint no era el de la categoría de la plantilla (0.69.9): `/marketing_messages` solo acepta plantillas de
     * marketing (`134100`, `131055`) y `/messages` rechaza el marketing si el negocio lo apagó en la Cloud API (`131063`).
     * `134102` (la plantilla no está disponible en la API de marketing) también se manda una vez por la Cloud API, que
     * es lo que Meta hace solo cuando el negocio no terminó de inscribirse.
     *
     * @var array<string, list<string>>
     */
    private const OTHER_ENDPOINT = ['marketing_messages' => ['134100', '131055', '134102'], 'messages' => ['131063']];

    /** El límite de mensajes del número en Meta (antes `messaging_limit_tier`, en desuso). */
    public const LIMIT_FIELD = 'whatsapp_business_manager_messaging_limit';

    /** Letras que Meta deja en el pie de una foto, un video o un documento. */
    private const MAX_CAPTION = 1024;

    /**
     * Eventos de `message_template_status_update` que no son un estado (0.69.9): `REINSTATED` y `FLAGGED` dejan la
     * plantilla enviable; `LOCKED` (no se puede editar) y `LIMIT_EXCEEDED` (la cuenta llegó al tope de plantillas) no
     * cambian si se puede enviar; `UNARCHIVED` vuelve al estado de antes, que se pregunta a Meta.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/message_template_status_update
     *
     * @var array<string, string|null>
     */
    public const TEMPLATE_EVENTS = ['REINSTATED' => 'APPROVED', 'FLAGGED' => 'APPROVED', 'LOCKED' => null, 'LIMIT_EXCEEDED' => null, 'UNARCHIVED' => null];

    /**
     * «Escribiendo…» (0.6.0): marca leído el mensaje de la persona y muestra el indicador mientras el agente prepara
     * la respuesta. Meta lo quita a los 25 s o al llegar la respuesta. Tiempo corto: es un gesto, no un envío. Meta no deja
     * mostrarlo sin marcar leído: si el negocio no quiere que se vea (0.80.0), tampoco sale.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/typing-indicators
     */
    public function typing(ChannelAccount $account, Message $inbound, bool $seen = true): void
    {
        if ($seen) {
            $this->markRead($account, $inbound, ['typing_indicator' => ['type' => 'text']]);
        }
    }

    /**
     * Las dos marcas azules (0.80.0): vale hasta 30 días después y marca también los mensajes anteriores.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/mark-message-as-read
     */
    public function seen(ChannelAccount $account, Message $inbound): void
    {
        $this->markRead($account, $inbound);
    }

    /** Se salió de las 24 horas en las que WhatsApp deja bloquear a alguien. */
    private const REENGAGEMENT = '131047';

    /**
     * Bloquear a una persona (0.80.0): ya no puede escribir ni llamar al número. Meta solo lo permite con quien escribió en las
     * últimas 24 horas y contesta el error de cada persona dentro de `failed_users`.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/block-users
     */
    public function block(ChannelAccount $account, Contact $contact): string
    {
        $response = $this->blockUsers('POST', $account, $contact);
        if ($response === null) {
            return ChatBlock::FAILED;
        }
        if ($response->successful() && (array) $response->json('block_users.added_users', []) !== []) {
            return ChatBlock::PROVIDER;
        }
        $codes = array_map('strval', array_filter([$response->json('error.code'), ...Arr::flatten((array) $response->json('block_users.failed_users.*.errors.*.code'))], 'is_scalar'));
        if (in_array(self::REENGAGEMENT, $codes, true)) {
            return ChatBlock::WINDOW;
        }
        Log::warning('igr.messaging.wa_block_rejected', ['account' => $account->id, 'status' => $response->status(), 'codes' => $codes]);

        return ChatBlock::FAILED;
    }

    public function unblock(ChannelAccount $account, Contact $contact): bool
    {
        $response = $this->blockUsers('DELETE', $account, $contact);

        return $response !== null && $response->successful() && (array) $response->json('block_users.removed_users', []) !== [];
    }

    private function blockUsers(string $method, ChannelAccount $account, Contact $contact): ?Response
    {
        $phoneId = $account->credential('phone_number_id');
        $token = $account->credential('access_token');
        $userId = is_string($contact->phone) && $contact->phone !== '' ? null : WhatsAppUserId::of($contact->id);
        if ($phoneId === null || $token === null || ($userId === null && ! is_string($contact->phone))) {
            return null;
        }

        return Http::withToken($token)->timeout(15)->acceptJson()->send($method, $this->url($phoneId.'/block_users'), ['json' => [
            'messaging_product' => 'whatsapp', 'block_users' => [$userId !== null ? ['user_id' => $userId] : ['user' => $contact->phone]],
        ]]);
    }

    /** @param  array<string, mixed>  $extra */
    private function markRead(ChannelAccount $account, Message $inbound, array $extra = []): void
    {
        $phoneId = $account->credential('phone_number_id');
        $token = $account->credential('access_token');
        $id = (string) $inbound->provider_message_id;
        if ($phoneId === null || $token === null || $id === '') {
            return;
        }
        Http::withToken($token)->timeout(3)->acceptJson()->post($this->url($phoneId.'/messages'), ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $id] + $extra);
    }

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        $phoneId = $account->credential('phone_number_id');
        $token = $account->credential('access_token');
        if ($phoneId === null || $token === null) {
            return SendResult::failed(__('Falta el número o el token de WhatsApp en la cuenta.'), 'not_configured');
        }
        // A quien solo tiene nombre de usuario se le escribe por su BSUID en `recipient` (0.69.9); al resto, por `to`.
        $body = WhatsAppUserId::valid($message->to)
            ? ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'recipient' => $message->to]
            : ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => ltrim($message->to, '+')];
        if ($message->waTemplateName !== null) {
            $body['type'] = 'template';
            $body['template'] = array_filter([
                'name' => $message->waTemplateName,
                'language' => ['code' => $message->waLanguage ?? 'es'],
                'components' => $message->waComponents,
            ], fn ($v) => $v !== []);
        } elseif ($message->interactive !== null) {
            // Botones de respuesta o lista (WhatsAppInteractive, límites de Meta ya aplicados).
            $body['type'] = 'interactive';
            $body['interactive'] = $message->interactive;
        } elseif ($message->location !== null) {
            // La ubicación del local de una respuesta rápida (0.32.0, C6).
            $body['type'] = 'location';
            $body['location'] = array_filter([
                'latitude' => $message->location['lat'], 'longitude' => $message->location['lng'],
                'name' => $message->location['name'] ?? null, 'address' => $message->location['address'] ?? null,
            ], fn ($v) => $v !== null);
        } elseif ($message->media !== null) {
            // Un archivo desde la bandeja (0.9.0): Meta lo baja de la URL pública firmada; el texto va como pie (el
            // audio no lleva pie) y el documento con su nombre. Una nota de voz grabada en la bandeja (0.37.0) va con
            // `voice: true` (Ogg con Opus): el cliente la ve como nota de voz y no como un archivo de audio.
            $type = $message->media['type'];
            $caption = trim((string) $message->text);
            $body['type'] = $type;
            $body[$type] = array_filter([
                'link' => $message->media['url'],
                'caption' => $type !== 'audio' && $caption !== '' ? mb_substr($caption, 0, self::MAX_CAPTION) : null,
                'filename' => $type === 'document' ? ($message->media['filename'] ?? null) : null,
                'voice' => $type === 'audio' && ($message->media['voice'] ?? false) === true ? true : null,
            ], fn ($v) => $v !== null);
        } else {
            $body['type'] = 'text';
            $body['text'] = ['body' => (string) $message->text, 'preview_url' => true];
        }
        // «Responder a este mensaje» (0.27.0): la cita va con el ID de Meta del mensaje citado (no en las plantillas de marketing).
        if ($message->replyTo !== null && $body['type'] !== 'template') {
            $body['context'] = ['message_id' => $message->replyTo];
        }
        // La ruta va por la categoría **actual** de la plantilla en Meta (0.69.9): `/marketing_messages` solo acepta
        // plantillas de marketing y Meta puede cambiar una de utilidad a marketing. Sin la plantilla guardada, por el tipo
        // de mensaje del hub.
        $template = $message->waTemplateName !== null ? $this->template($account, $message) : null;
        $marketing = $template !== null ? strtoupper($template->category) === 'MARKETING' : $message->isMarketing;
        $path = $message->waTemplateName !== null && $marketing ? 'marketing_messages' : 'messages';

        try {
            $response = $this->post($token, $phoneId, $path, $body);
            $code = $response->successful() ? null : $this->code($response);
            if ($code !== null && $message->waTemplateName !== null && in_array($code, self::OTHER_ENDPOINT[$path], true)) {
                // Una vez por el otro endpoint; si fue por la categoría, se vuelve a preguntar a Meta.
                if ($template !== null && $code !== '134102') {
                    RefreshWaTemplateJob::dispatch($account->workspace_id, $template->id);
                }
                $path = $path === 'messages' ? 'marketing_messages' : 'messages';
                $response = $this->post($token, $phoneId, $path, $body);
            }
        } catch (ConnectionException $e) {
            return LostAnswer::http('Meta', $e, __('Sin conexión con Meta: :msg', ['msg' => $e->getMessage()]));
        }
        if ($response->successful() && is_string($response->json('messages.0.id'))) {
            return SendResult::sent((string) $response->json('messages.0.id'));
        }

        return $this->error($response, $path);
    }

    /** @param array<string, mixed> $body */
    private function post(string $token, string $phoneId, string $path, array $body): Response
    {
        return Http::withToken($token)->timeout(15)->acceptJson()->post($this->url($phoneId.'/'.$path), $body);
    }

    /** La plantilla guardada de ese número con ese nombre e idioma. */
    private function template(ChannelAccount $account, OutgoingMessage $message): ?WaTemplate
    {
        return WaTemplate::withoutWorkspaceScope()->where('channel_account_id', $account->id)
            ->where('name', (string) $message->waTemplateName)->where('language', $message->waLanguage ?? 'es')->first();
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        $batch = new WebhookBatch;
        foreach ((array) $request->input('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                $value = (array) ($change['value'] ?? []);
                $phoneId = isset($value['metadata']['phone_number_id']) ? (string) $value['metadata']['phone_number_id'] : null;
                if ($field === 'messages') {
                    $this->parseMessages($batch, $value, $phoneId);
                } elseif ($field === 'calls') {
                    $this->parseCalls($batch, $value, $phoneId);
                } elseif ($field === 'smb_message_echoes') {
                    $this->parseEchoes($batch, $value, $phoneId);
                } elseif ($field === 'history') {
                    $this->parseHistory($batch, $value, $phoneId);
                } elseif ($field === 'smb_app_state_sync') {
                    $this->parseStateSync($batch, $value, $phoneId);
                } elseif ($field === 'account_update') {
                    $event = strtoupper(is_scalar($value['event'] ?? null) ? (string) $value['event'] : '');
                    $waba = is_scalar($value['waba_info']['waba_id'] ?? null) ? (string) $value['waba_info']['waba_id'] : (is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : '');
                    if ($waba !== '' && in_array($event, [...self::OFFBOARDING_EVENTS, self::OFFBOARDED, self::RECONNECTED], true)) {
                        $reason = $value['disconnection_info']['reason'] ?? null;
                        $batch->accountUpdates[] = ['waba' => $waba, 'event' => $event, 'reason' => is_scalar($reason) ? mb_substr((string) $reason, 0, 64) : null,
                            'at' => is_numeric($entry['time'] ?? null) ? (int) $entry['time'] : null];
                    } elseif ($waba !== '' && in_array($event, RestrictWhatsAppAccount::EVENTS, true)) {
                        // Restringida, suspendida, con una infracción o devuelta (0.77.0). Meta manda la hora en segundos.
                        $ban = $value['ban_info']['waba_ban_state'] ?? null;
                        $batch->accountUpdates[] = ['waba' => $waba, 'event' => $event, 'reason' => null, 'at' => is_numeric($entry['time'] ?? null) ? (int) $entry['time'] : null,
                            'blocks' => WhatsAppRestriction::blocksFrom($value['restriction_info'] ?? null), 'ban' => is_string($ban) ? strtoupper($ban) : null];
                    }
                } elseif ($field === 'user_preferences') {
                    $this->parsePreferences($batch, $value, $phoneId);
                } elseif ($field === 'standby') {
                    $this->parseStandby($batch, $value, $phoneId);
                } elseif ($field === 'messaging_handovers') {
                    $this->parseHandover($batch, $value);
                } elseif ($field === 'message_template_status_update') {
                    $event = strtoupper(is_scalar($value['event'] ?? null) ? (string) $value['event'] : '');
                    if ($event !== '') {
                        $known = array_key_exists($event, self::TEMPLATE_EVENTS);
                        $batch->templates[] = self::templateChange($value, [
                            'status' => $known ? self::TEMPLATE_EVENTS[$event] : $event,
                            // El motivo solo cambia con el estado (un `LOCKED` no borra el de un rechazo).
                            'reason' => $known && self::TEMPLATE_EVENTS[$event] === null ? false : (is_scalar($value['reason'] ?? null) && $value['reason'] !== 'NONE' ? (string) $value['reason'] : null),
                            'category' => self::category($value['message_template_category'] ?? null),
                            'refresh' => $event === 'UNARCHIVED',
                        ]);
                    }
                } elseif ($field === 'template_category_update') {
                    // Solo el cambio ya hecho (`previous_category`); el aviso de que cambiará en 24 h trae `correct_category`
                    // y `new_category` es todavía la de ahora (0.69.9).
                    $category = self::category($value['new_category'] ?? null);
                    if ($category !== null && isset($value['previous_category']) && ! isset($value['correct_category'])) {
                        $batch->templates[] = self::templateChange($value, ['category' => $category]);
                    }
                } elseif ($field === 'message_template_quality_update') {
                    $quality = strtoupper(is_scalar($value['new_quality_score'] ?? null) ? (string) $value['new_quality_score'] : '');
                    if (in_array($quality, ['GREEN', 'YELLOW', 'RED', 'UNKNOWN'], true)) {
                        $batch->templates[] = self::templateChange($value, ['quality' => $quality]);
                    }
                } elseif ($field === 'phone_number_quality_update') {
                    // Desde 2026 este aviso solo dice el límite de mensajes (`max_daily_conversations_per_business`; antes
                    // `current_limit`) y ya no trae el color de la calidad, que se pregunta cada hora (`igr:whatsapp:numbers`).
                    $tier = $value['max_daily_conversations_per_business'] ?? $value['current_limit'] ?? null;
                    $batch->quality[] = [
                        'account' => null,
                        'quality' => match (strtoupper(is_scalar($value['event'] ?? null) ? (string) $value['event'] : '')) {
                            'FLAGGED' => 'YELLOW', 'DOWNGRADE' => 'RED', 'UNFLAGGED', 'UPGRADE' => 'GREEN', default => null,
                        },
                        'tier' => is_scalar($tier) && (string) $tier !== '' ? mb_substr((string) $tier, 0, 32) : null,
                        'display_phone_number' => isset($value['display_phone_number']) ? (string) $value['display_phone_number'] : null,
                    ];
                }
            }
        }

        return $batch;
    }

    /**
     * Un cambio de una plantilla (estado, categoría o calidad) con su ID, nombre e idioma. `status` null = no cambia;
     * `reason` false = no cambia; `refresh` = preguntar a Meta el estado real (al desarchivarla).
     *
     * @param  array<string, mixed>  $value
     * @param  array{status?: string|null, reason?: string|false|null, category?: string|null, quality?: string|null, refresh?: bool}  $change
     * @return array{account: null, meta_template_id: string|null, name: string|null, language: string|null, status: string|null, reason: string|false|null, category: string|null, quality: string|null, refresh: bool}
     */
    private static function templateChange(array $value, array $change): array
    {
        $str = fn (string $k): ?string => is_scalar($value[$k] ?? null) && (string) $value[$k] !== '' ? (string) $value[$k] : null;

        return [
            'account' => null,
            'meta_template_id' => $str('message_template_id'),
            'name' => $str('message_template_name'),
            'language' => $str('message_template_language'),
            'status' => $change['status'] ?? null,
            'reason' => array_key_exists('reason', $change) ? $change['reason'] : false,
            'category' => $change['category'] ?? null,
            'quality' => $change['quality'] ?? null,
            'refresh' => $change['refresh'] ?? false,
        ];
    }

    /** Una categoría de plantilla conocida, o null. */
    private static function category(mixed $value): ?string
    {
        $category = strtoupper(is_scalar($value) ? (string) $value : '');

        return in_array($category, WaTemplate::CATEGORIES, true) ? $category : null;
    }

    /**
     * La persona detuvo o reanudó el marketing de esta empresa desde WhatsApp (0.45.0, campo `user_preferences`):
     * `category = marketing_messages` y `value = stop|resume`. «Me interesa» y «No me interesa» no llegan aquí.
     *
     * @param  array<string, mixed>  $value
     */
    private function parsePreferences(WebhookBatch $batch, array $value, ?string $phoneId): void
    {
        foreach ((array) ($value['user_preferences'] ?? []) as $item) {
            if (! is_array($item) || ($item['category'] ?? null) !== 'marketing_messages') {
                continue;
            }
            $choice = strtolower(is_scalar($item['value'] ?? null) ? (string) $item['value'] : '');
            $phone = is_scalar($item['wa_id'] ?? null) ? (string) $item['wa_id'] : '';
            $userId = is_scalar($item['user_id'] ?? null) ? (string) $item['user_id'] : '';
            if (! in_array($choice, ['stop', 'resume'], true) || ($phone === '' && $userId === '')) {
                continue;
            }
            $batch->preferences[] = [
                'account' => $phoneId,
                'phone' => $phone !== '' ? $phone : null,
                'user_id' => $userId !== '' ? $userId : null,
                'value' => $choice,
                'at' => is_numeric($item['timestamp'] ?? null) ? (int) $item['timestamp'] : null,
            ];
        }
    }

    /**
     * Lo que llega «en espera» (0.87.0, `Messaging\OtherAssistant`): el chat lo tiene otra herramienta conectada al número, por
     * ejemplo el agente de IA de Meta. Trae lo que escribió la persona, lo que contestó la otra herramienta (`message_echoes`) o
     * los estados de un mensaje. Solo llega si el negocio nos deja ver esos chats en Meta (Conversation Routing).
     *
     * @param  array<string, mixed>  $value
     */
    private function parseStandby(WebhookBatch $batch, array $value, ?string $phoneId): void
    {
        $standby = is_array($value['standby'] ?? null) ? $value['standby'] : [];
        $list = fn (mixed $items): array => array_values(array_filter((array) $items, 'is_array'));
        $messages = array_values(array_filter($list($standby['messages'] ?? []), fn (array $m): bool => is_scalar($m['id'] ?? null) && (string) $m['id'] !== ''
            && (self::digits($m['from'] ?? null) !== null || WhatsAppUserId::valid($m['from_user_id'] ?? null))));
        $this->parseMessages($batch, ['metadata' => $value['metadata'] ?? [], 'contacts' => $list($standby['contacts'] ?? $value['contacts'] ?? []),
            'messages' => $messages, 'statuses' => $list($standby['statuses'] ?? [])], $phoneId, standby: true);
        foreach ($list($standby['message_echoes'] ?? []) as $echo) {
            $reply = self::otherReply($echo);
            if ($reply !== null) {
                $batch->otherReplies[] = ['account' => $phoneId, 'reply' => $reply];
            }
        }
    }

    /**
     * Lo que mandó la otra herramienta: `message` es el cuerpo que le envió a Meta. Una reacción no es un mensaje.
     *
     * @param  array<string, mixed>  $echo
     */
    private static function otherReply(array $echo): ?OtherAssistantReply
    {
        $id = is_scalar($echo['id'] ?? null) ? (string) $echo['id'] : '';
        $m = is_array($echo['message'] ?? null) ? $echo['message'] : [];
        $phone = self::digits($m['to'] ?? null);
        $userId = WhatsAppUserId::valid($m['recipient'] ?? null) ? (string) $m['recipient'] : null;
        $type = is_string($m['type'] ?? null) ? $m['type'] : 'text';
        if ($id === '' || strlen($id) > 180 || ($phone === null && $userId === null) || $type === 'reaction') {
            return null;
        }
        $content = is_array($m[$type] ?? null) ? $m[$type] : [];
        $template = is_array($m['template'] ?? null) ? $m['template'] : (is_array($echo['template'] ?? null) ? $echo['template'] : null);
        $isTemplate = $type === 'template' || ($template !== null && $content === []);
        $text = match ($type) {
            'text' => $content['body'] ?? null,
            'interactive' => $content['body']['text'] ?? null,
            default => $content['caption'] ?? null,
        };

        return new OtherAssistantReply($id, is_numeric($echo['timestamp'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $echo['timestamp']) : CarbonImmutable::now(),
            $phone, $userId,
            match (true) {
                $isTemplate => 'template',
                in_array($type, ['text', 'interactive'], true) => 'text',
                in_array($type, ['image', 'audio', 'video', 'document', 'sticker', 'location', 'contacts'], true) => $type,
                default => 'other',
            },
            ! $isTemplate && is_string($text) && trim($text) !== '' ? mb_substr($text, 0, 4096) : null,
            $isTemplate && is_scalar($template['name'] ?? null) ? mb_substr((string) $template['name'], 0, 120) : null,
            $type === 'location' ? SharedContent::location($content) : null,
            $type === 'contacts' ? SharedContent::contacts($m['contacts'] ?? null) : null,
        );
    }

    /**
     * Un chat que cambió de manos en Meta (0.87.0): `control_passed` le llega a quien lo recibe y `control_taken`, a quien lo tenía.
     * El número nuestro va en `recipient`, no en `metadata`. Sin la persona o con un tipo que no conocemos, no se hace nada.
     *
     * @param  array<string, mixed>  $value
     */
    private function parseHandover(WebhookBatch $batch, array $value): void
    {
        $type = is_string($value['type'] ?? null) ? $value['type'] : '';
        $state = ['control_passed' => ChatHandover::PASSED, 'control_taken' => ChatHandover::TAKEN][$type] ?? null;
        $phone = self::digits(is_array($value['sender'] ?? null) ? ($value['sender']['phone_number'] ?? null) : null);
        $account = is_array($value['recipient'] ?? null) && is_scalar($value['recipient']['phone_number_id'] ?? null) ? (string) $value['recipient']['phone_number_id'] : null;
        if ($state === null || $phone === null || $account === null) {
            return;
        }
        $detail = is_array($value[$type] ?? null) ? $value[$type] : [];
        $role = $detail[$state === ChatHandover::PASSED ? 'previous_owner_role' : 'new_owner_role'] ?? null;
        $batch->handovers[] = ['account' => $account, 'handover' => new ChatHandover($state,
            is_numeric($value['timestamp'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $value['timestamp']) : CarbonImmutable::now(),
            $phone, in_array($role, ChatHandover::ROLES, true) ? $role : null)];
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  bool  $standby  el chat lo tiene otra herramienta (`parseStandby`)
     */
    private function parseMessages(WebhookBatch $batch, array $value, ?string $phoneId, bool $standby = false): void
    {
        foreach ((array) ($value['statuses'] ?? []) as $status) {
            $error = $status['errors'][0] ?? null;
            $batch->statuses[] = ['account' => $phoneId] + ($standby ? ['standby' => true] : []) + ['update' => new StatusUpdate(
                (string) ($status['id'] ?? ''),
                (string) ($status['status'] ?? ''),
                CarbonImmutable::createFromTimestamp((int) ($status['timestamp'] ?? time())),
                is_array($error) ? self::reason($error['title'] ?? $error['message'] ?? null, $error['error_data']['details'] ?? null) : null,
                is_array($error) && isset($error['code']) ? (string) $error['code'] : null,
                pricing: self::pricing($status['pricing'] ?? null),
            )];
        }
        $names = [];
        foreach ((array) ($value['contacts'] ?? []) as $c) {
            // Sin `wa_id` si la persona solo usa nombre de usuario: el nombre va por su BSUID (0.69.9).
            $key = isset($c['wa_id']) ? (string) $c['wa_id'] : (isset($c['user_id']) ? 'u:'.$c['user_id'] : '');
            $names[$key] = $c['profile']['name'] ?? null;
        }
        foreach ((array) ($value['messages'] ?? []) as $m) {
            $type = (string) ($m['type'] ?? 'other');
            // La persona editó o borró un mensaje (0.69.9): cambia el que ya estaba guardado, como en la coexistencia; no
            // es un mensaje nuevo ni despierta al agente.
            if ($type === 'edit' || $type === 'revoke') {
                $amend = is_array($m) ? self::appMessage($m, false, $m['from'] ?? null, $m['from_user_id'] ?? null) : null;
                if ($amend !== null) {
                    $batch->echoes[] = ['account' => $phoneId, 'message' => $amend];
                }

                continue;
            }
            // Cambió su número o su BSUID (0.69.9): se liga al mismo contacto; tampoco es un mensaje del chat.
            if ($type === 'system') {
                $change = self::userChange($m);
                if ($change !== null) {
                    $batch->userChanges[] = ['account' => $phoneId] + $change;
                }

                continue;
            }
            // La respuesta al permiso para llamar (0.36.0): no es un mensaje del chat, va aparte.
            if ($type === 'interactive' && ($m['interactive']['type'] ?? null) === 'call_permission_reply') {
                $reply = self::callPermissionReply($m);
                if ($reply !== null) {
                    $batch->callPermissions[] = ['account' => $phoneId, 'reply' => $reply];
                }

                continue;
            }
            $text = match ($type) {
                'text' => $m['text']['body'] ?? null,
                'button' => $m['button']['text'] ?? null,
                'interactive' => $m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? null,
                'order' => $m['order']['text'] ?? null, // lo que escribió al mandar el pedido del catálogo (0.80.0)
                // Reacción (0.10.2): el emoji, vacío si la quitó; el mensaje al que reaccionó va como contexto.
                'reaction' => (string) ($m['reaction']['emoji'] ?? ''),
                default => null,
            };
            $payload = match ($type) {
                'button' => $m['button']['payload'] ?? null,
                'interactive' => $m['interactive']['button_reply']['id'] ?? $m['interactive']['list_reply']['id'] ?? null,
                default => null,
            };
            // La respuesta de un formulario (0.52.0): `nfm_reply.response_json` trae el `flow_token` y lo que llenó.
            $form = $type === 'interactive' && ($m['interactive']['type'] ?? null) === 'nfm_reply' ? self::formReply($m['interactive']['nfm_reply'] ?? null) : null;
            if ($form !== null) {
                $payload = 'form:'.$form['flow_token'];
            }
            $from = (string) ($m['from'] ?? '');
            // El BSUID (0.69.9): Meta omite `from` cuando la persona adoptó un nombre de usuario y no se ve su número.
            $userId = WhatsAppUserId::valid($m['from_user_id'] ?? null) ? (string) $m['from_user_id'] : null;
            $referral = is_array($m['referral'] ?? null) ? $m['referral'] : [];
            $media = in_array($type, ['image', 'audio', 'video', 'document', 'sticker'], true) && is_array($m[$type] ?? null) ? $m[$type] : [];
            [$quoted, $quotedFrom] = self::quoted($m['context'] ?? null, $value['metadata']['display_phone_number'] ?? null, $m['from'] ?? null);
            $batch->inbound[] = ['account' => $phoneId, 'message' => new InboundMessage(
                $from !== '' ? '+'.ltrim($from, '+') : '',
                (string) ($m['id'] ?? ''),
                in_array($type, ['text', 'button', 'interactive', 'image', 'audio', 'video', 'document', 'sticker', 'location', 'contacts', 'reaction', 'order'], true) ? $type : 'other',
                CarbonImmutable::createFromTimestamp((int) ($m['timestamp'] ?? time())),
                is_string($text) ? $text : null,
                is_string($payload) ? $payload : null,
                $type === 'reaction' ? (isset($m['reaction']['message_id']) ? (string) $m['reaction']['message_id'] : null) : $quoted,
                isset($referral['ctwa_clid']) ? (string) $referral['ctwa_clid'] : null,
                isset($referral['source_type']) ? (string) $referral['source_type'] : null,
                isset($referral['source_id']) ? (string) $referral['source_id'] : null,
                is_string($names[$from] ?? null) ? $names[$from] : ($userId !== null && is_string($names['u:'.$userId] ?? null) ? $names['u:'.$userId] : null),
                $phoneId,
                isset($media['id']) ? (string) $media['id'] : null,
                isset($media['mime_type']) ? (string) $media['mime_type'] : null,
                isset($media['caption']) ? (string) $media['caption'] : null,
                location: $type === 'location' ? SharedContent::location($m['location'] ?? null) : null,
                contacts: $type === 'contacts' ? SharedContent::contacts($m['contacts'] ?? null) : null,
                formReply: $form,
                userId: $userId,
                mediaName: is_string($media['filename'] ?? null) ? $media['filename'] : null,
                order: $type === 'order' ? SharedContent::order($m['order'] ?? null) : null,
                // De qué anuncio llegó (0.80.0). https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/text
                ad: SharedContent::ad(['title' => $referral['headline'] ?? null, 'body' => $referral['body'] ?? null, 'url' => $referral['source_url'] ?? null,
                    'image' => $referral['image_url'] ?? $referral['thumbnail_url'] ?? null, 'video' => ($referral['media_type'] ?? null) === 'video']),
                contextFrom: $type === 'reaction' ? null : $quotedFrom,
                standby: $standby,
            )];
        }
    }

    /**
     * El mensaje que se cita (`context.id`) y de quién es (0.79.0). Al tocar «Enviar mensaje» en un producto del catálogo Meta
     * también manda `context`, con el producto en lugar de un mensaje: eso no es una cita. Los reenviados no traen `id`.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/text
     *
     * @return array{0: string|null, 1: 'business'|'customer'|null}
     */
    private static function quoted(mixed $context, mixed $business, mixed $customer): array
    {
        $id = is_array($context) && is_scalar($context['id'] ?? null) ? mb_substr((string) $context['id'], 0, 190) : '';
        if ($id === '' || isset($context['referred_product']) || WaMessageId::isProduct($id)) {
            return [null, null];
        }
        $from = self::digits($context['from'] ?? null);

        return [$id, match (true) {
            is_scalar($context['from_user_id'] ?? null) && (string) $context['from_user_id'] !== '' => 'customer',
            $from === null => null,
            $from === self::digits($business) => 'business',
            $from === self::digits($customer) => 'customer',
            default => null,
        }];
    }

    /**
     * El tipo de precio de un estado (0.69.9): `regular` se cobra; `free_customer_service` y `free_entry_point` (la
     * ventana gratis de un anuncio) no. Los avisos de antes traían solo `billable`.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing
     */
    private static function pricing(mixed $pricing): ?string
    {
        if (! is_array($pricing)) {
            return null;
        }
        $type = strtolower(is_scalar($pricing['type'] ?? null) ? (string) $pricing['type'] : '');
        if (in_array($type, ['regular', 'free_customer_service', 'free_entry_point'], true)) {
            return $type;
        }

        return array_key_exists('billable', $pricing) && $pricing['billable'] === false ? 'free_customer_service' : null;
    }

    /**
     * Un mensaje `system` (0.69.9): `user_changed_number` (`from` es el número de antes y `system.wa_id` el nuevo) o
     * `user_changed_user_id` (solo cambia el BSUID).
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/system
     *
     * @param  array<string, mixed>  $m
     * @return array{old_phone: string|null, new_phone: string|null, old_user_id: string|null, user_id: string|null}|null
     */
    private static function userChange(array $m): ?array
    {
        $system = is_array($m['system'] ?? null) ? $m['system'] : [];
        $type = is_scalar($system['type'] ?? null) ? (string) $system['type'] : '';
        if (! in_array($type, ['user_changed_number', 'user_changed_user_id'], true)) {
            return null;
        }
        $id = fn (mixed $v): ?string => WhatsAppUserId::valid($v) ? (string) $v : null;
        $change = [
            'old_phone' => self::digits($m['from'] ?? null),
            'new_phone' => $type === 'user_changed_number' ? self::digits($system['wa_id'] ?? null) : null,
            'old_user_id' => $id($system['previous_user_id'] ?? null),
            'user_id' => $id($system['user_id'] ?? null),
        ];

        return ($change['old_phone'] !== null || $change['old_user_id'] !== null) && ($change['new_phone'] !== null || $change['user_id'] !== null) ? $change : null;
    }

    /**
     * `interactive.nfm_reply` de un formulario (0.52.0): `response_json` es un texto JSON con el `flow_token` y los
     * campos que mandó el `complete` del formulario. Sin token, no es nuestro.
     *
     * @return array<string, mixed>|null
     */
    private static function formReply(mixed $reply): ?array
    {
        $json = is_array($reply) && is_string($reply['response_json'] ?? null) ? json_decode($reply['response_json'], true) : null;
        if (! is_array($json) || ! is_string($json['flow_token'] ?? null) || $json['flow_token'] === '' || strlen($json['flow_token']) > 64) {
            return null;
        }

        return $json;
    }

    /**
     * `interactive.call_permission_reply` (0.36.0): `response` (`accept` | `reject`), `is_permanent`,
     * `expiration_timestamp` y `response_source` (`user_action` | `automatic`); `context.id` es el mensaje que lo pidió
     * o la llamada que lo dio.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/calling/user-call-permissions
     *
     * @param  array<string, mixed>  $m
     */
    private static function callPermissionReply(array $m): ?CallPermissionReply
    {
        $reply = is_array($m['interactive']['call_permission_reply'] ?? null) ? $m['interactive']['call_permission_reply'] : [];
        $response = strtolower(is_scalar($reply['response'] ?? null) ? (string) $reply['response'] : '');
        if (! in_array($response, ['accept', 'reject'], true)) {
            return null;
        }
        $expires = $reply['expiration_timestamp'] ?? null;
        $source = strtolower(is_scalar($reply['response_source'] ?? null) ? (string) $reply['response_source'] : 'user_action');
        $from = is_scalar($m['from'] ?? null) ? preg_replace('/\D/', '', (string) $m['from']) : null;

        return new CallPermissionReply(
            is_scalar($m['id'] ?? null) ? (string) $m['id'] : '',
            is_numeric($m['timestamp'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $m['timestamp']) : CarbonImmutable::now(),
            $response,
            filter_var($reply['is_permanent'] ?? false, FILTER_VALIDATE_BOOLEAN),
            is_numeric($expires) ? CarbonImmutable::createFromTimestamp((int) $expires) : null,
            $source === 'automatic' ? 'automatic' : 'user_action',
            is_scalar($m['context']['id'] ?? null) ? (string) $m['context']['id'] : null,
            $from !== null && $from !== '' ? $from : null,
            is_scalar($m['from_user_id'] ?? null) ? (string) $m['from_user_id'] : null,
        );
    }

    /**
     * `calls` (llamadas de WhatsApp, 0.35.0): `connect` trae la oferta SDP (`session.sdp_type = offer`) y `terminate`
     * el estado (`COMPLETED` o `FAILED`; a veces como lista, y en minúsculas en algunos ejemplos), inicio, fin y, si se
     * contestó, la duración. En las que hace el negocio (0.36.0, `direction = BUSINESS_INITIATED`) `connect` trae la
     * respuesta SDP (`sdp_type = answer`) y los `statuses` del mismo campo (`type = call`) dicen `RINGING`, `ACCEPTED` o
     * `REJECTED`; el costo real, si llega en `terminate` (`pricing` o `cost`), va en `cost` (**[verificar]**).
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/calling/user-initiated-calls
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/calling/business-initiated-calls
     *
     * @param  array<string, mixed>  $value
     */
    private function parseCalls(WebhookBatch $batch, array $value, ?string $phoneId): void
    {
        $names = [];
        foreach ((array) ($value['contacts'] ?? []) as $c) {
            $name = is_array($c) ? ($c['profile']['name'] ?? null) : null;
            foreach (['wa_id', 'user_id'] as $key) {
                if (is_array($c) && is_scalar($c[$key] ?? null) && is_string($name)) {
                    $names[(string) $c[$key]] = $name;
                }
            }
        }
        $time = static fn (mixed $v): ?CarbonImmutable => is_numeric($v) ? CarbonImmutable::createFromTimestamp((int) $v) : null;
        foreach ((array) ($value['calls'] ?? []) as $call) {
            if (! is_array($call) || ! is_scalar($call['id'] ?? null) || (string) $call['id'] === '') {
                continue;
            }
            $event = strtolower(is_scalar($call['event'] ?? null) ? (string) $call['event'] : '');
            if (! in_array($event, ['connect', 'terminate'], true)) {
                continue;
            }
            $from = is_scalar($call['from'] ?? null) ? preg_replace('/\D/', '', (string) $call['from']) : null;
            $userId = is_scalar($call['from_user_id'] ?? null) ? (string) $call['from_user_id'] : null;
            $status = $call['status'] ?? null;
            $status = is_array($status) ? ($status[0] ?? null) : $status;
            $session = is_array($call['session'] ?? null) ? $call['session'] : [];
            $hasSdp = is_string($session['sdp'] ?? null) && trim($session['sdp']) !== '';
            $sdp = ($session['sdp_type'] ?? null) === 'offer' && $hasSdp ? MetaCalling::sdp($session['sdp']) : null;
            $answer = ($session['sdp_type'] ?? null) === 'answer' && $hasSdp ? MetaCalling::sdp($session['sdp']) : null;
            $error = is_array($call['errors'][0] ?? null) ? $call['errors'][0] : null;
            $out = strtoupper((string) ($call['direction'] ?? 'USER_INITIATED')) === 'BUSINESS_INITIATED';
            // En una llamada del negocio, `from` es nuestro número: la persona va en `to`.
            if ($out) {
                $from = is_scalar($call['to'] ?? null) ? preg_replace('/\D/', '', (string) $call['to']) : null;
                $userId = is_scalar($call['to_user_id'] ?? null) ? (string) $call['to_user_id'] : null;
            }
            $batch->calls[] = ['account' => $phoneId, 'call' => new CallEvent(
                (string) $call['id'],
                $event,
                $time($call['timestamp'] ?? null) ?? CarbonImmutable::now(),
                $out ? 'out' : 'in',
                $from !== null && $from !== '' ? $from : null,
                $userId,
                $names[(string) ($from ?? '')] ?? ($userId !== null ? ($names[$userId] ?? null) : null),
                $sdp,
                is_scalar($status) ? strtoupper((string) $status) : null,
                $time($call['start_time'] ?? null),
                $time($call['end_time'] ?? null),
                is_numeric($call['duration'] ?? null) ? max(0, (int) $call['duration']) : null,
                $error !== null && is_scalar($error['code'] ?? null) ? (string) $error['code'] : null,
                $answer,
                CallCost::fromMeta($call['pricing'] ?? $call['cost'] ?? null),
            )];
        }
        // Los avances de las llamadas que hace el negocio (0.36.0): `RINGING`, `ACCEPTED` y `REJECTED`.
        foreach ((array) ($value['statuses'] ?? []) as $status) {
            if (! is_array($status) || ! is_scalar($status['id'] ?? null) || (string) $status['id'] === '') {
                continue;
            }
            $type = strtolower(is_scalar($status['type'] ?? null) ? (string) $status['type'] : 'call');
            $state = strtoupper(is_scalar($status['status'] ?? null) ? (string) $status['status'] : '');
            if ($type !== 'call' || ! in_array($state, ['RINGING', 'ACCEPTED', 'REJECTED'], true)) {
                continue;
            }
            $batch->calls[] = ['account' => $phoneId, 'call' => new CallEvent(
                (string) $status['id'],
                'status',
                $time($status['timestamp'] ?? null) ?? CarbonImmutable::now(),
                'out',
                is_scalar($status['recipient_id'] ?? null) ? (string) preg_replace('/\D/', '', (string) $status['recipient_id']) : null,
                status: $state,
            )];
        }
    }

    /**
     * `smb_message_echoes`: lo que el negocio escribe desde la app de WhatsApp Business (o un dispositivo vinculado)
     * de un número en coexistencia. `to` falta si la persona solo tiene nombre de usuario; `to_user_id` (BSUID) siempre viene.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/smb_message_echoes
     *
     * @param  array<string, mixed>  $value
     */
    private function parseEchoes(WebhookBatch $batch, array $value, ?string $phoneId): void
    {
        foreach ((array) ($value['message_echoes'] ?? []) as $m) {
            $message = is_array($m) ? self::appMessage($m, true, $m['to'] ?? null, $m['to_user_id'] ?? null, business: $m['from'] ?? null) : null;
            if ($message !== null) {
                $batch->echoes[] = ['account' => $phoneId, 'message' => $message];
            }
        }
    }

    /**
     * `history`: el historial de la app (hasta 180 días; fase 0 = día 0 a 1, fase 1 = día 1 a 90, fase 2 = día 90 a
     * 180) en partes que pueden llegar desordenadas (`chunk_order`) con `progress` de 0 a 100. Cada hilo es un cliente
     * (`id` o `context.wa_id` = su teléfono, `context.user_id` = BSUID); un mensaje es del cliente si trae
     * `from_user_id` o si `from` no es el número del negocio. Si el negocio no compartió el historial llega el error
     * 2593109 sin hilos. Los adjuntos de las dos últimas semanas llegan aparte, en `value.messages` del mismo campo.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users
     *
     * @param  array<string, mixed>  $value
     */
    private function parseHistory(WebhookBatch $batch, array $value, ?string $phoneId): void
    {
        $business = self::digits($value['metadata']['display_phone_number'] ?? null);
        foreach ((array) ($value['messages'] ?? []) as $m) {
            $message = is_array($m) ? self::appMessage($m, $business !== null && self::digits($m['from'] ?? null) === $business, $m['from'] ?? null, $m['from_user_id'] ?? null, business: $business) : null;
            if ($message !== null) {
                $batch->historyMedia[] = ['account' => $phoneId, 'message' => $message];
            }
        }
        foreach ((array) ($value['history'] ?? []) as $chunk) {
            if (! is_array($chunk)) {
                continue;
            }
            $declined = false;
            foreach ((array) ($chunk['errors'] ?? []) as $error) {
                $declined = $declined || (is_array($error) && (string) ($error['code'] ?? '') === self::HISTORY_DECLINED);
            }
            $messages = [];
            foreach ((array) ($chunk['threads'] ?? []) as $thread) {
                if (! is_array($thread)) {
                    continue;
                }
                $context = is_array($thread['context'] ?? null) ? $thread['context'] : [];
                $phone = self::digits($thread['id'] ?? $context['wa_id'] ?? null);
                $username = is_scalar($context['username'] ?? null) ? mb_substr((string) $context['username'], 0, 100) : null;
                foreach ((array) ($thread['messages'] ?? []) as $m) {
                    if (! is_array($m)) {
                        continue;
                    }
                    $from = self::digits($m['from'] ?? null);
                    $outbound = ! isset($m['from_user_id']) && ($business !== null ? $from === $business : $from !== $phone);
                    $message = self::appMessage($m, $outbound, $phone, $context['user_id'] ?? null, $username, $business);
                    if ($message !== null) {
                        $messages[] = $message;
                    }
                }
            }
            $meta = is_array($chunk['metadata'] ?? null) ? $chunk['metadata'] : [];
            $int = fn (string $k): ?int => is_numeric($meta[$k] ?? null) ? (int) $meta[$k] : null;
            $batch->history[] = ['account' => $phoneId, 'phase' => $int('phase'), 'chunk' => $int('chunk_order'), 'progress' => $int('progress'), 'declined' => $declined, 'messages' => $messages];
        }
    }

    /**
     * `smb_app_state_sync`: los contactos de la app (al pedir la copia y con cada alta, cambio o baja después).
     * `phone_number` puede faltar; `full_name` y `first_name` faltan en una baja (`action = remove`).
     *
     * @param  array<string, mixed>  $value
     */
    private function parseStateSync(WebhookBatch $batch, array $value, ?string $phoneId): void
    {
        $contacts = [];
        foreach ((array) ($value['state_sync'] ?? []) as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'contact' || ! is_array($item['contact'] ?? null)) {
                continue;
            }
            $c = $item['contact'];
            $str = fn (string $k, int $max): ?string => is_scalar($c[$k] ?? null) && trim((string) $c[$k]) !== '' ? mb_substr(trim((string) $c[$k]), 0, $max) : null;
            $contacts[] = [
                'phone' => self::digits($c['phone_number'] ?? null),
                'user_id' => $str('user_id', 120),
                'full_name' => $str('full_name', 200),
                'first_name' => $str('first_name', 100),
                'action' => ($item['action'] ?? 'add') === 'remove' ? 'remove' : 'add',
            ];
        }
        if ($contacts !== []) {
            $batch->contacts[] = ['account' => $phoneId, 'contacts' => $contacts];
        }
    }

    /** @param array<string, mixed> $m */
    private static function appMessage(array $m, bool $outbound, mixed $phone, mixed $userId, ?string $profileName = null, mixed $business = null): ?BusinessAppMessage
    {
        $id = is_scalar($m['id'] ?? null) ? (string) $m['id'] : '';
        if ($id === '' || strlen($id) > 180) {
            return null;
        }
        $type = is_scalar($m['type'] ?? null) ? (string) $m['type'] : 'other';
        $content = is_array($m[$type] ?? null) ? $m[$type] : [];
        $target = null;
        $kind = $type;
        if ($type === 'edit' || $type === 'revoke') {
            // El mensaje editado trae el contenido nuevo en `edit.message`; la eliminación, solo el original.
            $target = is_scalar($content['original_message_id'] ?? null) ? (string) $content['original_message_id'] : null;
            $inner = is_array($content['message'] ?? null) ? $content['message'] : [];
            $kind = is_scalar($inner['type'] ?? null) ? (string) $inner['type'] : 'text';
            $content = $type === 'edit' && is_array($inner[$kind] ?? null) ? $inner[$kind] : [];
        }
        $text = match ($kind) {
            'text' => $content['body'] ?? null,
            'button' => $content['text'] ?? null,
            'interactive' => $content['button_reply']['title'] ?? $content['list_reply']['title'] ?? null,
            default => $content['caption'] ?? null,
        };
        $media = in_array($kind, ['image', 'audio', 'video', 'document', 'sticker'], true);
        [$quoted, $quotedFrom] = self::quoted($m['context'] ?? null, $business, $phone);

        return new BusinessAppMessage(
            $id,
            $outbound,
            self::digits($phone),
            is_scalar($userId) && (string) $userId !== '' ? mb_substr((string) $userId, 0, 120) : null,
            mb_substr($type, 0, 24),
            CarbonImmutable::createFromTimestamp(is_numeric($m['timestamp'] ?? null) ? (int) $m['timestamp'] : time()),
            is_string($text) && $text !== '' ? $text : null,
            $media && is_scalar($content['id'] ?? null) ? (string) $content['id'] : null,
            $media && is_scalar($content['mime_type'] ?? null) ? mb_substr((string) $content['mime_type'], 0, 100) : null,
            $target,
            $profileName,
            contextMessageId: $quoted,
            contextFrom: $quotedFrom,
        );
    }

    /** Solo los dígitos de un teléfono de Meta (vienen sin `+`), o null. */
    private static function digits(mixed $value): ?string
    {
        $digits = is_scalar($value) ? (string) preg_replace('/\D/', '', (string) $value) : '';

        return $digits !== '' && strlen($digits) <= 20 ? $digits : null;
    }

    /**
     * Trae las plantillas de la cuenta de WhatsApp de este número. Al terminar completa, las que ya no están en Meta quedan
     * `DELETED` (0.80.0): si alguien las borró allá, aquí dejan de ofrecerse.
     */
    public function syncTemplates(ChannelAccount $account): int
    {
        $waba = $account->credential('waba_id');
        $token = $account->credential('access_token');
        if ($waba === null || $token === null) {
            return 0;
        }
        $url = $this->url($waba.'/message_templates').'?'.http_build_query(['fields' => 'id,name,language,category,status,components,quality_score,rejected_reason', 'limit' => 100]);
        $since = now()->startOfSecond();
        $count = 0;
        for ($page = 0; $page < 20 && $url !== null; $page++) {
            $response = Http::withToken($token)->timeout(20)->acceptJson()->get($url);
            if (! $response->successful()) {
                throw new \RuntimeException($this->errorMessage($response));
            }
            foreach ((array) $response->json('data', []) as $tpl) {
                WaTemplate::query()->updateOrCreate(
                    ['channel_account_id' => $account->id, 'name' => (string) $tpl['name'], 'language' => (string) $tpl['language']],
                    [
                        'workspace_id' => $account->workspace_id,
                        'category' => strtoupper((string) ($tpl['category'] ?? 'MARKETING')),
                        'status' => strtoupper((string) ($tpl['status'] ?? 'PENDING')),
                        'quality' => isset($tpl['quality_score']['score']) ? (string) $tpl['quality_score']['score'] : null,
                        'components' => array_values((array) ($tpl['components'] ?? [])),
                        'meta_template_id' => isset($tpl['id']) ? (string) $tpl['id'] : null,
                        'rejected_reason' => isset($tpl['rejected_reason']) && $tpl['rejected_reason'] !== 'NONE' ? (string) $tpl['rejected_reason'] : null,
                        'synced_at' => now(),
                    ],
                );
                $count++;
            }
            $next = $response->json('paging.next');
            $url = is_string($next) ? $next : null;
        }
        if ($url === null) {
            // Las recién enviadas pueden tardar en salir en la lista: esas se quedan como están.
            WaTemplate::query()->where('channel_account_id', $account->id)->where('status', '!=', 'DELETED')->where('created_at', '<', $since->copy()->subHour())
                ->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<', $since))->get()
                ->each(fn (WaTemplate $gone) => $gone->forceFill(['status' => 'DELETED'])->save());
        }

        return $count;
    }

    /**
     * Envía una plantilla a revisión de Meta. Devuelve [meta_template_id, status].
     *
     * @return array{0: string|null, 1: string}
     */
    public function submitTemplate(ChannelAccount $account, WaTemplate $template): array
    {
        $response = Http::withToken((string) $account->credential('access_token'))->timeout(20)->acceptJson()
            ->post($this->url($account->credential('waba_id').'/message_templates'), [
                'name' => $template->name,
                'language' => $template->language,
                'category' => $template->category,
                'components' => MetaHeaderSample::forMeta($account, $template->components),
            ]);
        if (! $response->successful()) {
            throw new \RuntimeException($this->errorMessage($response));
        }

        return [is_scalar($response->json('id')) ? (string) $response->json('id') : null, strtoupper((string) ($response->json('status') ?? 'PENDING'))];
    }

    /**
     * Edita una plantilla ya enviada (vuelve a revisión).
     *
     * @param  list<array<string, mixed>>  $components
     */
    public function editTemplate(ChannelAccount $account, WaTemplate $template, array $components): void
    {
        if ($template->meta_template_id === null) {
            throw new \RuntimeException(__('La plantilla no tiene ID de Meta: sincroniza el número primero.'));
        }
        $response = Http::withToken((string) $account->credential('access_token'))->timeout(20)->acceptJson()
            ->post($this->url($template->meta_template_id), ['components' => MetaHeaderSample::forMeta($account, $components)]);
        if (! $response->successful()) {
            throw new \RuntimeException($this->errorMessage($response));
        }
    }

    /**
     * Borra **esa** plantilla en Meta (0.80.0): con `hsm_id`, porque solo con el nombre Meta borra todos sus idiomas. Si Meta
     * dice que no, se mira si todavía existe: la que ya no está cuenta como borrada; si sigue, se lanza el motivo de Meta.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/template-management
     */
    public function deleteTemplate(ChannelAccount $account, WaTemplate $template): void
    {
        $token = (string) $account->credential('access_token');
        $path = $this->url($account->credential('waba_id').'/message_templates');
        try {
            $id = $template->meta_template_id ?? $this->findTemplate($token, $path, $template, null);
            if ($id === null) {
                return;
            }
            $response = Http::withToken($token)->timeout(20)->acceptJson()->delete($path.'?'.http_build_query(['hsm_id' => $id, 'name' => $template->name]));
            if ($response->successful() && $response->json('success') !== false) {
                return;
            }
            $reason = $this->errorMessage($response);
            try {
                $alive = $this->findTemplate($token, $path, $template, $id) !== null;
            } catch (\RuntimeException) {
                $alive = true; // sin poder mirar, vale lo que respondió al borrarla
            }
        } catch (ConnectionException) {
            throw new \RuntimeException(__('No pudimos comunicarnos con Meta. Espera un momento y vuelve a intentar.'));
        }
        if ($alive) {
            throw new \RuntimeException($reason);
        }
    }

    /** El ID en Meta de una plantilla que sigue viva: por su ID o, si no se conoce, por el nombre y el idioma exactos. */
    private function findTemplate(string $token, string $path, WaTemplate $template, ?string $id): ?string
    {
        $response = Http::withToken($token)->timeout(15)->acceptJson()->get($path, ['name' => $template->name, 'fields' => 'id,name,language,status', 'limit' => 100]);
        if (! $response->successful()) {
            throw new \RuntimeException($this->errorMessage($response));
        }
        foreach ((array) $response->json('data', []) as $found) {
            $same = is_array($found) && ($id !== null ? (string) ($found['id'] ?? '') === $id
                : ($found['name'] ?? null) === $template->name && ($found['language'] ?? null) === $template->language);
            if ($same && ! in_array(strtoupper((string) ($found['status'] ?? '')), ['DELETED', 'PENDING_DELETION'], true)) {
                return (string) ($found['id'] ?? '') ?: null;
            }
        }

        return null;
    }

    /**
     * Número, nombre verificado, calidad y nivel de límite del número.
     *
     * @return array{display_phone_number: string|null, verified_name: string|null, quality_rating: string|null, messaging_limit_tier: string|null}
     */
    public function phoneInfo(ChannelAccount $account): array
    {
        // `messaging_limit_tier` está en desuso: el límite va en `whatsapp_business_manager_messaging_limit` (0.69.9). Si
        // Meta no reconoce ese campo (#100), se pregunta sin el límite: no se cae la conexión por un dato opcional.
        $fields = 'display_phone_number,verified_name,quality_rating';
        $get = fn (string $fields): Response => Http::withToken((string) $account->credential('access_token'))->timeout(15)->acceptJson()
            ->get($this->url((string) $account->credential('phone_number_id')), ['fields' => $fields]);
        try {
            $response = $get($fields.','.self::LIMIT_FIELD);
            if (! $response->successful() && $this->code($response) === '100') {
                $response = $get($fields);
            }
        } catch (ConnectionException) {
            throw new \RuntimeException(__('No pudimos comunicarnos con Meta. Espera un momento y vuelve a intentar.'));
        }
        if (! $response->successful()) {
            throw new \RuntimeException($this->errorMessage($response));
        }
        $str = fn (string $k) => is_scalar($response->json($k)) && (string) $response->json($k) !== '' ? (string) $response->json($k) : null;

        return [
            'display_phone_number' => $str('display_phone_number'),
            'verified_name' => $str('verified_name'),
            'quality_rating' => $str('quality_rating'),
            // Si Meta todavía manda el campo viejo (versiones anteriores de la API), también sirve.
            'messaging_limit_tier' => $str(self::LIMIT_FIELD) ?? $str('messaging_limit_tier'),
        ];
    }

    /**
     * Lo que Meta cobra por los mensajes entregados de un número, día por día, en la moneda de su cuenta de WhatsApp (0.80.0,
     * `pricing_analytics`: aproximado según Meta, y sin `cost` si la cuenta paga por medio de un socio).
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/analytics
     *
     * @return array{currency: string|null, days: list<array{middle: CarbonImmutable, messages: int, cost: float|null}>}
     */
    public function billed(ChannelAccount $account, string $phone, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $waba = $account->credential('waba_id');
        $token = $account->credential('access_token');
        if ($waba === null || $token === null) {
            throw new \RuntimeException(__('Este número no tiene guardado el acceso a su cuenta de WhatsApp.'));
        }
        $fields = 'currency,pricing_analytics.start('.$from->getTimestamp().').end('.$to->getTimestamp().').granularity(DAILY).phone_numbers(["'.$phone.'"])';
        try {
            $response = Http::withToken($token)->timeout(30)->acceptJson()->get($this->url($waba), ['fields' => $fields]);
        } catch (ConnectionException) {
            throw new \RuntimeException(__('No pudimos comunicarnos con Meta. Espera un momento y vuelve a intentar.'));
        }
        if (! $response->successful()) {
            throw new \RuntimeException($this->errorMessage($response));
        }
        $days = [];
        foreach ((array) $response->json('pricing_analytics.data', []) as $group) {
            foreach ((array) (is_array($group) ? ($group['data_points'] ?? []) : []) as $point) {
                if (is_array($point) && is_numeric($point['start'] ?? null) && is_numeric($point['end'] ?? null)) {
                    $days[] = [
                        'middle' => CarbonImmutable::createFromTimestamp(intdiv((int) $point['start'] + (int) $point['end'], 2)),
                        'messages' => (int) ($point['volume'] ?? 0),
                        'cost' => is_numeric($point['cost'] ?? null) ? (float) $point['cost'] : null,
                    ];
                }
            }
        }
        $currency = $response->json('currency');

        return ['currency' => is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null, 'days' => $days];
    }

    /**
     * ¿El número funciona ahora en la API de WhatsApp? (0.75.0, tras un cambio de celular.) La misma señal con la que se
     * decide al conectarlo (`AttachWhatsAppNumber::phones`); null si Meta no respondió.
     */
    public function liveOnApi(ChannelAccount $account): ?bool
    {
        try {
            $response = Http::withToken((string) $account->credential('access_token'))->timeout(15)->acceptJson()
                ->get($this->url((string) $account->credential('phone_number_id')), ['fields' => 'platform_type,status']);
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? $response->json('platform_type') === 'CLOUD_API' && in_array($response->json('status'), AttachWhatsAppNumber::LIVE_STATUSES, true) : null;
    }

    /**
     * ¿La cuenta puede enviar ahora? (0.77.0) `AVAILABLE`, `LIMITED` o `BLOCKED` (sin método de pago, restringida…); null si Meta
     * no respondió. https://developers.facebook.com/documentation/business-messaging/whatsapp/support/health-status
     */
    public function canSend(ChannelAccount $account): ?string
    {
        try {
            $response = Http::withToken((string) $account->credential('access_token'))->timeout(15)->acceptJson()
                ->get($this->url((string) $account->credential('phone_number_id')), ['fields' => 'health_status']);
        } catch (ConnectionException) {
            return null;
        }
        $status = $response->successful() ? $response->json('health_status.can_send_message') : null;

        return is_string($status) && $status !== '' ? strtoupper($status) : null;
    }

    /**
     * Estado, categoría y calidad de **una** plantilla en Meta (0.69.9): al desarchivarla vuelve a su estado de antes, y
     * si un envío dijo que la categoría no era la guardada. Devuelve false si Meta no respondió.
     */
    public function refreshTemplate(ChannelAccount $account, WaTemplate $template): bool
    {
        $token = $account->credential('access_token');
        if ($token === null || $template->meta_template_id === null) {
            return false;
        }
        $response = Http::withToken($token)->timeout(15)->acceptJson()
            ->get($this->url($template->meta_template_id), ['fields' => 'name,language,category,status,quality_score,rejected_reason']);
        if (! $response->successful() || ! is_scalar($response->json('status'))) {
            return false;
        }
        $reason = $response->json('rejected_reason');
        $template->forceFill(array_filter([
            'status' => strtoupper((string) $response->json('status')),
            'category' => self::category($response->json('category')),
            'quality' => is_scalar($response->json('quality_score.score')) ? (string) $response->json('quality_score.score') : null,
        ], fn ($v) => $v !== null) + [
            'rejected_reason' => is_scalar($reason) && $reason !== 'NONE' ? (string) $reason : null,
            'synced_at' => now(),
        ])->save();

        return true;
    }

    /** Tarifa de Meta por país y categoría; el servicio, gratis hasta el mensaje 1.000 del número en el mes (WaRates). */
    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): ?float
    {
        return WaRates::estimate($account, $country, $kind);
    }

    /**
     * WhatsApp oficial (Cloud API): plantillas aprobadas con encabezado de imagen, video o documento y botones de
     * enlace, llamada, código o respuesta rápida; botones de respuesta y listas dentro de la ventana de 24 h. La API
     * también manda archivos sueltos, ubicación y reacciones, pero el hub todavía no los usa.
     */
    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            official: true, marketing: true, templates: true, freeText: true, buttons: true, lists: true,
            templateButtons: true, templateMediaHeader: true, media: ['image', 'video', 'document', 'audio'], location: true, contactCard: false, reactions: false,
            window24h: true, maxText: 4096, ratePerSecond: (int) config('igr-messaging.meta.rate_per_second', 50), replies: true,
            forms: true, carousel: true, maxCaption: self::MAX_CAPTION,
        );
    }

    private function url(string $path): string
    {
        return rtrim((string) config('igr-messaging.meta.graph_url'), '/').'/'.config('igr-messaging.meta.graph_version').'/'.ltrim($path, '/');
    }

    private function error(Response $response, string $path = 'messages'): SendResult
    {
        $code = $this->code($response);
        // `134102` llega con un 500 pero es de la cuenta (no puede usar la API de marketing): no se arregla reintentando.
        $retryable = ($response->serverError() && $code !== '134102') || $response->status() === 429 || in_array($code, self::RETRYABLE, true)
            || ($path === 'marketing_messages' && in_array($code, self::MARKETING_RETRYABLE, true));

        // 100 con subcódigo 33: el número ya no existe en esa cuenta o el token no lo alcanza (0.77.0). Los demás 100 son del mensaje.
        $gone = $code === '100' && (int) $response->json('error.error_subcode') === 33;

        return SendResult::failed($this->errorMessage($response), $code, $retryable, $gone ? ChannelFault::NUMBER : null);
    }

    /** El código de error de Meta, o el estado HTTP si no viene. */
    private function code(Response $response): string
    {
        $code = $response->json('error.code');

        return is_scalar($code) ? (string) $code : (string) $response->status();
    }

    /**
     * Lo que Meta escribió para la persona (`error_user_msg`, 0.85.0) o, si no viene, su mensaje técnico, que en una plantilla suele decir
     * solo «Invalid parameter».
     */
    private function errorMessage(Response $response): string
    {
        $message = $response->json('error.error_user_msg') ?: $response->json('error.message');

        return self::reason(is_string($message) ? $message : __('Meta respondió :status', ['status' => $response->status()]), $response->json('error.error_data.details'));
    }

    /**
     * El motivo de Meta con su detalle (`error_data.details`), que es lo que dice qué corregir (0.81.0). Sin teléfonos,
     * correos ni tokens, porque a veces repite el número de la persona, y con el largo de `messages.failed_reason`.
     */
    private static function reason(mixed $title, mixed $details): string
    {
        $title = is_string($title) ? trim($title) : '';
        $details = is_string($details) ? trim($details) : '';

        return mb_substr(Pii::scrub($details === '' || $details === $title ? $title : ($title === '' ? $details : $title.' — '.$details)), 0, 500);
    }
}
