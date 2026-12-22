<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Contacts\Support\ContactTables;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\LiveRunHint;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Referrals\Models\Referral;
use App\Domain\Segments\Models\Segment;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Pasa al perfil que queda todo lo que tenía el absorbido (0.75.0, `ContactTables` decide tabla por tabla) y sabe
 * devolverlo. Lo usan `MergeContacts`, `RevertContactMerge` y la reparación de las uniones de antes
 * (`igr:contacts:repair-merges`): correrlo otra vez con la misma pareja solo pasa lo que falte. Va dentro de la
 * transacción de quien lo llama y con el espacio de trabajo activo.
 */
final class MoveContactData
{
    private const CHUNK = 500;

    public function __construct(private readonly DatabaseLoyaltyLedger $ledger) {}

    /**
     * @return array{moved: array<string, list<string>>, dropped: array<string, list<array<string, mixed>>>, friend_of: list<string>, segments: list<string>, chats: list<array<string, mixed>>}
     */
    public function handle(string $workspaceId, string $winnerId, string $loserId): array
    {
        $this->endRepeatedRuns($workspaceId, $winnerId, $loserId);
        $moved = [];
        $dropped = [];
        foreach (ContactTables::MOVE as $table) {
            $ids = array_values($this->rows($table, $workspaceId, $loserId, $winnerId)->pluck('id')->map(fn ($v) => (string) $v)->all());
            if ($ids !== []) {
                $this->repoint($table, $ids, $winnerId);
                $moved[$table] = $ids;
            }
        }
        foreach (ContactTables::MOVE_UNLESS as $table => $rule) {
            $key = fn (stdClass $row): string => implode('|', array_map(fn (string $c) => (string) $row->{$c}, $rule['by']));
            $theirs = $this->rows($table, $workspaceId, $loserId, $winnerId)->get();
            if ($theirs->isEmpty()) {
                continue;
            }
            $mine = $this->rows($table, $workspaceId, $winnerId, $winnerId)->get()->keyBy($key);
            $pass = array_values($theirs->reject(fn (stdClass $row) => $mine->has($key($row)))->pluck('id')->map(fn ($v) => (string) $v)->all());
            $rest = $theirs->filter(fn (stdClass $row) => $mine->has($key($row)));
            if ($pass !== []) {
                $this->repoint($table, $pass, $winnerId);
                $moved[$table] = $pass;
            }
            if ($table === 'campaign_recipients') {
                $this->sendOnce($rest->all(), $mine->all(), $key);
            }
            if ($rule['drop'] && $rest->isNotEmpty()) {
                $dropped[$table] = array_values($rest->map(fn (stdClass $row) => (array) $row)->all());
                DB::table($table)->whereIn('id', $rest->pluck('id')->all())->delete();
            }
        }
        [$chatsMoved, $chats] = $this->chats($workspaceId, $winnerId, $loserId);
        if ($chatsMoved !== []) {
            $moved['conversations'] = $chatsMoved;
        }
        [$referrals, $friendOf] = $this->referrals($workspaceId, $winnerId, $loserId);
        if ($referrals !== []) {
            $moved['referrals'] = $referrals;
        }
        if (isset($moved['loyalty_ledger'])) {
            $this->ledger->refresh($winnerId);
            $this->ledger->refresh($loserId);
        }

        return ['moved' => $moved, 'dropped' => $dropped, 'friend_of' => $friendOf, 'segments' => $this->segments($workspaceId, $winnerId, $loserId), 'chats' => $chats];
    }

