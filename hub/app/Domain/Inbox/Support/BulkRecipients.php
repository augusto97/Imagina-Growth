<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Actions\BulkChats;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Incidents\IncidentChats;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;

/**
 * A quién le llega una respuesta rápida que se manda a varios chats y a quién no, con el motivo (0.88.0, docs/diseno/equipo-en-orden.md
 * §2.3). Se pregunta antes de enviar, para decirlo, y otra vez justo antes de cada mensaje.
 *
 * Es para quien está esperando y escribió en las últimas 24 horas. Esperar es lo mismo que en la bandeja (`WaitingChats`): escribió de último,
 * o la IA lo pasó a una persona o le preguntó algo al equipo y nadie ha contestado, aunque ella le haya dicho algo después. Las 24 horas valen
 * para todos los canales con ventana y también para un WhatsApp no oficial, que no la tiene pero cierra los números que escriben mucho a quien
 * no está hablando. Para lo demás están las plantillas (una por una) y Campañas.
 *
 * Si alguien del equipo le acaba de escribir y todavía lo puede deshacer (`HeldSends`), cuenta como que ya le escribieron.
 */
final class BulkRecipients
{
    /** Los motivos en el orden en que se dicen. */
    public const REASONS = ['window', 'answered', 'closed', 'review', 'taken', 'blocked', 'channel', 'file', 'file_gone', 'empty', 'text', 'gone', 'stopped', 'late', 'failed'];

    public function __construct(private readonly InboxQuery $query, private readonly DriverRegistry $drivers) {}

    /**
     * Los chats en el orden en que se eligieron, cada uno con su motivo si no le llega.
     *
     * @param  list<string>  $conversations  ids públicos
     * @param  array<string, string|null>  $seen  a quién veía asignado cada chat quien los eligió
     * @return array{chats: array<string, Conversation>, why: array<string, string|null>, accounts: array<string, ChannelAccount>} `why`, por id público
     */
    public function sort(string $userId, bool $seesAll, QuickReply $reply, array $conversations, array $seen): array
    {
        $ids = [];
        foreach (array_unique($conversations) as $publicId) {
            $ids[$publicId] = PrefixedId::decode(Conversation::ID_PREFIX, $publicId);
        }
        $chats = $this->query->visible(Conversation::query(), $userId, $seesAll)->whereIn('id', array_values(array_filter($ids)))->get()->keyBy('id')->all();
        $accounts = ChannelAccount::query()->whereIn('id', array_values(array_unique(array_map(fn (Conversation $c): string => $c->channel_account_id, $chats))))->get()->keyBy('id')->all();
        $gone = array_values(array_filter($ids, fn (?string $id): bool => $id !== null && ! isset($chats[$id])));
        $taken = $gone === [] || $seesAll ? [] : Conversation::query()->whereIn('id', $gone)->whereIn('team_id', InboxTeam::idsOf($userId))->whereNotNull('assignee_id')->pluck('id')->all();
        $asks = WaitingChats::askingAmong(WaitingChats::asking([$reply->workspace_id]), array_map(strval(...), array_keys($chats)));
        // Los que escriben por un problema (0.93.0) esperan la solución, aunque la IA ya les haya dicho algo.
        $asks = $reply->incident !== null ? [...$asks, ...IncidentChats::waiting($reply->incident, array_values(array_map(strval(...), array_keys($chats))))] : $asks;
        $writing = HeldSends::pendingAmong(array_map(strval(...), array_keys($chats)));
        $why = [];
        foreach ($ids as $publicId => $id) {
            $c = $id !== null ? $chats[$id] ?? null : null;
            $why[$publicId] = $c === null ? (in_array($id, $taken, true) ? 'taken' : 'gone') : $this->why($c, $accounts[$c->channel_account_id] ?? null, $reply, $seen, $userId, in_array($c->id, $asks, true), in_array($c->id, $writing, true));
        }

        return ['chats' => $chats, 'why' => $why, 'accounts' => $accounts];
    }

