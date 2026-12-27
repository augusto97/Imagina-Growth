<?php

declare(strict_types=1);

namespace App\Domain\Notices\Data;

/**
 * Un aviso al equipo (lote 0.4.0, `NotifyTeam`): qué pasó, a quién le toca y dónde verlo. Viaja cifrado en la cola
 * (puede llevar el nombre del contacto).
 */
final class TeamNotice
{
    /**
     * @param  string  $kind  appointment.booked | appointment.rescheduled | appointment.cancelled | appointment.confirmed | appointment.reassigned (0.78.0) | lead.new | lead.hot | lead.qualified | lead.ai_stage (0.46.0) | conversation.assigned | conversation.handoff | connection.alert | agent.questions | agent.knowledge | agent.notify | inbox.payment_receipt | conversation.no_reply | agent.review | agent.review_expired (0.22.0) | conversation.reminder | conversation.scheduled_failed (0.32.0) | conversation.team_queue (0.39.0) | conversation.identity_verified (0.90.0) | order.action_failed (0.48.0) | payment.received (0.51.0) | payment.refunded (0.69.9) | ai.budget (0.77.0) | campaign.held | campaign.ready (0.77.0) | comment.waiting (0.78.0) | conversation.task_ended | appointment.unplaced | payment.duplicate (0.79.0) | payment.short (0.81.0) | lead.recovered (0.80.0) | appointment.calendar_moved | appointment.calendar_deleted (0.80.0) | package.review (0.83.0) | payment.links_open (0.84.0) | flow.template_down | flow.webhook_down (0.84.0) | flow.stopped (0.89.0) | conversation.undelivered (0.84.0) | agent.question (0.87.0: la IA le pregunta algo al equipo) | agent.order_news (0.87.0: un pedido del que la IA quedó de avisar y ella no puede) | agent.action_down | agent.action_back (0.87.0) | conversation.status_changed | conversation.marked_absent | conversation.assigned_many | conversation.passed_on | conversation.queue_waiting | conversation.bulk_interrupted (0.88.0) | conversation.mentioned (0.88.0: lo nombraron con «@» en una nota) | brief.requested (0.89.0) | agent.app_login | agent.app_down | agent.app_back | agent.app_changed (0.90.0: otra app conectada al agente) | conversation.held_failed | conversation.file_erased | conversation.quality_comment | conversation.quality_reply | conversation.quality_recheck | conversation.quality_rechecked (0.88.0) | privacy.sheet_rows (0.90.0) | quote.viewed | quote.accepted | quote.declined | quote.expiring | quote.renew | quote.paid_anyway | quote.pay_failed | quote.no_code (0.92.0) | campaign.pace_waiting | campaign.pace_late (0.93.0: por tandas, espera a los chats o se le acabó el tiempo) | campaign.plain_blocked | campaign.plain_expired (0.94.0: Meta no deja salir el mensaje sin cupón) | campaign.approval_asked | campaign.approval_reminder | campaign.approval_approved | campaign.approval_changes | campaign.approval_expired | campaign.approval_outdated (0.94.0) | payment.bank | payment.bank_teach | payment.bank_auto_off (0.96.0: un pago que avisó el banco, uno que no se sabe leer, y dejó de confirmar solo) | product_feed.failing | product_feed.question (0.95.0: el archivo de productos de una web no abre, o trae algo que hay que contestar)
     * @param  string  $group  appointments | leads | conversations | cases (0.91.0) | campaigns (0.94.0) | connections (NoticePreferences::GROUPS)
     * @param  string|null  $path  ruta dentro del espacio de trabajo (sin `/w/ws_…/`), p. ej. `agenda?fecha=2026-11-27&cita=ap_…`
     * @param  string  $dedupe  clave única del aviso: una persona lo recibe una sola vez aunque el trabajo se repita
     * @param  string|null  $logEvent  evento de `notice_log` (null: no se registra en la sección «Avisos»)
     * @param  list<string>  $userIds  personas a las que les toca por asignación (siempre se consideran)
     * @param  list<array{name: string, email: string}>  $emails  personas sin usuario del panel (solo correo)
     * @param  list<array{action: string, title: string}>  $pushActions  botones del aviso del navegador (0.22.0: «Revisar»)
     * @param  string|null  $quoteChat  el chat (`conversations.id`) del que el aviso del celular agrega lo último que escribió el
     *                                  cliente (0.77.0). Se lee al entregarlo: ni se guarda en la campana ni va en el correo
     * @param  bool  $privateBody  el cuerpo repite algo que dijo o mandó el cliente: no sale en el celular de quien apagó
     *                             «Mostrar el mensaje en el aviso»
     * @param  bool  $always  queda en la campana aunque la persona haya apagado ese grupo (0.88.0): le habla a ella y no se puede perder
     * @param  array{url: string, label: string}|null  $mailLink  a dónde lleva el botón del correo, si no es a `path` (0.94.0): el enlace para
     *                                                            aprobar abre sin entrar a la app. No se guarda en la campana
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $group,
        public readonly string $title,
        public readonly ?string $body,
        public readonly ?string $path,
        public readonly string $dedupe,
        public readonly ?string $subjectType = null,
        public readonly ?string $subjectId = null,
        public readonly ?string $logEvent = null,
        public readonly array $userIds = [],
        public readonly array $emails = [],
        public readonly ?string $excludeUserId = null,
        public readonly ?string $contactId = null,
        public readonly array $pushActions = [],
        public readonly ?string $quoteChat = null,
        public readonly bool $privateBody = false,
        public readonly bool $always = false,
        public readonly ?array $mailLink = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            kind: (string) $a['kind'], group: (string) $a['group'], title: (string) $a['title'],
            body: isset($a['body']) ? (string) $a['body'] : null, path: isset($a['path']) ? (string) $a['path'] : null,
            dedupe: (string) $a['dedupe'], subjectType: isset($a['subjectType']) ? (string) $a['subjectType'] : null,
            subjectId: isset($a['subjectId']) ? (string) $a['subjectId'] : null, logEvent: isset($a['logEvent']) ? (string) $a['logEvent'] : null,
            userIds: array_values(array_map('strval', (array) ($a['userIds'] ?? []))),
            emails: array_values(array_filter(array_map(
                fn ($e) => is_array($e) && isset($e['email']) ? ['name' => (string) ($e['name'] ?? ''), 'email' => (string) $e['email']] : null,
                (array) ($a['emails'] ?? []),
            ))),
            excludeUserId: isset($a['excludeUserId']) ? (string) $a['excludeUserId'] : null,
            contactId: isset($a['contactId']) ? (string) $a['contactId'] : null,
            pushActions: array_values(array_filter(array_map(
                fn ($b) => is_array($b) && isset($b['action'], $b['title']) ? ['action' => (string) $b['action'], 'title' => (string) $b['title']] : null,
                (array) ($a['pushActions'] ?? []),
            ))),
            quoteChat: isset($a['quoteChat']) ? (string) $a['quoteChat'] : null,
            privateBody: ($a['privateBody'] ?? false) === true,
            always: ($a['always'] ?? false) === true,
            mailLink: isset($a['mailLink']['url'], $a['mailLink']['label']) ? ['url' => (string) $a['mailLink']['url'], 'label' => (string) $a['mailLink']['label']] : null,
        );
    }
}
