<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Contacts\Jobs\RecalculateContactStats;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Models\ContactMerge;
use App\Domain\Contacts\Queries\ProfileQuery;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Intelligence\Ai\Agent\Support\AgentMemory;
use App\Domain\Messaging\Models\ContactPreference;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Sheets\Exports\ExportQueue;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Fusiona dos contactos que comparten un identificador fuerte (eventos.md
 * §6.2). El perdedor queda con merged_into_id, todo lo suyo pasa al ganador en
 * la misma transacción (0.75.0, `MoveContactData` con la lista de `ContactTables`)
 * y lo que se movió queda en contact_merges.snapshot para poder revertir durante
 * 30 días.
 *
 * Los eventos de ClickHouse no se reescriben: se consultan por el ganador y
 * sus perdedores, y el mapa anónimo → contacto apunta al ganador (el llamador
 * escribe esas filas de identity_map con lo que devuelve esta acción).
 */
final class MergeContacts
{
    private const PROFILE_FIELDS = ['email', 'email_bidx', 'phone', 'phone_bidx', 'first_name', 'last_name', 'name_prefix_bidx', 'city', 'region_code', 'country', 'locale', 'timezone', 'birthday', 'renewal_at', 'hdyhau'];

    public function __construct(private readonly RecordAuditLog $audit, private readonly MoveContactData $move) {}

