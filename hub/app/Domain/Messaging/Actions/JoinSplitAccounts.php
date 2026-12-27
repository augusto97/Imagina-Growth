<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Contacts\Actions\JoinChats;
use App\Domain\Contacts\Support\ContactTables;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Messaging\Forms\Models\WaForm;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\ChannelAccountMerge;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Une las cuentas que se partieron al desconectar y volver a conectar el mismo número o la misma página antes de la 0.77.0
 * (cada reconexión creaba otra): los chats, los mensajes, las plantillas y las reglas de la vieja pasan a la que queda.
 *
 * - Solo cuentas del **mismo espacio de trabajo**, del mismo proveedor y con el mismo número o página (`sameLine`); la que
 *   desaparece siempre es una desconectada. Los ajustes de la que queda mandan: nada que respondiera solo se vuelve a encender.
 * - Va por tandas cortas, cada una en su transacción con su constancia (`channel_account_merges`): si se corta, la próxima
 *   vuelta sigue donde iba, y `undo` lo devuelve. Repetirlo no cambia nada.
 * - Si la persona tenía un chat en cada cuenta quedan en uno (`JoinChats`) y manda el estado del más reciente: un chat viejo
 *   no vuelve a la bandeja como nuevo ni despierta a la IA.
 *
 * Corre con el espacio de trabajo activo. Toda tabla con `channel_account_id` tiene que estar en una de estas listas; si no,
 * falla `JoinSplitAccountsTest`.
 */
final class JoinSplitAccounts
{
    public const PROVIDERS = ['meta_cloud', 'meta_messenger', 'meta_instagram', ChannelAccount::IMAGINA_WHATS];

    /** Solo cambian de cuenta. */
    public const MOVE = ['whatsapp_links', 'wa_forms', 'call_permission_requests', 'campaigns'];

    /** Una sola fila por cuenta y «algo» (`by`): si las dos la tienen, queda la que tenga lo más nuevo en `latest`. */
    public const MOVE_UNLESS = [
        'calls' => ['by' => 'provider_call_id', 'latest' => ['ended_at']],
        'social_comments' => ['by' => 'external_id', 'latest' => ['replied_at', 'private_replied_at']],
        'call_permissions' => ['by' => 'contact_id', 'latest' => ['updated_at']],
    ];

    /** Con su propio paso; las direcciones de correo (0.96.0) nunca se unen: cada una es de un solo negocio y no está en `PROVIDERS`. */
    public const OWN = ['wa_templates', 'conversations', 'messages', 'inbound_mailboxes'];

    /** Dónde hay ajustes que nombran la cuenta (`cha_…`): las reglas de la bandeja y de la IA, los flujos y sus mejoras, y las uniones de perfiles. */
    private const SETTINGS = [['workspaces', 'settings'], ['ai_agent_settings', 'routing'], ['ai_agent_settings', 'draft'], ['flow_versions', 'graph'], ['contact_merges', 'snapshot'], ['flow_suggestions', 'change']];

    private const CHATS = 50;

    private const CHUNK = 500;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** La cuenta en la que tiene que quedar esta, que está desconectada; null si no se partió o si es ella la que queda. */
    public static function keeper(ChannelAccount $old): ?ChannelAccount
    {
        if ($old->status !== 'disconnected' || ! in_array($old->provider, self::PROVIDERS, true)
            || ChannelAccountMerge::query()->where('dropped_id', $old->id)->whereNotNull('reverted_at')->exists()) {
            return null;
        }
        $kept = ChannelAccount::query()->where('provider', $old->provider)
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'disconnected' THEN 2 ELSE 1 END")->orderByDesc('created_at')->orderByDesc('id')->get()
            ->first(fn (ChannelAccount $a): bool => $a->id === $old->id || self::sameLine($a, $old));

        return $kept === null || $kept->id === $old->id ? null : $kept;
    }

    /**
     * ¿Son el mismo número o la misma página? En WhatsApp manda el teléfono: el mismo puede volver con otro ID de Meta, y en
     * Imagina Whats el mismo ID puede ser hoy otro teléfono.
     */
    private static function sameLine(ChannelAccount $a, ChannelAccount $b): bool
    {
        $sameId = $a->external_id !== null && $a->external_id === $b->external_id;
        [$x, $y] = [ChannelAccount::digits($a->identity), ChannelAccount::digits($b->identity)];

        return match ($a->provider) {
            'meta_cloud' => $x !== null && $y !== null ? $x === $y : $sameId,
            ChannelAccount::IMAGINA_WHATS => $sameId && $x !== null && $x === $y,
            default => $sameId,
        };
    }

