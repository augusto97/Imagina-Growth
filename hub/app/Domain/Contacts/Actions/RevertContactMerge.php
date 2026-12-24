<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Jobs\RecalculateContactStats;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Models\ContactMerge;
use App\Domain\Intelligence\Ai\Agent\Support\AgentMemory;
use App\Domain\Referrals\Models\Referral;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Sheets\Exports\ExportQueue;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Revierte una fusión dentro de los 30 días (eventos.md §6.2, M03 «una fusión se revierte sin perder eventos»). */
final class RevertContactMerge
{
    public function __construct(private readonly RecordAuditLog $audit, private readonly MoveContactData $move) {}

    /**
     * @return list<string> anonymous_ids que vuelven al contacto separado (para identity_map)
     */
    public function handle(ContactMerge $merge, ?string $userId = null): array
    {
        if (! $merge->canRevert()) {
            throw ValidationException::withMessages(['merge' => __('Esta fusión ya no se puede revertir.')]);
        }
        $snapshot = $merge->snapshot ?? [];

        $anonymous = DB::transaction(function () use ($merge, $snapshot): array {
            /** @var Contact $winner */
            $winner = Contact::query()->findOrFail($merge->winner_id);
            /** @var Contact $loser */
            $loser = Contact::query()->findOrFail($merge->loser_id);

            // Todo lo que pasó al unir (0.75.0). Las uniones de antes guardaban estas cuatro listas sueltas.
            $this->move->undo($merge->workspace_id, $winner->id, $loser->id, $snapshot);
            ContactIdentity::query()->whereIn('id', (array) ($snapshot['identities'] ?? []))->update(['contact_id' => $loser->id]);
            Order::query()->whereIn('id', (array) ($snapshot['orders'] ?? []))->update(['contact_id' => $loser->id]);
            DB::table('contact_notes')->whereIn('id', (array) ($snapshot['notes'] ?? []))->update(['contact_id' => $loser->id]);
            DB::table('survey_responses')->whereIn('id', (array) ($snapshot['surveys'] ?? []))->update(['contact_id' => $loser->id]);
            DB::table('contact_consents')->whereIn('id', (array) ($snapshot['consents']['moved'] ?? []))->update(['contact_id' => $loser->id]);
            foreach ((array) ($snapshot['consents']['winner_before'] ?? []) as $id => $row) {
                DB::table('contact_consents')->where('id', $id)->update(array_intersect_key((array) $row, array_flip(['status', 'source', 'legal_text_version', 'granted_at', 'revoked_at'])));
            }
            if (is_array($snapshot['preferences'] ?? null)) {
                DB::table('contact_preferences')->where('workspace_id', $merge->workspace_id)->whereIn('contact_id', [$winner->id, $loser->id])->delete();
                DB::table('contact_preferences')->insert(array_values(array_filter([$snapshot['preferences']['winner'] ?? null, $snapshot['preferences']['loser'] ?? null])));
            }

            $this->restoreProfile($winner, $snapshot);
            $winner->save();
            // Lo que la IA sabía de cada uno, su registro en Imagina Base y el referido que había entre los dos (0.78.0).
            AgentMemory::undoMerge($merge->workspace_id, $winner->id, $loser->id, (array) ($snapshot['memory'] ?? []));
            $records = fn () => DB::table('base_records')->where('workspace_id', $merge->workspace_id);
            if (! $records()->where('source_id', $loser->id)->exists()) {
                $records()->whereIn('id', (array) ($snapshot['base_records']['moved'] ?? []))->where('source_id', $winner->id)->update(['source_id' => $loser->id]);
                DB::table('base_records')->insertOrIgnore(array_map(fn ($r) => (array) $r, (array) ($snapshot['base_records']['dropped'] ?? [])));
            }
            foreach ((array) ($snapshot['referrals_between'] ?? []) as $referral) {
                DB::table('referrals')->where('workspace_id', $merge->workspace_id)->where('id', $referral['id'])->where('status', Referral::REJECTED)->where('rejected_reason', 'same_person')
                    ->update(['status' => $referral['status'], 'qualifies_at' => $referral['qualifies_at'], 'rejected_reason' => null, 'updated_at' => now()]);
            }
            $loser->forceFill(['merged_into_id' => null] + array_filter((array) ($snapshot['loser_bidx'] ?? []), fn ($v) => $v !== null))->save();
            ExportQueue::split($merge->workspace_id, $winner->id, $loser->id);   // cada uno vuelve a su fila en las hojas de Google (0.90.0)
            $merge->forceFill(['reverted_at' => now()])->save();

            return ContactIdentity::query()->whereIn('id', [...(array) ($snapshot['identities'] ?? []), ...(array) ($snapshot['moved']['contact_identities'] ?? [])])->where('type', 'anonymous_id')->pluck('value')->map(fn ($v) => (string) $v)->all();
        });

        foreach ([$merge->winner_id, $merge->loser_id] as $id) {
            RecalculateContactStats::debounce($merge->workspace_id, $id);
            SegmentSignals::profileMerged($merge->workspace_id, $id);
        }
        $this->audit->handle('contact.merge_reverted', $merge, [], $merge->workspace_id, null, $userId);

        return array_values($anonymous);
    }

    /**
     * Los datos del perfil que queda, como estaban antes de unir. Lo que alguien corrigió después no se toca (0.78.0): solo
     * se quita lo que puso la unión, y nunca se queda con el correo o el teléfono que vuelve con el otro.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function restoreProfile(Contact $winner, array $snapshot): void
    {
        $read = fn (string $key): array => is_string($snapshot[$key] ?? null) ? (array) decrypt($snapshot[$key]) : [];
        $previous = $read('winner_previous');
        $set = $read('winner_set'); // vacío en las uniones de antes de la 0.78.0: se devuelve todo, como siempre
        $now = MergeContacts::values($winner, array_map('strval', array_keys($previous)));
        foreach ($previous as $field => $value) {
            $field = (string) $field;
            if (in_array($field, ['email', 'email_bidx', 'phone', 'phone_bidx'], true)) {
                continue;
            }
            if (! array_key_exists($field, $set)) {
                $winner->setAttribute($field, $value);
            } elseif ($field === 'tags') {
                $winner->setAttribute('tags', array_values(array_diff((array) $now['tags'], array_diff((array) $set['tags'], (array) $value))));
            } elseif (in_array($field, ['custom_attributes', 'ai_attributes'], true)) {
                $added = array_diff_key((array) $set[$field], array_filter((array) $value, fn ($v) => $v !== null && $v !== '' && $v !== []));
                $kept = array_filter((array) $now[$field], fn ($v, $k) => ! array_key_exists($k, $added) || $added[$k] !== $v, ARRAY_FILTER_USE_BOTH);
                $winner->setAttribute($field, $kept === [] ? null : $kept);
            } elseif ($now[$field] === $set[$field]) {
                $winner->setAttribute($field, $value);
            }
        }
        $own = $previous + $read('winner_own');
        foreach (['email' => 'email_bidx', 'phone' => 'phone_bidx'] as $field => $index) {
            $theirs = $snapshot['loser_bidx'][$index] ?? null;
            if ($theirs !== null && $winner->getAttribute($index) === $theirs && array_key_exists($index, $own)) {
                $winner->forceFill([$field => $own[$field] ?? null, $index => $own[$index]]);
            }
        }
    }
}