    /**
     * @return array{merge: ContactMerge, anonymous_ids: list<string>}
     */
    public function handle(Contact $winner, Contact $loser, string $reason, ?string $userId = null): array
    {
        if ($winner->id === $loser->id || $winner->workspace_id !== $loser->workspace_id) {
            throw new InvalidArgumentException('No se puede fusionar un contacto consigo mismo ni entre espacios de trabajo.');
        }
        if ($loser->getAttribute('merged_into_id') !== null || $winner->getAttribute('merged_into_id') !== null) {
            throw new InvalidArgumentException('Uno de los contactos ya está fusionado.');
        }

        $result = DB::transaction(function () use ($winner, $loser, $reason): array {
            // Dos procesos a la vez con la misma pareja: el segundo espera y encuentra al perfil ya unido.
            $merged = DB::table('contacts')->whereIn('id', [$winner->id, $loser->id])->orderBy('id')->lockForUpdate()->pluck('merged_into_id', 'id');
            if ($merged[$loser->id] === $winner->id && ($done = ContactMerge::query()->where('winner_id', $winner->id)->where('loser_id', $loser->id)->whereNull('reverted_at')->latest('created_at')->first()) !== null) {
                return ['merge' => $done, 'anonymous_ids' => []];
            }
            if ($merged->filter()->isNotEmpty()) {
                throw new InvalidArgumentException('Uno de los contactos ya está fusionado.');
            }
            // Un referido entre los dos se rechaza por ser la misma persona: si se separan, sigue como iba (0.78.0).
            $referrals = DB::table('referrals')->where('workspace_id', $winner->workspace_id)->whereIn('referrer_contact_id', [$winner->id, $loser->id])
                ->whereIn('friend_contact_id', [$winner->id, $loser->id])->get(['id', 'status', 'qualifies_at'])->map(fn ($r) => (array) $r)->all();
            // Antes de mover los chats: de cuál de los dos números escribió la persona por última vez.
            $writesFromLoser = $this->writesFromLoser($winner, $loser, $loser->phone_bidx);
            // Todo lo que tenía el absorbido pasa aquí, tabla por tabla (0.75.0, `ContactTables`).
            $data = $this->move->handle($winner->workspace_id, $winner->id, $loser->id);
            // Imagina Base (0.64.0): el registro del perdedor pasa al ganador si el ganador no tenía uno en esa lista; si ya
            // tenía, se olvida (el registro del perdedor se queda en Base, ya sin cambios de Growth).
            $base = ['moved' => [], 'dropped' => []];
            $contactSyncs = DB::table('base_syncs')->where('workspace_id', $winner->workspace_id)->where('source', 'contacts')->pluck('id')->all();
            if ($contactSyncs !== []) {
                $linked = DB::table('base_records')->where('workspace_id', $winner->workspace_id)->whereIn('sync_id', $contactSyncs)->where('source_id', $winner->id)->pluck('sync_id')->all();
                $theirs = DB::table('base_records')->where('workspace_id', $winner->workspace_id)->whereIn('sync_id', $contactSyncs)->where('source_id', $loser->id)->get();
                $base = [
                    'moved' => $theirs->reject(fn ($r) => in_array($r->sync_id, $linked, true))->pluck('id')->all(),
                    'dropped' => $theirs->filter(fn ($r) => in_array($r->sync_id, $linked, true))->map(fn ($r) => (array) $r)->values()->all(),
                ];
                DB::table('base_records')->whereIn('id', $base['moved'])->update(['source_id' => $winner->id]);
                DB::table('base_records')->whereIn('id', array_column($base['dropped'], 'id'))->delete();
            }
            $preferences = $this->mergePreferences($winner, $loser);
            $consents = $this->mergeConsents($winner, $loser);
            // Lo que la IA recordaba del perdedor pasa al ganador (0.12.0).
            $memory = AgentMemory::merge($winner->workspace_id, $winner->id, $loser->id);

            // El ganador completa los datos que no tenía.
            $own = $winner->only(['email', 'email_bidx', 'phone', 'phone_bidx']);
            $previous = [];
            // Un nombre mejor del perdedor reemplaza al provisional de WhatsApp del ganador (0.36.3): uno de verdad, o el
            // de los contactos del negocio frente al del perfil (0.36.4, `ContactName::rank`).
            $realName = ContactName::provisional($winner) && ContactName::rank($loser) > ContactName::rank($winner);
            if ($realName) {
                foreach (['first_name', 'last_name', 'name_prefix_bidx', 'name_source'] as $field) {
                    $previous[$field] = $winner->getAttribute($field);
                    $winner->setAttribute($field, $loser->getAttribute($field));
                }
            }
            foreach (self::PROFILE_FIELDS as $field) {
                $mine = $winner->getAttribute($field);
                $theirs = $loser->getAttribute($field);
                if (($mine === null || $mine === '') && $theirs !== null && $theirs !== '') {
                    $previous[$field] = $mine;
                    $winner->setAttribute($field, $theirs);
                }
            }
            // Si el nombre vino del perdedor, viene con su origen (provisional o no).
            if (! $realName && array_key_exists('first_name', $previous)) {
                $previous['name_source'] = $winner->getAttribute('name_source');
                $winner->setAttribute('name_source', $loser->getAttribute('name_source'));
            }
            foreach (['first_seen_at' => 'min', 'last_seen_at' => 'max'] as $field => $fn) {
                $a = $winner->getAttribute($field);
                $b = $loser->getAttribute($field);
                if ($b !== null && ($a === null || ($fn === 'min' ? $b->lt($a) : $b->gt($a)))) {
                    $previous[$field] = $a?->toIso8601String();
                    $winner->setAttribute($field, $b);
                }
            }
            $previous += $this->completeProfile($winner, $loser);
            if ($writesFromLoser) {
                $previous += ['phone' => $winner->phone, 'phone_bidx' => $winner->phone_bidx];
                $winner->forceFill(['phone' => $loser->phone, 'phone_bidx' => $loser->phone_bidx]);
            }
            $tags = array_values(array_unique(array_merge((array) ($winner->getAttribute('tags') ?? []), (array) ($loser->getAttribute('tags') ?? []))));
            if ($tags !== (array) ($winner->getAttribute('tags') ?? [])) {
                $previous['tags'] = $winner->getAttribute('tags');
                $winner->setAttribute('tags', $tags);
            }
            // El correo y el teléfono se buscan por índice ciego: el perdedor los suelta (se restauran al revertir).
            $loserBidx = ['email_bidx' => $loser->getAttribute('email_bidx'), 'phone_bidx' => $loser->getAttribute('phone_bidx')];
            $loser->forceFill(['email_bidx' => null, 'phone_bidx' => null]);
            $winner->save();
            $loser->forceFill(['merged_into_id' => $winner->id])->save();
            ExportQueue::merged($winner->workspace_id, $winner->id, $loser->id);   // sus filas en las hojas de Google (0.90.0)

            $merge = ContactMerge::query()->create([
                'workspace_id' => $winner->workspace_id,
                'winner_id' => $winner->id,
                'loser_id' => $loser->id,
                'reason' => mb_substr($reason, 0, 64),
                'snapshot' => $data + [
                    'consents' => $consents,
                    'preferences' => $preferences,
                    'winner_previous' => $this->encryptPrevious($previous),
                    // Lo que puso la unión y el correo y el teléfono que ya tenía: al deshacer no se pisa lo corregido después (0.78.0).
                    'winner_set' => $this->encryptPrevious(self::values($winner, array_keys($previous))),
                    'winner_own' => encrypt($own),
                    'loser_bidx' => $loserBidx,
                    'memory' => $memory,
                    'base_records' => $base,
                    'referrals_between' => $referrals,
                ],
                'data_moved_at' => now(),
            ]);
            $anonymous = ContactIdentity::query()->whereIn('id', $data['moved']['contact_identities'] ?? [])->where('type', 'anonymous_id')
                ->pluck('value')->map(fn ($v) => (string) $v)->all();

            return ['merge' => $merge, 'anonymous_ids' => array_values($anonymous)];
        });

        RecalculateContactStats::debounce($winner->workspace_id, $winner->id);
        // Con lo del otro puede entrar o salir de cualquier grupo (0.78.0).
        SegmentSignals::profileMerged($winner->workspace_id, $winner->id);
        $this->audit->handle('contact.merged', $result['merge'], ['winner' => $winner->publicId(), 'loser' => $loser->publicId(), 'reason' => $reason], $winner->workspace_id, null, $userId);

        return $result;
    }

