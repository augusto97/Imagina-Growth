<?php

declare(strict_types=1);

namespace App\Domain\Notices\Support;

use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Un aviso del equipo como lo muestra el celular (0.77.0): el mismo título de la campana, qué pasó y, si es de un chat, lo
 * último que escribió el cliente. Al tocarlo abre justo eso.
 */
final class TeamPush
{
    public static function for(Workspace $workspace, TeamNotice $notice, string $userId): PushMessage
    {
        $shows = InboxAlerts::showsMessage($workspace, $userId);
        $chat = $notice->quoteChat !== null ? Conversation::query()->find($notice->quoteChat) : null;
        $quote = $chat !== null && $shows && InboxAlerts::canSee($workspace, $chat, $userId) ? ChatPreview::lastLine($chat) : null;
        $body = implode(' · ', array_filter([$notice->privateBody && ! $shows ? null : $notice->body, $quote !== null ? '«'.$quote.'»' : null],
            fn (?string $v) => $v !== null && trim($v) !== ''));

        return new PushMessage(
            title: $notice->title,
            // Solo la ruta: el service worker no abre direcciones completas y mandaba al inicio en vez de al chat o la cita.
            url: '/w/'.$workspace->publicId().($notice->path !== null ? '/'.ltrim($notice->path, '/') : ''),
            body: $body !== '' ? $body : null,
            tag: self::tag($notice),
            actions: $notice->pushActions,
        );
    }

    /**
     * Lo del mismo chat, cita, lead, caso o cotización se reemplaza (la cita movida tapa la nueva); lo demás (un pago, un comprobante) queda
     * cada uno por su lado, para que un mensaje nuevo no lo borre.
     */
    private static function tag(TeamNotice $notice): string
    {
        if ($notice->quoteChat !== null) {
            return InboxAlerts::tag($notice->quoteChat);
        }
        if ($notice->kind === 'agent.question' && $notice->subjectId !== null) {
            return InboxAlerts::questionTag($notice->subjectId);
        }

        return in_array($notice->subjectType, ['appointment', 'lead', 'case', 'sales_quote'], true) && $notice->subjectId !== null
            ? $notice->subjectType.'-'.$notice->subjectId : 'aviso-'.substr(sha1($notice->dedupe), 0, 24);
    }
}