    /**
     * Devuelve al perfil separado lo que `handle` pasó. Lo que llegó después de unir se queda donde está.
     *
     * @param  array<string, mixed>  $snapshot  lo que devolvió `handle`
     */
    public function undo(string $workspaceId, string $winnerId, string $loserId, array $snapshot): void
    {
        // Primero los chats que se juntaron: el absorbido tiene que dejar libre su lugar antes de volver.
        foreach (array_reverse((array) ($snapshot['chats'] ?? [])) as $chat) {
            $row = (array) ($chat['dropped'] ?? []);
            $kept = (string) ($chat['kept'] ?? '');
            if ($row === [] || $kept === '' || DB::table('conversations')->where('id', $row['id'])->exists()) {
                continue;
            }
            DB::table('conversations')->where('workspace_id', $workspaceId)->where('id', $kept)->update(['contact_id' => $chat['kept_contact']]);
            DB::table('conversations')->insert($row);
            foreach ((array) ($chat['children'] ?? []) as $table => $ids) {
                $column = ContactTables::CHATS[$table] ?? null;
                foreach ($column === null ? [] : array_chunk((array) $ids, self::CHUNK) as $chunk) {
                    DB::table((string) $table)->where('workspace_id', $workspaceId)->whereIn('id', $chunk)->update([$column => $row['id']]);
                }
            }
        }
        foreach ((array) ($snapshot['moved'] ?? []) as $table => $ids) {
            if ($table === 'referrals') {
                DB::table('referrals')->where('workspace_id', $workspaceId)->whereIn('id', (array) $ids)->update(['referrer_contact_id' => $loserId]);
            } elseif ($table === 'conversations' || in_array($table, ContactTables::MOVE, true) || isset(ContactTables::MOVE_UNLESS[$table])) {
                $this->repoint((string) $table, array_values(array_map('strval', (array) $ids)), $loserId);
            }
        }
        DB::table('referrals')->where('workspace_id', $workspaceId)->whereIn('id', (array) ($snapshot['friend_of'] ?? []))->update(['friend_contact_id' => $loserId]);
        foreach ((array) ($snapshot['dropped'] ?? []) as $table => $rows) {
            if (isset(ContactTables::MOVE_UNLESS[$table])) {
                DB::table((string) $table)->insertOrIgnore(array_values((array) $rows));
            }
        }
        $segments = (array) ($snapshot['segments'] ?? []);
        DB::table('segment_memberships')->where('workspace_id', $workspaceId)->where('contact_id', $winnerId)->whereIn('segment_id', $segments)->update(['contact_id' => $loserId]);
        if (isset($snapshot['moved']['loyalty_ledger'])) {
            $this->ledger->refresh($winnerId);
            $this->ledger->refresh($loserId);
        }
    }

    /**
     * Las filas de la persona, por el índice que tenga cada tabla: casi todas por `contact_id`; las que no lo tienen
     * indexado se buscan por la campaña, el chat o el pedido, que sí (una unión pasa en medio de la ingesta).
     */
    private function rows(string $table, string $workspaceId, string $contactId, string $winnerId): Builder
    {
        $query = DB::table($table)->where('workspace_id', $workspaceId)->where('contact_id', $contactId);

        return match ($table) {
            'campaign_recipients' => $query->whereIn('campaign_id', fn (Builder $q) => $q->from('campaigns')->select('id')->where('workspace_id', $workspaceId)),
            'ai_conversation_scores' => $query->whereIn('conversation_id', fn (Builder $q) => $q->from('conversations')->select('id')
                ->where('workspace_id', $workspaceId)->where('contact_id', $contactId)),
            // Los pedidos ya pasaron al que queda (`orders` va antes en la lista).
            'review_requests' => $query->whereIn('order_id', fn (Builder $q) => $q->from('orders')->select('id')
                ->where('workspace_id', $workspaceId)->whereIn('contact_id', [$contactId, $winnerId])),
            default => $query,
        };
    }

