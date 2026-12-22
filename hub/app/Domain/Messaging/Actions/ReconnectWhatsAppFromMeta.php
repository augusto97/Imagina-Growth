<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Jobs\ResubscribeWabaJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Collection;

/**
 * El dueño de un número en coexistencia cambió de celular o reinstaló WhatsApp Business (0.75.0). Meta lo saca un momento
 * (`ACCOUNT_OFFBOARDED`) y lo vuelve a conectar solo (`ACCOUNT_RECONNECTED`), casi siempre en minutos y sin decir un plazo.
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/reconnect-offboarded-coexistence-clients/
 *
 * Mientras tanto el número queda `reconnecting`: recibe, los envíos esperan (`SendMessageJob`) y sigue siendo el principal
 * si lo era. `config.reconnect.since` dice desde cuándo; un número en pausa (o con error) conserva su estado y solo lleva la
 * marca. Al dueño se le avisa una vez si pasan `meta.reconnect.alert_hours` (`check`).
 */
final class ReconnectWhatsAppFromMeta
{
    /** Antes de este tiempo no se le pregunta a Meta si ya volvió: puede contestar todavía el estado de antes. */
    private const ASK_AFTER_MINUTES = 30;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly ConnectionAlerts $alerts,
        private readonly RecordAuditLog $audit,
        private readonly MetaCloudDriver $meta,
    ) {}

    /** Meta sacó el número: a esperar. `$at` es la hora del aviso, para no hacerle caso a uno viejo que llega tarde. */
    public function offboarded(string $waba, ?int $at): void
    {
        $this->each($waba, function (ChannelAccount $account) use ($at): void {
            $back = $account->config['reconnected_at'] ?? null;
            if ($account->reconnectingSince() !== null || ($at !== null && is_int($back) && $at <= $back)) {
                return;
            }
            $account->mergeConfig(['reconnect' => ['since' => now()->getTimestamp(), 'at' => $at]]);
            $account->forceFill($account->isActive() ? ['status' => ChannelAccount::RECONNECTING, 'last_error' => null, 'alert_state' => null] : [])->save();
            $this->audit->handle('channel.reconnecting', $account, [], $account->workspace_id);
        });
    }

    /** Meta lo volvió a conectar. */
    public function reconnected(string $waba, ?int $at): void
    {
        $this->each($waba, function (ChannelAccount $account) use ($at): void {
            $out = ($account->config['reconnect'] ?? null)['at'] ?? null;
            if ($account->reconnectingSince() !== null && ! ($at !== null && is_int($out) && $at < $out)) {
                $this->restore($account, $at);
            }
        });
    }

    /**
     * Cada hora, por si el aviso de Meta se perdió: le pregunta si el número ya funciona en la API y, si no, avisa al dueño
     * cuando lleva varias horas. Devuelve true si volvió.
     */
    public function check(ChannelAccount $account): bool
    {
        $since = $account->reconnectingSince();
        $workspace = $since !== null ? Workspace::query()->find($account->workspace_id) : null;
        if ($since === null || $workspace === null || $since->greaterThan(now()->subMinutes(self::ASK_AFTER_MINUTES))) {
            return false;
        }

        return $this->current->run($workspace, function () use ($account, $since): bool {
            if ($this->meta->liveOnApi($account) === true) {
                $this->restore($account, null);

                return true;
            }
            if ($account->isReconnecting() && $since->lessThanOrEqualTo(now()->subHours((int) config('igr-messaging.meta.reconnect.alert_hours', 6)))) {
                $this->alerts->channelReconnecting($account);
            }

            return false;
        });
    }

    private function restore(ChannelAccount $account, ?int $at): void
    {
        $config = array_diff_key($account->config ?? [], ['reconnect' => true]);
        $account->forceFill(['config' => ['reconnected_at' => $at ?? now()->getTimestamp()] + $config]
            + ($account->isReconnecting() ? ['status' => 'active', 'last_error' => null, 'alert_state' => null] : []))->save();
        $this->audit->handle('channel.reconnected', $account, [], $account->workspace_id);
        // Lo que esperaba sale en la próxima vuelta de `igr:messages:requeue`, no al vencer su plazo.
        Message::query()->where('status', 'deferred')->where('channel_account_id', $account->id)
            ->where('policy_reason', PolicyDecision::CHANNEL_RECONNECTING)->update(['deferred_until' => now()]);
        ResubscribeWabaJob::dispatch($account->workspace_id, $account->id);
    }

    /**
     * Los números de esa cuenta de WhatsApp, cada uno en su espacio de trabajo. Solo los de coexistencia salen y vuelven; si
     * ninguno está marcado (conectado a mano), todos.
     *
     * @param  callable(ChannelAccount): void  $do
     */
    private function each(string $waba, callable $do): void
    {
        /** @var Collection<int, ChannelAccount> $accounts */
        $accounts = ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->where('status', '!=', 'disconnected')->orderBy('id')->get()
            ->filter(fn (ChannelAccount $a): bool => $a->credential('waba_id') === $waba);
        $coexistence = $accounts->filter(fn (ChannelAccount $a): bool => (bool) ($a->config['coexistence'] ?? false));
        foreach ($coexistence->isNotEmpty() ? $coexistence : $accounts as $account) {
            $workspace = Workspace::query()->find($account->workspace_id);
            if ($workspace !== null) {
                $this->current->run($workspace, fn () => $do($account));
            }
        }
    }
}