    /** @return int los chats que pasaron; mientras lleguen a `$chats`, falta otra vuelta */
    public function handle(ChannelAccount $old, ChannelAccount $kept, int $chats = 2000): int
    {
        if ($old->status !== 'disconnected' || $old->id === $kept->id || $old->workspace_id !== $kept->workspace_id || ! self::sameLine($old, $kept)) {
            throw new \InvalidArgumentException('Solo se unen dos cuentas del mismo número o página del mismo negocio.');
        }
        $this->settings($old, $kept);
        DB::transaction(fn () => $this->record($old, $kept, array_filter(['moved' => $this->tables($old, $kept) + $this->templates($old, $kept)])));
        $done = 0;
        do {
            $count = DB::transaction(fn (): int => $this->chats($old, $kept, min(self::CHATS, $chats - $done)), 3);
            $done += $count;
        } while ($count > 0 && $done < $chats);
        if ($count > 0) {
            return $done; // quedan chats para la próxima vuelta
        }
        foreach (['in', 'out'] as $direction) {
            $this->messages($old, $kept, $direction);
        }
        DB::transaction(function () use ($old, $kept): void {
            $old->config = $old->configToKeep(); // la constancia nunca guarda un token, ni cifrado
            $this->record($old, $kept, ['account' => $old->getAttributes()]);
            DB::table('channel_accounts')->where('id', $old->id)->delete();
            $this->audit->handle('channel.joined', $kept, ['provider' => $kept->provider], $kept->workspace_id);
        });

        return $done;
    }

    /**
     * Devuelve a la cuenta vieja lo que se había unido, de la última tanda a la primera. Los ajustes que la nombraban siguen con
     * la que quedó, y lo repetido que se descartó no vuelve. Las dos no se vuelven a unir solas.
     */
    public function undo(ChannelAccount $kept, string $droppedId): bool
    {
        $batches = ChannelAccountMerge::query()->where('kept_id', $kept->id)->where('dropped_id', $droppedId)->whereNull('reverted_at')->orderByDesc('id')->get();
        DB::transaction(function () use ($batches, $kept, $droppedId): void {
            foreach ($batches as $batch) {
                $snapshot = (array) $batch->snapshot;
                if (isset($snapshot['account'])) {
                    DB::table('channel_accounts')->insert((array) $snapshot['account']);
                }
                foreach ((array) ($snapshot['moved'] ?? []) as $table => $ids) {
                    $this->repoint((string) $table, (array) $ids, $droppedId);
                }
                $before = fn (array $chats): Builder => DB::table('messages')->where('workspace_id', $kept->workspace_id)->whereIn('conversation_id', $chats)
                    ->where('channel_account_id', $kept->id)->where('created_at', '<=', $batch->created_at);
                foreach (array_chunk((array) ($snapshot['moved']['conversations'] ?? []), self::CHATS) as $chats) {
                    $before($chats)->update(['channel_account_id' => $droppedId]);
                }
                foreach ((array) ($snapshot['joined'] ?? []) as $joined) {
                    $theirs = $joined['dropped']['channel_account_id'] === $droppedId;
                    foreach ($joined['children'] as $table => $ids) {
                        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                            DB::table($table)->whereIn('id', $chunk)->update([ContactTables::CHATS[$table] => $joined['dropped']['id']] + ($table === 'messages' && $theirs ? ['channel_account_id' => $droppedId] : []));
                        }
                    }
                    if (! $theirs) {
                        $before([$joined['kept']])->update(['channel_account_id' => $droppedId]);
                        DB::table('conversations')->where('id', $joined['kept'])->update(['channel_account_id' => $droppedId]);
                    }
                    DB::table('conversations')->insert($joined['dropped']);
                }
                $batch->forceFill(['reverted_at' => now()])->save();
            }
        });