    /** @param list<string> $ids */
    private function repoint(string $table, array $ids, string $contactId): void
    {
        $set = ['contact_id' => $contactId] + match ($table) {
            'orders' => ['projected_at' => now(), 'updated_at' => now()],
            'leads' => ['updated_at' => now()], // la API y las sincronizaciones piden «lo que cambió desde…»
            default => [],
        };
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            DB::table($table)->whereIn('id', $chunk)->update($set);
        }
    }

    /** Los dos iban por la misma automatización: sigue la del que queda, para no escribirle dos veces lo mismo. */
    private function endRepeatedRuns(string $workspaceId, string $winnerId, string $loserId): void
    {
        $live = fn (string $contactId) => DB::table('flow_runs')->where('workspace_id', $workspaceId)->where('contact_id', $contactId)->whereIn('status', FlowRun::LIVE);
        $theirs = $live($loserId)->pluck('flow_id', 'id')->all();
        if ($theirs === []) {
            return;
        }
        $mine = $live($winnerId)->pluck('flow_id')->all();
        $repeated = array_keys(array_intersect($theirs, $mine));
        DB::table('flow_runs')->whereIn('id', $repeated)->update([
            'status' => FlowRun::EXITED, 'exit_reason' => 'merged', 'ended_at' => now(), 'next_run_at' => null, 'waiting_for' => null, 'updated_at' => now(),
        ]);
        foreach (array_unique(array_values($theirs)) as $flowId) {
            LiveRunHint::mark($workspaceId, (string) $flowId, $winnerId);
        }
    }

    /**
     * Los dos estaban en la misma campaña: la recibe una sola vez. Si a uno ya le salió, el otro no sale; si a ninguno, sale
     * el del que queda.
     *
     * @param  array<array-key, stdClass>  $theirs
     * @param  array<array-key, stdClass>  $mine
     * @param  callable(stdClass): string  $key
     */
    private function sendOnce(array $theirs, array $mine, callable $key): void
    {
        $waiting = [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED, CampaignRecipient::HELD];
        $skip = [];
        foreach ($theirs as $row) {
            $other = $mine[$key($row)] ?? null;
            if (in_array($row->status, $waiting, true)) {
                $skip[] = $row->id;
            } elseif ($other !== null && $row->status === CampaignRecipient::SENT && in_array($other->status, $waiting, true)) {
                $skip[] = $other->id;
            }
        }
        if ($skip !== []) {
            DB::table('campaign_recipients')->whereIn('id', $skip)->update(['status' => CampaignRecipient::SKIPPED, 'reason' => 'merged', 'updated_at' => now()]);
        }
    }

    /**
     * Los chats. Si el que queda no tenía uno en ese número, pasa tal cual. Si los dos tenían (la tabla solo admite uno por
     * número y persona), queda el de actividad más reciente, con los mensajes, notas y demás de los dos.
     *
     * @return array{0: list<string>, 1: list<array<string, mixed>>}
     */
    private function chats(string $workspaceId, string $winnerId, string $loserId): array
    {
        $of = fn (string $contactId) => DB::table('conversations')->where('workspace_id', $workspaceId)->where('contact_id', $contactId)->lockForUpdate()->get();
        $theirs = $of($loserId);
        if ($theirs->isEmpty()) {
            return [[], []];
        }
        $mine = $of($winnerId)->keyBy('channel_account_id');
        $moved = [];
        $joined = [];
        foreach ($theirs as $chat) {
            $other = $mine->get($chat->channel_account_id);
            $keep = $chat;
            if ($other === null) {
                DB::table('conversations')->where('id', $chat->id)->update(['contact_id' => $winnerId]);
                $moved[] = (string) $chat->id;
            } else {
                $at = fn (stdClass $c): string => max((string) $c->last_message_at, (string) $c->last_inbound_at) ?: (string) $c->created_at;
                [$keep, $drop] = $at($chat) > $at($other) ? [$chat, $other] : [$other, $chat];
                $children = [];
                foreach (ContactTables::CHATS as $table => $column) {
                    $ids = DB::table($table)->where('workspace_id', $workspaceId)->where($column, $drop->id)->pluck('id')->map(fn ($v) => (string) $v)->all();
                    foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                        DB::table($table)->whereIn('id', $chunk)->update([$column => $keep->id]);
                    }
                    if ($ids !== []) {
                        $children[$table] = array_values($ids);
                    }
                }
                $prefix = Conversation::ID_PREFIX.'_';
                // Los avisos del centro de avisos abren el chat que queda.
                foreach (DB::table('notices')->where('workspace_id', $workspaceId)->where('subject_type', 'conversation')->where('subject_id', $drop->id)->get(['id', 'url']) as $notice) {
                    DB::table('notices')->where('id', $notice->id)->update(['subject_id' => $keep->id, 'url' => $notice->url === null ? null : str_replace($prefix.$drop->id, $prefix.$keep->id, $notice->url)]);
                }
                DB::table('conversations')->where('id', $drop->id)->delete();
                DB::table('conversations')->where('id', $keep->id)->update(self::joined($keep, $drop) + ['contact_id' => $winnerId, 'updated_at' => now()]);
                $joined[] = ['kept' => (string) $keep->id, 'kept_contact' => (string) $keep->contact_id, 'dropped' => (array) $drop, 'children' => $children];
                event(new InboxUpdated($workspaceId, $prefix.$drop->id, 'merged', $drop->assignee_id));
            }
            event(new InboxUpdated($workspaceId, Conversation::ID_PREFIX.'_'.$keep->id, 'merged', $keep->assignee_id));
        }

        return [$moved, $joined];
    }

    /**
     * El chat que queda, con lo que no se puede perder del otro: quién lo atiende, etiquetas, sin leer, la ventana de 24
     * horas, la espera y si una persona había tomado el chat (la IA no vuelve a responder sola por haberlos unido).
     *
     * @return array<string, mixed>
     */
    private static function joined(stdClass $keep, stdClass $drop): array
    {
        $latest = fn (string $field): ?string => max($keep->{$field}, $drop->{$field});
        $labels = array_values(array_unique([...(array) json_decode((string) ($keep->labels ?? '[]'), true), ...(array) json_decode((string) ($drop->labels ?? '[]'), true)]));
        $rank = ['closed' => 0, 'pending' => 1, 'open' => 2];
        $dropLive = $drop->status !== 'closed';
        $status = ($rank[$drop->status] ?? 0) > ($rank[$keep->status] ?? 0) ? $drop->status : $keep->status;
        $set = [
            'status' => $status,
            'unread_count' => min(65535, (int) $keep->unread_count + (int) $drop->unread_count),
            'labels' => $labels !== [] ? json_encode($labels, JSON_UNESCAPED_UNICODE) : null,
            'window_expires_at' => $latest('window_expires_at'),
            'last_inbound_at' => $latest('last_inbound_at'),
            'last_outbound_at' => $latest('last_outbound_at'),
            'last_message_at' => $latest('last_message_at'),
            'ad_entry_at' => $latest('ad_entry_at'),
            'ad_free_until' => $latest('ad_free_until'),
            'purchase_intent_at' => $latest('purchase_intent_at'),
            'resolved_at' => $status === 'closed' ? $latest('resolved_at') : null,
            'intent' => $keep->intent ?? $drop->intent,
            'first_response_seconds' => $keep->first_response_seconds ?? $drop->first_response_seconds,
            'lead_suggested_at' => $keep->lead_suggested_at ?? $drop->lead_suggested_at,
            'ai_agent_id' => $keep->ai_agent_id ?? $drop->ai_agent_id,
        ];
        if ($keep->assignee_id === null && $drop->assignee_id !== null) {
            $set += ['assignee_id' => $drop->assignee_id, 'team_id' => $drop->team_id ?? $keep->team_id];
        } else {
            $set += ['team_id' => $keep->team_id ?? $drop->team_id];
        }
        if ($keep->status === 'closed' && $dropLive) {
            $set += ['opened_at' => $drop->opened_at, 'ai_routed_at' => $drop->ai_routed_at];
        }
        if ($dropLive && $drop->ai_hold !== null && $keep->ai_hold === null) {
            foreach (['ai_mode', 'ai_hold', 'ai_resume_at', 'ai_review_turn_id', 'handoff_reason', 'handoff_summary'] as $field) {
                $set[$field] = $drop->{$field};
            }
        }
        // Lo que esperaba en el otro chat sigue esperando, salvo que ya se le haya respondido por el que queda.
        $answered = $drop->awaiting_since === null || ($keep->last_outbound_at !== null && $keep->last_outbound_at > $drop->awaiting_since);
        if (! $answered && ($keep->awaiting_since === null || $drop->awaiting_since < $keep->awaiting_since)) {
            $set += ['awaiting_since' => $drop->awaiting_since, 'response_late_at' => $drop->response_late_at];
        }

        return $set;
    }

    /**
     * Quien refiere y su amigo. Si resultan ser la misma persona, el referido que seguía en curso se rechaza.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function referrals(string $workspaceId, string $winnerId, string $loserId): array
    {
        $query = fn () => DB::table('referrals')->where('workspace_id', $workspaceId);
        $referrer = $query()->where('referrer_contact_id', $loserId)->pluck('id')->map(fn ($v) => (string) $v)->all();
        $query()->whereIn('id', $referrer)->update(['referrer_contact_id' => $winnerId]);
        $friend = $query()->where('friend_contact_id', $winnerId)->exists() ? []
            : $query()->where('friend_contact_id', $loserId)->pluck('id')->map(fn ($v) => (string) $v)->all();
        $query()->whereIn('id', $friend)->update(['friend_contact_id' => $winnerId]);
        $query()->where('referrer_contact_id', $winnerId)->whereIn('friend_contact_id', [$winnerId, $loserId])
            ->whereIn('status', [Referral::SIGNED_UP, Referral::ORDERED, Referral::QUALIFIED])
            ->update(['status' => Referral::REJECTED, 'rejected_reason' => 'same_person', 'qualifies_at' => null, 'updated_at' => now()]);

        return [array_values($referrer), array_values($friend)];
    }

    /**
     * Los grupos hechos a mano siguen a la persona (uno de ellos puede ser el que la excluye de las campañas); de los demás
     * sale el absorbido y el que queda entra solo si cumple.
     *
     * @return list<string>
     */
    private function segments(string $workspaceId, string $winnerId, string $loserId): array
    {
        $theirs = fn () => DB::table('segment_memberships')->where('workspace_id', $workspaceId)->where('contact_id', $loserId);
        $manual = $theirs()->whereIn('segment_id', fn (Builder $q) => $q->from('segments')->select('id')->where('workspace_id', $workspaceId)->where('kind', Segment::KIND_STATIC))
            ->whereNotIn('segment_id', DB::table('segment_memberships')->where('workspace_id', $workspaceId)->where('contact_id', $winnerId)->pluck('segment_id')->all())
            ->pluck('segment_id')->map(fn ($v) => (string) $v)->all();
        if ($manual !== []) {
            $theirs()->whereIn('segment_id', $manual)->update(['contact_id' => $winnerId]);
        }
        $theirs()->delete();

        return array_values($manual);
    }
}