    /**
     * Una unión de antes de la 0.75.0, que dejó cosas en el perfil absorbido (`igr:contacts:repair-merges`): pasa lo que
     * quedó atrás al perfil que hoy está vivo y completa sus datos. Con `$full` en false solo recoge lo que un trabajo que
     * ya iba en camino escribió en el absorbido después de unir. Repetirla no cambia nada. Devuelve cuántas filas pasó.
     */
    public function repair(ContactMerge $merge, bool $full = true): int
    {
        return DB::transaction(function () use ($merge, $full): int {
            $loser = Contact::query()->find($merge->loser_id);
            $winner = $loser !== null ? ProfileQuery::survivor($loser) : null;
            if ($loser === null || $winner === null || $winner->getAttribute('merged_into_id') !== null) {
                $merge->forceFill(['data_moved_at' => now()])->save(); // se deshizo la unión o se borró a la persona

                return 0;
            }
            DB::table('contacts')->whereIn('id', [$winner->id, $loser->id])->orderBy('id')->lockForUpdate()->get(['id']);
            $snapshot = (array) ($merge->snapshot ?? []);
            $writesFromLoser = $full && $this->writesFromLoser($winner, $loser, $snapshot['loser_bidx']['phone_bidx'] ?? null);
            $data = $this->move->handle($winner->workspace_id, $winner->id, $loser->id);
            $count = array_sum(array_map('count', $data['moved'])) + count($data['chats']) + count($data['friend_of']) + count($data['segments']);
            $consents = ['moved' => [], 'winner_before' => []];
            $preferences = null;
            $previous = [];
            if ($full) {
                // Una baja del absorbido vale, salvo que la persona haya vuelto a aceptar después de unir.
                $consents = $this->mergeConsents($winner, $loser, $merge->created_at?->format('Y-m-d H:i:s'));
                $preferences = $this->mergePreferences($winner, $loser);
                $previous = $this->completeProfile($winner, $loser);
                if ($writesFromLoser && $loser->phone !== null) {
                    $previous += ['phone' => $winner->phone, 'phone_bidx' => $winner->phone_bidx];
                    $winner->forceFill(['phone' => $loser->phone, 'phone_bidx' => $snapshot['loser_bidx']['phone_bidx']]);
                }
                $winner->save();
            }
            // Mientras se pueda deshacer la unión, la constancia lleva también lo que pasó ahora.
            if ($merge->canRevert() && $winner->id === $merge->winner_id && ($count > 0 || $full)) {
                foreach (['moved', 'dropped'] as $part) {
                    foreach ($data[$part] as $table => $rows) {
                        $snapshot[$part][$table] = [...(array) ($snapshot[$part][$table] ?? []), ...$rows];
                    }
                }
                foreach (['friend_of', 'segments', 'chats'] as $part) {
                    $snapshot[$part] = [...(array) ($snapshot[$part] ?? []), ...$data[$part]];
                }
                $snapshot['consents'] = [
                    'moved' => [...(array) ($snapshot['consents']['moved'] ?? []), ...$consents['moved']],
                    'winner_before' => (array) ($snapshot['consents']['winner_before'] ?? []) + $consents['winner_before'],
                ];
                $snapshot['preferences'] ??= $preferences;
                $before = is_string($snapshot['winner_previous'] ?? null) ? (array) decrypt($snapshot['winner_previous']) : [];
                $snapshot['winner_previous'] = $this->encryptPrevious($before + $previous);
                if (is_string($snapshot['winner_set'] ?? null)) {
                    $snapshot['winner_set'] = $this->encryptPrevious(self::values($winner, array_keys($previous)) + (array) decrypt($snapshot['winner_set']));
                }
                $merge->forceFill(['snapshot' => $snapshot]);
            }
            $merge->forceFill(['data_moved_at' => $merge->data_moved_at ?? now()])->save();
            if ($count > 0) {
                RecalculateContactStats::debounce($winner->workspace_id, $winner->id);
            }

            return $count;
        });
    }