    /**
     * Por qué no se le escribe a este chat, o null si se le puede escribir.
     *
     * @param  array<string, string|null>  $seen
     * @param  bool  $asks  la IA le preguntó algo al equipo sobre este chat, o escribió por un problema de muchos, y nadie ha contestado
     * @param  bool  $writing  alguien del equipo le acaba de escribir y sale en unos segundos
     */
    private function why(Conversation $c, ?ChannelAccount $account, QuickReply $reply, array $seen, string $userId, bool $asks, bool $writing): ?string
    {
        return match (true) {
            $c->status === 'closed' => 'closed',
            $c->isBlocked() => 'blocked',
            $c->ai_hold === 'review' => 'review',
            BulkChats::takenBySomeone($c, $seen, $userId) => 'taken',
            $writing || (! $asks && ! self::waits($c)) => 'answered',
            ! self::open($c, $account) => 'window',
            $account === null || ! $account->acceptsSends() => 'channel',
            $reply->attachment !== null && ! $this->drivers->capabilitiesOf($account)->sends((string) ($reply->attachment['kind'] ?? '')) => 'file',
            default => null,
        };
    }

    /** ¿Espera a alguien? Con el chat ya en manos de una persona (`handoff`), sí hasta que le escriban, aunque la IA le siga contestando. */
    private static function waits(Conversation $c): bool
    {
        return $c->awaiting_since !== null || $c->ai_hold === 'handoff'
            || ($c->last_inbound_at !== null && ($c->last_outbound_at === null || $c->last_inbound_at->greaterThan($c->last_outbound_at)));
    }

    private static function open(Conversation $c, ?ChannelAccount $account): bool
    {
        $channel = $account->channel ?? Channel::WhatsApp;
        if ($channel->hasNoWindow()) {
            return true; // el chat de la web: lo lee cuando vuelve a la página
        }

        return ConversationWindow::state($channel, $c->window_expires_at, $c->last_inbound_at, unofficial: $account?->isUnofficial() ?? false) === ConversationWindow::OPEN
            && ($account === null || ! $account->isUnofficial() || ($c->last_inbound_at !== null && $c->last_inbound_at->greaterThan(CarbonImmutable::now()->subDay())));
    }

    /** El motivo en palabras, para decirlo después de «3 no: ». `$detail`: lo que contestó el envío, si lo dijo con sus palabras. */
    public static function words(string $reason, int $count, ?string $detail = null, ?Channel $channel = null): string
    {
        return match ($reason) {
            'window' => trans_choice('{1} pasaron más de 24 horas desde que escribió|[2,*] pasaron más de 24 horas desde que escribieron', $count),
            'answered' => trans_choice('{1} ya le escribieron y no ha contestado|[2,*] ya les escribieron y no han contestado', $count),
            'closed' => trans_choice('{1} está cerrado|[2,*] están cerrados', $count),
            'review' => trans_choice('{1} espera que apruebes una respuesta de la IA|[2,*] esperan que apruebes una respuesta de la IA', $count),
            'taken' => trans_choice('{1} lo tomó otra persona|[2,*] los tomaron otras personas', $count),
            'blocked' => trans_choice('{1} está bloqueado|[2,*] están bloqueados', $count),
            'channel' => trans_choice('{1} su número o cuenta está en pausa o sin conexión|[2,*] su número o cuenta está en pausa o sin conexión', $count),
            'file' => trans_choice('{1} ese canal no recibe el archivo de la respuesta|[2,*] su canal no recibe el archivo de la respuesta', $count),
            'file_gone' => (string) __('el archivo de la respuesta ya no está'),
            'empty' => trans_choice('{1} sin sus datos el mensaje queda vacío|[2,*] sin sus datos el mensaje queda vacío', $count),
            'gone' => trans_choice('{1} ya no está en tu bandeja|[2,*] ya no están en tu bandeja', $count),
            'stopped' => trans_choice('{1} lo paraste antes|[2,*] lo paraste antes', $count),
            'late' => (string) __('el envío se interrumpió antes'),
            'text', 'undelivered' => self::inline((string) $detail),
            'denied' => self::inline(InboxController::denied((string) $detail, $channel)),
            default => trans_choice('{1} no se pudo enviar: escríbele desde su chat|[2,*] no se pudo enviar: escríbeles desde su chat', $count),
        };
    }

    /** Una frase que va después de «3 no: »: sin el punto y en minúscula, salvo que empiece por una marca. */
    private static function inline(string $text): string
    {
        $text = rtrim(trim($text), '.');

        return preg_match('/^(WhatsApp|Meta|Messenger|Instagram)\b/u', $text) === 1 ? $text : mb_lcfirst($text);
    }
}
