<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\FollowUp;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Lo que logró el seguimiento automático (0.73.0): cuántos mensajes salieron, en cuántos chats, cuántas personas
 * respondieron y cuánto compraron en los `DAYS` días siguientes. Las ventas son las de conversaciones de `MoneyGenerated`
 * (la cifra del Inicio): aquí solo se dice cuáles pasaron después de un seguimiento, no se suma otra vez.
 */
final class FollowUpResults
{
    /** Hasta cuántos días después cuenta una respuesta o una compra. */
    public const DAYS = 7;

    /** Chats que se revisan como máximo en un periodo. */
    private const LIMIT = 5000;

    public function __construct(private readonly MoneyGenerated $money) {}

    /** @return array{sent: int, chats: int, replied: int, reply_rate: float|null, orders: int, revenue: string, currency: string} */
    public function handle(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = ConversationEvent::query()->toBase()->join('conversations as c', 'c.id', '=', 'conversation_events.conversation_id')
            ->where('conversation_events.kind', FollowUpPlan::SENT)->whereBetween('conversation_events.created_at', [$from, $to])
            ->whereNotIn('c.contact_id', ContactRelationship::nonBusinessIds())
            ->groupBy('c.id', 'c.contact_id')->orderByRaw('max(conversation_events.created_at) desc')->limit(self::LIMIT)
            ->get(['c.id', 'c.contact_id', ...array_map(fn (string $sql) => ConversationEvent::query()->raw($sql), ['count(*) as sent', 'min(conversation_events.created_at) as first_at', 'max(conversation_events.created_at) as last_at'])]);
        $sent = 0;
        /** @var array<string, array{first: CarbonImmutable, last: CarbonImmutable}> $people */
        $people = [];
        foreach ($rows as $r) {
            $sent += (int) $r->sent;
            [$first, $last] = [CarbonImmutable::parse((string) $r->first_at, 'UTC'), CarbonImmutable::parse((string) $r->last_at, 'UTC')->addDays(self::DAYS)];
            $known = $people[(string) $r->contact_id] ?? null;
            $people[(string) $r->contact_id] = ['first' => $known !== null ? $known['first']->min($first) : $first, 'last' => $known !== null ? $known['last']->max($last) : $last];
        }
        $replied = [];
        foreach (array_chunk(array_keys($people), 500) as $ids) {
            $inbound = Message::query()->toBase()->whereIn('contact_id', $ids)->where('direction', 'in')->where('created_at', '>', $from)->orderBy('created_at')->get(['contact_id', 'created_at']);
            foreach ($inbound as $m) {
                $person = $people[(string) $m->contact_id];
                $at = CarbonImmutable::parse((string) $m->created_at, 'UTC');
                if ($at->greaterThan($person['first']) && $at->lessThanOrEqualTo($person['last'])) {
                    $replied[(string) $m->contact_id] = true;
                }
            }
        }
        [$orders, $revenue] = [0, '0'];
        if ($people !== []) {
            foreach ($this->money->listSales($workspace, $from, $to->addSecond(), 'conversations', self::LIMIT)['rows'] as $sale) {
                $person = $people[(string) $sale['contact_id']] ?? null;
                $at = $sale['at'] !== null ? CarbonImmutable::parse($sale['at']) : null;
                if ($person !== null && $at !== null && $at->greaterThan($person['first']) && $at->lessThanOrEqualTo($person['last'])) {
                    $orders++;
                    $revenue = bcadd($revenue, is_numeric($sale['amount']) ? $sale['amount'] : '0', 2);
                }
            }
        }

        return [
            'sent' => $sent, 'chats' => count($rows), 'replied' => count($replied),
            'reply_rate' => $people !== [] ? round(count($replied) / count($people), 4) : null,
            'orders' => $orders, 'revenue' => bcadd($revenue, '0', 2), 'currency' => (string) $workspace->currency,
        ];
    }

    /** Chats abiertos en los que lo último lo escribimos nosotros en los últimos días y el cliente no ha respondido. */
    public static function waiting(): int
    {
        return Conversation::query()->where('status', 'open')
            ->whereBetween('last_outbound_at', [now()->subDays(self::DAYS), now()->subHours(4)])
            ->where(fn ($q) => $q->whereNull('last_inbound_at')->orWhereColumn('last_inbound_at', '<', 'last_outbound_at'))
            ->whereNotIn('contact_id', ContactRelationship::idsWithout('ai'))->count();
    }

    /**
     * Con qué cuenta el negocio para escribir después de las 24 horas (la pantalla dice lo que falta).
     *
     * @return array{official: bool, unofficial: bool, template: bool, email: bool}
     */
    public static function channels(string $workspaceId): array
    {
        $active = ChannelAccount::query()->sends()->whereIn('status', ChannelAccount::CONNECTED)->get();
        $whatsapp = $active->filter(fn (ChannelAccount $a) => $a->channel === Channel::WhatsApp);

        return [
            'official' => $whatsapp->contains(fn (ChannelAccount $a) => ! $a->isUnofficial()),
            'unofficial' => $whatsapp->contains(fn (ChannelAccount $a) => $a->isUnofficial()),
            'template' => FollowUpRoute::template($workspaceId) !== null,
            'email' => $active->contains(fn (ChannelAccount $a) => $a->channel === Channel::Email),
        ];
    }
}
