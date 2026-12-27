<?php

declare(strict_types=1);

namespace App\Domain\Billing\Platform;

use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Ids\PrefixedId;
use App\Support\Monitor\TaskFailures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lo que está fallando ahora en toda la plataforma (0.84.0), para la tarjeta «Por resolver» de Plataforma → Instalación: qué, en
 * qué negocio, desde cuándo y dónde se arregla. Primero lo del servidor (`PlatformAlerts`), luego las tareas que fallan vuelta
 * tras vuelta (`TaskFailures`) y lo de cada cliente: canales que no envían, conexiones vencidas y claves de IA que no sirven.
 *
 * Lo del cliente ya se lo avisó su propio negocio (`ConnectionAlerts`): aquí es para ayudarlo antes de que llame. Nunca lleva
 * números, correos ni nombres de personas. Son consultas fijas, sin importar cuántos clientes haya.
 */
final class PlatformIssues
{
    public const LIMIT = 50;

    public function __construct(private readonly PlatformAlerts $alerts, private readonly TaskFailures $tasks) {}

    /** @return list<array{key: string, kind: string, title: string, detail: string, workspace: array{id: string, name: string, account: string}|null, since: string|null, link: string|null}> */
    public function all(): array
    {
        $rows = [...$this->server(), ...$this->failing(), ...$this->channels(), ...$this->connections(), ...$this->aiKeys()];
        $workspaces = Workspace::query()->whereIn('id', array_filter(array_column($rows, 'workspace_id')))->where('status', '!=', WorkspaceClosure::STATUS)
            ->get(['id', 'name', 'account_id'])->keyBy('id');
        $issues = [];
        foreach ($rows as $row) {
            $id = $row['workspace_id'];
            unset($row['workspace_id']);
            $workspace = $id === null ? null : $workspaces->get($id);
            if ($id !== null && $workspace === null) {
                continue; // un negocio cerrado o borrado
            }
            $issues[] = ['workspace' => $workspace === null ? null : ['id' => $workspace->publicId(), 'name' => $workspace->name, 'account' => PrefixedId::encode('acc', $workspace->account_id)],
                'since' => $row['since'] === null ? null : CarbonImmutable::parse($row['since'])->toIso8601String()] + $row;
        }

        return array_slice($issues, 0, self::LIMIT);
    }

    /** @return list<array{key: string, kind: string, title: string, detail: string, workspace_id: string|null, since: mixed, link: string|null}> */
    private function server(): array
    {
        $since = DB::table('platform_alerts')->pluck('since', 'key');

        return array_values(array_map(fn (array $a): array => self::row('server', $a['key'], $a['title'], $a['detail'], null, $since[$a['key']] ?? null, $a['tab'] === 'doctor' ? null : 'pestana='.$a['tab'].(isset($a['section']) ? '&seccion='.$a['section'] : '')),
            array_filter($this->alerts->current(), fn (array $a): bool => $a['key'] !== PlatformAlerts::TASKS)));
    }

    /** @return list<array{key: string, kind: string, title: string, detail: string, workspace_id: string|null, since: mixed, link: string|null}> */
    private function failing(): array
    {
        return array_values($this->tasks->repeated()->map(fn (\stdClass $f): array => self::row('task', (string) $f->id, (string) __($f->label),
            (string) __('Falla en cada vuelta: :n seguidas. Para soporte: :task, :error.', ['n' => $f->failures, 'task' => $f->task, 'error' => $f->error]),
            $f->workspace_id === '' ? null : (string) $f->workspace_id, $f->since))->all());
    }

    /** @return list<array{key: string, kind: string, title: string, detail: string, workspace_id: string|null, since: mixed, link: string|null}> */
    private function channels(): array
    {
        $accounts = ChannelAccount::withoutWorkspaceScope()->where('status', '!=', 'disconnected')->where(fn ($q) => $q->whereNotNull('problem')->orWhereNotNull('restriction'))
            ->orderByRaw('problem_since IS NULL')->orderBy('problem_since')->limit(self::LIMIT)->get()
            ->filter(fn (ChannelAccount $a): bool => $a->problem !== null || WhatsAppRestriction::visible($a));
        // Las que Meta desconectó: mientras el negocio las vea en su Inicio.
        $gone = ChannelAccount::withoutWorkspaceScope()->where('status', 'disconnected')->whereColumn('alert_state', 'status')
            ->where('alert_sent_at', '>=', now()->subDays(ConnectionAlerts::CHANNEL_NOTICE_DAYS))->orderBy('alert_sent_at')->limit(self::LIMIT)->get();
        $back = $this->reconnected($gone);

        return array_values($accounts->concat($gone->reject(fn (ChannelAccount $a): bool => $back->has($a->workspace_id.'|'.$a->provider.'|'.$a->external_id)))->map(fn (ChannelAccount $a): array => self::row('channel', $a->publicId(),
            (string) match (true) {
                $a->status === 'disconnected' => __('Se desconectó :channel', ['channel' => $a->channel->label()]),
                $a->problem === ChannelFault::QUIET => __('Dejaron de llegar correos a una dirección del negocio'),
                $a->problem !== null => __(':channel no está enviando', ['channel' => mb_strtoupper(mb_substr($a->channel->label(), 0, 1)).mb_substr($a->channel->label(), 1)]),
                default => __('Meta restringió la cuenta de WhatsApp'),
            },
            (string) match (true) {
                $a->status === 'disconnected' => __('Meta quitó el acceso. El negocio tiene que conectarlo otra vez.'),
                $a->problem !== null => self::fault($a->problem),
                default => __('El motivo y hasta cuándo están en Conexiones, dentro del negocio.'),
            },
            $a->workspace_id, $a->status === 'disconnected' ? $a->alert_sent_at : ($a->problem_since ?? $a->alert_sent_at)))->all());
    }