    /**
     * Lo que antes se perdía del perfil (0.75.0): campos propios, qué es para el negocio, de dónde llegó y su nivel. Devuelve
     * lo que había, para deshacer.
     *
     * @return array<string, mixed>
     */
    private function completeProfile(Contact $winner, Contact $loser): array
    {
        $previous = [];
        $set = function (string $field, mixed $value) use ($winner, &$previous): void {
            $previous[$field] = $winner->getAttribute($field) instanceof \DateTimeInterface ? $winner->getAttribute($field)->format('Y-m-d H:i:s') : $winner->getAttribute($field);
            $winner->setAttribute($field, $value);
        };
        foreach (['custom_attributes', 'ai_attributes'] as $field) {
            $mine = array_filter((array) ($winner->getAttribute($field) ?? []), fn ($v) => $v !== null && $v !== '' && $v !== []);
            $extra = array_diff_key((array) ($loser->getAttribute($field) ?? []), $mine);
            if ($extra !== []) {
                $set($field, $mine + $extra + (array) ($winner->getAttribute($field) ?? []));
            }
        }
        if ($winner->getAttribute('relationship') === null && $loser->getAttribute('relationship') !== null) {
            foreach (['relationship', 'relationship_set_by', 'relationship_set_at'] as $field) {
                $set($field, $loser->getAttribute($field));
            }
        }
        foreach (['first_source', 'first_order_source'] as $field) {
            if ($winner->getAttribute($field) === null && $loser->getAttribute($field) !== null) {
                $set($field, $loser->getAttribute($field));
            }
        }
        // «Solo lo conocemos por el checkout» deja de ser cierto si el otro perfil era una persona conocida.
        if ($winner->getAttribute('early_capture_at') !== null && $loser->getAttribute('early_capture_at') === null) {
            $set('early_capture_at', null);
        }
        // El nivel más alto de los dos; la revisión de cada noche lo confirma con las compras y los puntos ya juntos.
        $tier = $loser->getAttribute('tier_id');
        if ($tier !== null && $tier !== $winner->getAttribute('tier_id')) {
            $ranks = DB::table('loyalty_tiers')->where('workspace_id', $winner->workspace_id)->whereIn('id', array_filter([$tier, $winner->getAttribute('tier_id')]))->pluck('rank', 'id');
            if (($ranks[$tier] ?? -1) > ($ranks[$winner->getAttribute('tier_id') ?? ''] ?? -1)) {
                $set('tier_id', $tier);
            }
        }

        return $previous;
    }

    /**
     * Los dos tienen teléfono y no es el mismo: queda el número desde el que la persona escribió por última vez por
     * WhatsApp, que es donde está su chat. El otro sigue como identidad: si escribe desde ahí, se la reconoce.
     */
    private function writesFromLoser(Contact $winner, Contact $loser, ?string $loserBidx): bool
    {
        if ($winner->phone_bidx === null || $loserBidx === null || $winner->phone_bidx === $loserBidx) {
            return false;
        }
        $last = DB::table('conversations as v')->join('channel_accounts as a', 'a.id', '=', 'v.channel_account_id')
            ->where('v.workspace_id', $winner->workspace_id)->whereIn('v.contact_id', [$winner->id, $loser->id])->where('a.channel', 'whatsapp')
            ->whereNotNull('v.last_inbound_at')->groupBy('v.contact_id')->selectRaw('v.contact_id, MAX(v.last_inbound_at) AS at')->pluck('at', 'contact_id');

        return isset($last[$loser->id]) && (string) $last[$loser->id] > (string) ($last[$winner->id] ?? '');
    }

