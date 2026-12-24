<?php

declare(strict_types=1);

namespace App\Domain\Flows\Graph;

/**
 * Catálogo de nodos de modulos.md M09. Cada tipo dice su categoría y las ramas
 * de salida que acepta (`null` es la salida normal). `dynamic` = las ramas salen
 * de la configuración (variantes A/B, canales). «Cupón» tiene una más con «Solo para quien lo necesita» (`NOT_NEEDED`). Ya no quedan
 * nodos bloqueados.
 */
final class NodeTypes
{
    public const TRIGGER = 'trigger';

    public const WAIT = 'wait';

    public const WAIT_EVENT = 'wait_event';

    public const CONDITION = 'condition';

    public const AB_SPLIT = 'ab_split';

    public const CHANNEL_SPLIT = 'channel_split';

    public const SEND_WHATSAPP = 'send_whatsapp';

    public const SEND_EMAIL = 'send_email';

    public const SEND_SMS = 'send_sms';

    public const COUPON = 'coupon';

    public const TAG = 'tag';

    public const UPDATE_ATTRIBUTE = 'update_attribute';

    public const NOTIFY_TEAM = 'notify_team';

    public const WEBHOOK = 'webhook';

    public const EXIT = 'exit';

    public const GIVE_POINTS = 'give_points';

    public const GIVE_WALLET = 'give_wallet';

    public const ASSIGN_AGENT = 'assign_agent';

    public const LEAD_STAGE = 'lead_stage';

    public const CRM_TASK = 'crm_task';

    public const LEAD_FOLLOWUP = 'lead_followup';

    public const AI_REACTIVATE = 'ai_reactivate';

    /** «Responder en el chat» (0.53.0): servicio en el chat donde la persona escribió. */
    public const CHAT_REPLY = 'chat_reply';

    /** «Enviar un formulario» (0.81.0): agendar, cotizar o calificar en el chat de WhatsApp abierto de la persona. */
    public const CHAT_FORM = 'chat_form';

    /** «Aviso del navegador» (0.57.0): push web a la suscripción de la persona; sin una, sigue sin frenar el flujo. */
    public const SEND_PUSH = 'send_push';

    /** Lo que le hace a un chat (0.93.0, `ChatStepHandler`): cerrarlo, dejarlo en espera, etiquetarlo, anotarle algo y prender o pausar la IA. */
    public const CHAT_CLOSE = 'chat_close';

    public const CHAT_PENDING = 'chat_pending';

    public const CHAT_LABEL = 'chat_label';

    public const CHAT_NOTE = 'chat_note';

    public const CHAT_AI = 'chat_ai';

    public const CHAT_STEPS = [self::CHAT_CLOSE, self::CHAT_PENDING, self::CHAT_LABEL, self::CHAT_NOTE, self::CHAT_AI];