    /**
     * El mismo número o página que el negocio ya volvió a conectar: el aviso sobra.
     *
     * @param  Collection<int, ChannelAccount>  $gone
     * @return Collection<string, mixed>
     */
    private function reconnected(Collection $gone): Collection
    {
        $ids = $gone->pluck('external_id')->filter()->unique();

        return $ids->isEmpty() ? collect() : ChannelAccount::withoutWorkspaceScope()->whereIn('workspace_id', $gone->pluck('workspace_id')->unique())->whereIn('external_id', $ids)
            ->where('status', '!=', 'disconnected')->get(['id', 'workspace_id', 'provider', 'external_id'])->keyBy(fn (ChannelAccount $a): string => $a->workspace_id.'|'.$a->provider.'|'.$a->external_id);
    }

    /** @return list<array{key: string, kind: string, title: string, detail: string, workspace_id: string|null, since: mixed, link: string|null}> */
    private function connections(): array
    {
        return array_values(OAuthConnection::withoutWorkspaceScope()->whereIn('status', [OAuthConnection::EXPIRED, OAuthConnection::ERROR])->orderBy('alert_sent_at')->limit(self::LIMIT)->get()
            ->map(fn (OAuthConnection $c): array => self::row('connection', $c->publicId(), (string) __('Venció la conexión con :provider', ['provider' => $c->label()]),
                (string) (($c->provider === ConnectionProvider::Google && $c->subject !== SheetsConnection::SUBJECT) || str_starts_with($c->subject, 'staff:')
                    ? __('El negocio tiene que conectarla otra vez. Si es la de un calendario, lo hace la persona dueña del calendario.')
                    : __('El negocio tiene que conectarla otra vez.')), $c->workspace_id, $c->alert_sent_at ?? $c->updated_at))->all());
    }

    /** @return list<array{key: string, kind: string, title: string, detail: string, workspace_id: string|null, since: mixed, link: string|null}> */
    private function aiKeys(): array
    {
        return array_values(AiProviderKey::withoutWorkspaceScope()->where('status', 'error')->orderBy('failed_at')->limit(self::LIMIT)->get()
            ->map(fn (AiProviderKey $k): array => self::row('ai', $k->publicId(), (string) __('La clave de :provider no funciona', ['provider' => AiProviders::label($k->provider)]),
                (string) __('La IA del negocio no puede responder con su clave. El motivo está en Ajustes → IA, dentro del negocio.'), $k->workspace_id, $k->alert_sent_at ?? $k->failed_at))->all());
    }

    /** El motivo en corto, para quien ayuda. El largo, con los pasos, lo ve el negocio (`ChannelFault::message`). */
    private static function fault(string $fault): string
    {
        return (string) match ($fault) {
            ChannelFault::AUTH => __('La clave o el permiso venció: hay que conectarlo otra vez.'),
            ChannelFault::PERMISSION => __('A la conexión le falta un permiso para enviar.'),
            ChannelFault::BILLING => __('La cuenta no tiene saldo o método de pago.'),
            ChannelFault::BLOCKED, ChannelFault::BANNED => __('El proveedor suspendió la cuenta o el número.'),
            ChannelFault::LIMITED => __('Meta frenó el número por bloqueos y quejas de los clientes.'),
            ChannelFault::NUMBER, ChannelFault::OFF => __('El número ya no está activo en el proveedor.'),
            ChannelFault::DOMAIN => __('Falta verificar el dominio del correo.'),
            ChannelFault::PHONE => __('El celular se desvinculó de WhatsApp.'),
            ChannelFault::QUIET => __('Casi siempre es que se apagó el reenvío en ese buzón. El negocio lo prueba en Conexiones → Correo → Recibir.'),
            default => __('A la conexión le falta un dato o está mal escrito.'),
        };
    }

    /** @return array{key: string, kind: string, title: string, detail: string, workspace_id: string|null, since: mixed, link: string|null} */
    private static function row(string $kind, string $key, string $title, string $detail, ?string $workspaceId, mixed $since, ?string $link = null): array
    {
        return ['key' => $kind.':'.$key, 'kind' => $kind, 'title' => $title, 'detail' => $detail, 'workspace_id' => $workspaceId, 'since' => $since, 'link' => $link];
    }
}