    /**
     * Consentimiento: una baja de cualquiera de los dos gana, aunque el otro perfil haya aceptado después (0.75.0; antes
     * ganaba lo más reciente). Si ninguno la tiene, vale lo más reciente.
     *
     * @param  string|null  $mergedAt  al reparar una unión de antes: lo que aceptó después de ella no se toca
     * @return array{moved: list<string>, winner_before: array<string, array<string, mixed>>}
     */
    private function mergeConsents(Contact $winner, Contact $loser, ?string $mergedAt = null): array
    {
        $moved = [];
        $before = [];
        $mine = DB::table('contact_consents')->where('workspace_id', $winner->workspace_id)->where('contact_id', $winner->id)->get()->keyBy(fn ($r) => $r->channel.'|'.$r->purpose);
        foreach (DB::table('contact_consents')->where('workspace_id', $winner->workspace_id)->where('contact_id', $loser->id)->get() as $row) {
            $key = $row->channel.'|'.$row->purpose;
            $existing = $mine->get($key);
            if ($existing === null) {
                DB::table('contact_consents')->where('id', $row->id)->update(['contact_id' => $winner->id]);
                $moved[] = (string) $row->id;

                continue;
            }
            $lastOf = fn ($r) => max((string) ($r->granted_at ?? ''), (string) ($r->revoked_at ?? ''));
            $takes = ($row->status === 'revoked') === ($existing->status === 'revoked') ? $lastOf($row) > $lastOf($existing) : $row->status === 'revoked';
            if ($takes && ($mergedAt === null || $lastOf($existing) <= $mergedAt)) {
                $before[(string) $existing->id] = (array) $existing;
                DB::table('contact_consents')->where('id', $existing->id)->update([
                    'status' => $row->status, 'source' => $row->source, 'legal_text_version' => $row->legal_text_version,
                    'granted_at' => $row->granted_at, 'revoked_at' => $row->revoked_at, 'updated_at' => now(),
                ]);
            }
        }

        return ['moved' => $moved, 'winner_before' => $before];
    }

    /**
     * Lo que eligió en el centro de preferencias (0.75.0): con las dos, solo los temas que dejó en ambas y la frecuencia más
     * baja. Devuelve las filas de antes, para deshacer (null si el absorbido no había elegido nada).
     *
     * @return array{winner: array<string, mixed>|null, loser: array<string, mixed>}|null
     */
    private function mergePreferences(Contact $winner, Contact $loser): ?array
    {
        $row = fn (Contact $c) => DB::table('contact_preferences')->where('workspace_id', $c->workspace_id)->where('contact_id', $c->id)->first();
        $theirs = $row($loser);
        if ($theirs === null) {
            return null;
        }
        $mine = $row($winner);
        $topics = fn (?\stdClass $p): ?array => $p?->topics === null ? null : (array) json_decode((string) $p->topics, true);
        $a = $topics($mine);
        $b = $topics($theirs);
        $chosen = $a === null || $b === null ? ($a ?? $b) : array_values(array_intersect($a, $b));
        $calm = array_flip(ContactPreference::FREQUENCIES); // de más a menos seguido
        $frequency = $mine !== null && ($calm[$mine->frequency] ?? 0) >= ($calm[$theirs->frequency] ?? 0) ? $mine->frequency : $theirs->frequency;
        DB::table('contact_preferences')->where('contact_id', $loser->id)->delete();
        DB::table('contact_preferences')->updateOrInsert(['contact_id' => $winner->id], [
            'workspace_id' => $winner->workspace_id, 'topics' => $chosen === null ? null : json_encode($chosen), 'frequency' => $frequency, 'updated_at' => now(),
        ]);

        return ['winner' => $mine === null ? null : (array) $mine, 'loser' => (array) $theirs];
    }

    /**
     * Los valores previos pueden ser datos personales: se guardan cifrados.
     *
     * @param  array<string, mixed>  $previous
     */
    private function encryptPrevious(array $previous): ?string
    {
        return $previous === [] ? null : encrypt($previous);
    }

    /**
     * Los valores de estos campos, comparables después de guardarse (las fechas como texto).
     *
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function values(Contact $contact, array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            $value = $contact->getAttribute($field);
            $out[$field] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
        }

        return $out;
    }
}
