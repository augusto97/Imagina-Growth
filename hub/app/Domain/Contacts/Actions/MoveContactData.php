<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Cases\Support\CaseMark;
use App\Domain\Contacts\Support\ContactTables;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Support\LiveRunHint;
use App\Domain\Flows\Support\RunSubject;
use App\Domain\Flows\Watches\MovedChat;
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
        if (isset($moved['support_cases'])) {
            CaseMark::refresh($workspaceId, [$winnerId, $loserId]); // si alguna reclama, la que queda no recibe promociones (0.91.0)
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
        foreach ((array) ($snapshot['chats'] ?? []) as $chat) {
            // Con cada recorrido otra vez en su persona, el que venía del chat absorbido vuelve a él (0.93.0).
            if (isset($chat['kept'], $chat['dropped']['id'], $chat['dropped']['contact_id'])) {
                MovedChat::follow($workspaceId, (string) $chat['kept'], (string) $chat['dropped']['id'], [(string) $chat['dropped']['contact_id']]);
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
        if (isset($snapshot['moved']['support_cases'])) {
            CaseMark::refresh($workspaceId, [$winnerId, $loserId]);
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

    /**
     * Los dos iban por la misma automatización: sigue la del que queda, para no escribirle dos veces lo mismo. Si son por
     * cosas distintas (una cita de cada perfil), siguen las dos (0.84.0, `RunSubject`).
     */
    private function endRepeatedRuns(string $workspaceId, string $winnerId, string $loserId): void
    {
        $live = fn (string $contactId) => FlowRun::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('contact_id', $contactId)
            ->whereIn('status', FlowRun::LIVE)->get(['id', 'flow_id', 'context']);
        $theirs = $live($loserId);
        if ($theirs->isEmpty()) {
            return;
        }
        $mine = $live($winnerId);
        $repeated = $theirs->filter(fn (FlowRun $run): bool => $mine->contains(fn (FlowRun $own): bool => $own->flow_id === $run->flow_id
            && RunSubject::clash(RunSubject::ofRun($own), RunSubject::ofRun($run))))->modelKeys();
        DB::table('flow_runs')->whereIn('id', $repeated)->update([
            'status' => FlowRun::EXITED, 'exit_reason' => 'merged', 'ended_at' => now(), 'next_run_at' => null, 'waiting_for' => null, 'updated_at' => now(),
        ]);
        foreach ($theirs as $run) {
            LiveRunHint::mark($workspaceId, $run->flow_id, $winnerId, RunSubject::ofRun($run));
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
        // En el correo hay un chat por hilo (0.96.0): dos hilos distintos no se juntan.
        $key = fn (stdClass $chat): string => $chat->channel_account_id.'|'.$chat->thread_key;
        $mine = $of($winnerId)->keyBy($key);
        $moved = [];
        $joined = [];
        foreach ($theirs as $chat) {
            $other = $mine->get($key($chat));
            if ($other !== null) {
                $joined[] = JoinChats::handle($workspaceId, $chat, $other, ['contact_id' => $winnerId]);

                continue;
            }
            DB::table('conversations')->where('id', $chat->id)->update(['contact_id' => $winnerId]);
            $moved[] = (string) $chat->id;
            event(new InboxUpdated($workspaceId, Conversation::ID_PREFIX.'_'.$chat->id, 'merged', $chat->assignee_id));
        }

        return [$moved, $joined];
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