    /** @var array<string, array{category: string, branches: list<string|null>|'dynamic'}> */
    public const TYPES = [
        self::TRIGGER => ['category' => 'trigger', 'branches' => [null]],
        self::WAIT => ['category' => 'wait', 'branches' => [null]],
        self::WAIT_EVENT => ['category' => 'wait', 'branches' => ['event', 'timeout']],
        self::CONDITION => ['category' => 'logic', 'branches' => ['yes', 'no']],
        self::AB_SPLIT => ['category' => 'logic', 'branches' => 'dynamic'],
        self::CHANNEL_SPLIT => ['category' => 'logic', 'branches' => 'dynamic'],
        self::SEND_WHATSAPP => ['category' => 'action', 'branches' => [null, 'failed']],
        self::SEND_EMAIL => ['category' => 'action', 'branches' => [null, 'failed']],
        self::SEND_SMS => ['category' => 'action', 'branches' => [null, 'failed']],
        self::COUPON => ['category' => 'action', 'branches' => [null, 'failed']],
        self::TAG => ['category' => 'action', 'branches' => [null]],
        self::UPDATE_ATTRIBUTE => ['category' => 'action', 'branches' => [null]],
        self::NOTIFY_TEAM => ['category' => 'action', 'branches' => [null, 'failed']],
        self::WEBHOOK => ['category' => 'action', 'branches' => [null, 'failed']],
        self::EXIT => ['category' => 'control', 'branches' => []],
        // Fidelización (M13): dar puntos o saldo a favor.
        self::GIVE_POINTS => ['category' => 'action', 'branches' => [null]],
        self::GIVE_WALLET => ['category' => 'action', 'branches' => [null]],
        // Leads y bandeja (M18, M11): asignar a una persona, mover la etapa del lead, crear una tarea
        // para «Hoy» y el seguimiento con IA del lead (flujo 18).
        self::ASSIGN_AGENT => ['category' => 'action', 'branches' => [null, 'failed']],
        self::LEAD_STAGE => ['category' => 'action', 'branches' => [null, 'failed']],
        self::CRM_TASK => ['category' => 'action', 'branches' => [null]],
        self::LEAD_FOLLOWUP => ['category' => 'action', 'branches' => [null, 'failed']],
        // «Reactivar con IA» (auditoría §5.1 función 7): mensaje según la última conversación y las compras.
        self::AI_REACTIVATE => ['category' => 'action', 'branches' => [null, 'failed']],
        self::CHAT_REPLY => ['category' => 'action', 'branches' => [null, 'failed']],
        self::CHAT_FORM => ['category' => 'action', 'branches' => [null, 'failed']],
        self::SEND_PUSH => ['category' => 'action', 'branches' => [null, 'failed']],
        // El chat (0.93.0): una sola salida; si no se puede, no hace nada, lo dice en el recorrido y sigue.
        self::CHAT_CLOSE => ['category' => 'action', 'branches' => [null]],
        self::CHAT_PENDING => ['category' => 'action', 'branches' => [null]],
        self::CHAT_LABEL => ['category' => 'action', 'branches' => [null]],
        self::CHAT_NOTE => ['category' => 'action', 'branches' => [null]],
        self::CHAT_AI => ['category' => 'action', 'branches' => [null]],
    ];

    /** Nodos de espera: un ciclo solo es válido si pasa por uno. */
    public const WAITS = [self::WAIT, self::WAIT_EVENT];

    /** Nodos de envío y su canal. El push (0.57.0) no usa plantilla: lleva su título y su texto (`TEMPLATE_SENDS`). */
    public const SENDS = [self::SEND_WHATSAPP => 'whatsapp', self::SEND_EMAIL => 'email', self::SEND_SMS => 'sms', self::SEND_PUSH => 'push'];

    /** Los nodos de envío con plantilla. */
    public const TEMPLATE_SENDS = [self::SEND_WHATSAPP, self::SEND_EMAIL, self::SEND_SMS];

    public const CHANNELS = ['whatsapp', 'email', 'sms'];

    public const AB_KEYS = ['a', 'b', 'c', 'd'];

    /** «Cupón» solo para quien lo necesita (0.94.0): la salida de quien compra sin descuento. Está solo con `only_if_needed`. */
    public const NOT_NEEDED = 'not_needed';

    public static function exists(string $type): bool
    {
        return isset(self::TYPES[$type]);
    }

    /**
     * Ramas válidas para un nodo (con su configuración, para las dinámicas).
     *
     * @param  array<string, mixed>  $config
     * @return list<string|null>
     */
    public static function branches(string $type, array $config): array
    {
        $branches = self::TYPES[$type]['branches'] ?? [];
        if ($branches !== 'dynamic') {
            return $type === self::COUPON && ($config['only_if_needed'] ?? false) === true ? [...$branches, self::NOT_NEEDED] : $branches;
        }
        if ($type === self::AB_SPLIT) {
            return array_values(array_map(fn ($v) => (string) ($v['key'] ?? ''), (array) ($config['variants'] ?? [])));
        }

        // channel_split: un canal por rama, más «none» si ninguno está disponible.
        return [...array_values(array_map('strval', (array) ($config['channels'] ?? []))), 'none'];
    }

    public static function channelOf(string $type): ?string
    {
        return self::SENDS[$type] ?? null;
    }
}