        return $batches->isNotEmpty();
    }

    /** Los ajustes guardan el ID público: se cambia el ULID, que no se repite, sin tocar lo demás del texto. */
    private function settings(ChannelAccount $old, ChannelAccount $kept): void
    {
        foreach (self::SETTINGS as [$table, $column]) {
            $owner = $table === 'workspaces' ? 'id' : 'workspace_id';
            DB::update("UPDATE `{$table}` SET `{$column}` = REPLACE(`{$column}`, ?, ?) WHERE `{$owner}` = ? AND `{$column}` LIKE ?", [$old->id, $kept->id, $old->workspace_id, '%'.$old->id.'%']);
        }
        // Las versiones publicadas de la IA van cifradas.
        AgentVersion::query()->lazyById(50)->each(function (AgentVersion $version) use ($old, $kept): void {
            $json = (string) json_encode($version->snapshot, JSON_UNESCAPED_UNICODE);
            if (str_contains($json, $old->id)) {
                $version->forceFill(['snapshot' => json_decode(str_replace($old->id, $kept->id, $json), true)])->saveQuietly();
            }
        });
    }

    /** @return array<string, list<string>> lo que pasó, por tabla */
    private function tables(ChannelAccount $old, ChannelAccount $kept): array
    {
        $moved = [];
        foreach (self::MOVE as $table) {
            $moved[$table] = array_values($this->of($table, $old)->pluck('id')->map(fn ($v) => (string) $v)->all());
        }
        if ($moved['wa_forms'] !== [] && $old->credential('waba_id') !== $kept->credential('waba_id')) {
            // Un formulario publicado es de la cuenta de WhatsApp de Meta: en otra se vuelve a publicar.
            DB::table('wa_forms')->whereIn('id', $moved['wa_forms'])->where('status', WaForm::PUBLISHED)->update(['status' => WaForm::RETIRED]);
        }
        foreach (self::MOVE_UNLESS as $table => $rule) {
            $columns = ['id', $rule['by'], ...$rule['latest']];
            $newest = fn (?stdClass $row): string => $row === null ? '' : max(array_map(fn (string $c) => (string) $row->{$c}, $rule['latest']));
            $mine = $this->of($table, $kept)->get($columns)->keyBy($rule['by']);
            $pass = [];
            $drop = [];
            foreach ($this->of($table, $old)->get($columns) as $row) {
                $same = $row->{$rule['by']} === null ? null : $mine->get($row->{$rule['by']});
                if ($same === null || $newest($row) > $newest($same)) {
                    $pass[] = (string) $row->id;
                    $drop[] = $same === null ? null : (string) $same->id;
                } else {
                    $drop[] = (string) $row->id;
                }
            }
            foreach (array_chunk(array_filter($drop), self::CHUNK) as $chunk) {
                DB::table($table)->whereIn('id', $chunk)->delete();
            }
            $moved[$table] = $pass;
        }
        foreach ($moved as $table => $ids) {
            $this->repoint($table, $ids, $kept->id);
        }

        return array_filter($moved);
    }

    /**
     * Las plantillas de Meta: la que está en las dos queda en una, y lo que la usaba apunta a esa. La que solo estaba en la
     * vieja, si la que queda ya trajo las suyas, no existe en Meta: pasa marcada, para que no salga y se pueda volver a enviar.
     *
     * @return array<string, list<string>>
     */
    private function templates(ChannelAccount $old, ChannelAccount $kept): array
    {
        $key = fn (stdClass $t): string => $t->name.'|'.$t->language;
        $columns = ['id', 'name', 'language', 'synced_at', 'meta_template_id'];
        $mine = $this->of('wa_templates', $kept)->get($columns)->keyBy($key);
        $synced = $mine->contains(fn (stdClass $t): bool => $t->synced_at !== null);
        $pass = [];
        foreach ($this->of('wa_templates', $old)->get($columns) as $template) {
            $same = $mine->get($key($template));
            if ($same !== null) {
                DB::table('templates')->where('workspace_id', $old->workspace_id)->where('wa_template_id', $template->id)->update(['wa_template_id' => $same->id]);
                DB::table('templates')->where('workspace_id', $old->workspace_id)->where('wa_next_template_id', $template->id)->update(['wa_next_template_id' => $same->id]);
                DB::table('wa_templates')->where('id', $template->id)->delete();

                continue;
            }
            if ($synced && $template->meta_template_id !== null) {
                DB::table('wa_templates')->where('id', $template->id)->update(['status' => 'DELETED']);
            }
            $pass[] = (string) $template->id;
        }
        $this->repoint('wa_templates', $pass, $kept->id);

        return array_filter(['wa_templates' => $pass]);
    }

    private function chats(ChannelAccount $old, ChannelAccount $kept, int $limit): int
    {
        $rows = $this->of('conversations', $old)->orderBy('contact_id')->limit($limit)->lockForUpdate()->get();
        $mine = $this->of('conversations', $kept)->whereIn('contact_id', $rows->pluck('contact_id')->all())->lockForUpdate()->get()->keyBy('contact_id');
        $move = [];
        $joined = [];
        foreach ($rows as $chat) {
            $other = $mine->get($chat->contact_id);
            if ($other === null) {
                $move[] = (string) $chat->id;

                continue;
            }
            $entry = JoinChats::handle($old->workspace_id, self::settled($chat, $other), $other, ['channel_account_id' => $kept->id]);
            if ($entry['dropped']['id'] === $chat->id) {
                $entry['dropped'] = (array) $chat;
            }
            // Sin los textos que dejó la IA sobre la persona: la constancia solo lleva IDs y estados.
            $entry['dropped'] = array_replace($entry['dropped'], ['handoff_summary' => null, 'ai_transfer' => null]);
            unset($entry['kept_contact']);
            $joined[] = $entry;
        }
        $this->repoint('conversations', $move, $kept->id);
        foreach (array_chunk([...$move, ...array_column($joined, 'kept')], 10) as $ids) {
            DB::table('messages')->where('workspace_id', $old->workspace_id)->whereIn('conversation_id', $ids)->where('channel_account_id', $old->id)->update(['channel_account_id' => $kept->id]);
        }
        $this->record($old, $kept, array_filter(['moved' => array_filter(['conversations' => $move]), 'joined' => $joined]));

        return $rows->count();
    }

    /**
     * El chat de la cuenta vieja, como cerrado si con esa persona ya se siguió hablando por la que queda: que no vuelva a la
     * bandeja como pendiente ni sume mensajes sin leer de hace meses.
     */
    private static function settled(stdClass $chat, stdClass $current): stdClass
    {
        $last = max((string) $chat->last_inbound_at, (string) $chat->last_message_at);
        if (max((string) $current->last_outbound_at, (string) ($current->status === 'closed' ? $current->last_message_at : '')) <= $last) {
            return $chat;
        }
        $chat = clone $chat;
        $chat->status = 'closed';
        $chat->unread_count = 0;
        $chat->awaiting_since = null;
        $chat->ai_hold = null;

        return $chat;
    }

    /**
     * Los mensajes que no estaban en un chat (campañas y automatizaciones). Por fecha, con el índice (negocio, dirección,
     * fecha): la tabla no tiene uno por cuenta.
     */
    private function messages(ChannelAccount $old, ChannelAccount $kept, string $direction): void
    {
        $from = null;
        do {
            $rows = $this->of('messages', $old)->where('direction', $direction)->when($from !== null, fn (Builder $q) => $q->where('created_at', '>=', $from))
                ->orderBy('created_at')->limit(self::CHUNK)->get(['id', 'created_at']);
            $ids = $rows->pluck('id')->map(fn ($v) => (string) $v)->all();
            if ($ids !== []) {
                DB::transaction(function () use ($old, $kept, $ids): void {
                    $this->repoint('messages', $ids, $kept->id);
                    $this->record($old, $kept, ['moved' => ['messages' => $ids]]);
                });
                $from = $rows->last()?->created_at;
            }
        } while (count($ids) === self::CHUNK);
    }

    private function of(string $table, ChannelAccount $account): Builder
    {
        return DB::table($table)->where('workspace_id', $account->workspace_id)->where('channel_account_id', $account->id);
    }

    /** @param array<array-key, mixed> $ids */
    private function repoint(string $table, array $ids, string $accountId): void
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            DB::table($table)->whereIn('id', $chunk)->update(['channel_account_id' => $accountId]);
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function record(ChannelAccount $old, ChannelAccount $kept, array $snapshot): void
    {
        if ($snapshot !== []) {
            ChannelAccountMerge::query()->create(['workspace_id' => $old->workspace_id, 'kept_id' => $kept->id, 'dropped_id' => $old->id, 'snapshot' => $snapshot]);
        }
    }
}
