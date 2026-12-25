<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * La salud de cada canal (0.77.0, modulos.md M07): **el** lugar donde se anota que una cuenta dejó de enviar y que volvió.
 *
 * - `failed`: un envío falló por culpa de la cuenta (`ChannelFault`, nunca de la persona ni un tropiezo del proveedor). Con
 *   una falla inequívoca, o `STRIKES` seguidas, la cuenta queda con problemas (`channel_accounts.problem`) y se avisa.
 * - `worked`: un envío bueno la limpia. Sin fallas anotadas no escribe nada.
 * - `holdUntil`: con problemas no se le insiste al proveedor con cada mensaje: sale uno de prueba cada pocos minutos y los
 *   demás esperan. Lo que se escribe en la bandeja sale siempre: quien escribe ve el error al momento.
 *
 * `status` no cambia: es lo que decide si se envía, y sin enviar nunca se sabría que la cuenta volvió.
 */
final class ChannelHealth
{
    /** Fallas seguidas de la cuenta que la dejan con problemas cuando una sola no alcanza para saberlo. */
    public const STRIKES = 3;

    public function __construct(private readonly ConnectionAlerts $alerts) {}

    /** Un envío falló por culpa de la cuenta. Devuelve si quedó (o ya estaba) con problemas. */
    public function failed(ChannelAccount $account, string $fault): bool
    {
        if (! $account->exists) {
            return false; // el correo de la plataforma no es una cuenta del negocio
        }
        $query = fn () => ChannelAccount::withoutWorkspaceScope()->whereKey($account->id);
        $query()->where('send_failures', '<', 1000)->increment('send_failures');
        $account->setAttribute('send_failures', (int) $query()->value('send_failures'))->syncOriginalAttribute('send_failures');
        if ($account->problem === null && ! ChannelFault::certain($fault) && $account->send_failures < self::STRIKES) {
            return false;
        }
        $this->report($account, $fault);

        return true;
    }

    /** La cuenta tiene ese problema: queda guardado y se avisa una vez. */
    public function report(ChannelAccount $account, string $fault): void
    {
        if (! $account->exists) {
            return;
        }
        $changed = ChannelAccount::withoutWorkspaceScope()->whereKey($account->id)->where('status', '!=', 'disconnected')
            // Una falla dudosa no cambia el motivo de una segura.
            ->where(fn ($q) => ChannelFault::certain($fault) ? $q->whereNull('problem')->orWhere('problem', '!=', $fault) : $q->whereNull('problem'))
            ->update(['problem' => $fault, 'problem_since' => $account->problem_since ?? now(), 'updated_at' => now()]) === 1;
        if (! $changed) {
            return;
        }
        $account->refresh();
        Cache::put(self::watchKey($account->workspace_id, $account->id), 1, now()->addDays(60));
        Log::warning('igr.messaging.channel_problem', ['account' => $account->id, 'provider' => $account->provider, 'problem' => $fault]);
        $this->alerts->channelProblem($account);
    }

    /**
     * Un envío salió bien. `$delivered`: lo confirmó el aviso del proveedor. Meta recibe el mensaje aunque la cuenta no
     * tenga cómo pagarlo y avisa después que no salió: con esos problemas solo vale la entrega de una plantilla.
     */
    public function worked(ChannelAccount $account, ?Message $message = null, bool $delivered = false): void
    {
        if (! $account->exists || ($account->send_failures === 0 && $account->problem === null && $account->alert_state !== ConnectionAlerts::PROBLEM)) {
            return;
        }
        if ($account->provider === 'meta_cloud' && in_array($account->problem, ChannelFault::LATE, true)
            && (! $delivered || ! isset(($message->payload ?? [])['wa']))) {
            return;
        }
        if ($account->provider === 'meta_cloud' && $account->problem === null && ! $delivered && $account->send_failures === 0) {
            return; // solo falta avisar que ya funciona, y eso lo prueba la entrega
        }
        $this->recovered($account);
    }

    /** Un mensaje de WhatsApp oficial llegó: ¿su cuenta tenía problemas? Con todo bien es una sola lectura de Redis. */
    public function delivered(Message $message): void
    {
        $id = $message->channel_account_id;
        if ($message->provider !== 'meta_cloud' || $id === null || ! Cache::has(self::watchKey($message->workspace_id, $id))) {
            return;
        }
        $account = ChannelAccount::withoutWorkspaceScope()->find($id);
        if ($account !== null) {
            $this->worked($account, $message, delivered: true);
        }
    }

    /** La cuenta funciona otra vez: se olvidan las fallas, sale lo que esperaba y se avisa si se había avisado. */
    public function recovered(ChannelAccount $account): void
    {
        if (! $account->exists) {
            return;
        }
        if ($account->send_failures > 0 || $account->problem !== null) {
            ChannelAccount::withoutWorkspaceScope()->whereKey($account->id)->update(['send_failures' => 0, 'problem' => null, 'problem_since' => null, 'updated_at' => now()]);
            $account->refresh();
        }
        Cache::forget(self::watchKey($account->workspace_id, $account->id));
        self::release($account, PolicyDecision::CHANNEL_PROBLEM);
        $this->alerts->channelRecovered($account);
    }

    /**
     * Alguien dice que ya lo arregló («Comprobar conexión», reanudar la campaña) y no hay cómo saberlo sin enviar: se vuelve a
     * intentar con todo. El aviso de que ya funciona sale con el primer envío bueno.
     */
    public function retry(ChannelAccount $account): void
    {
        if (! $account->exists || $account->problem === null) {
            return;
        }
        ChannelAccount::withoutWorkspaceScope()->whereKey($account->id)->update(['send_failures' => 0, 'problem' => null, 'problem_since' => null, 'updated_at' => now()]);
        $account->refresh();
        self::release($account, PolicyDecision::CHANNEL_PROBLEM);
    }

    /** Los mensajes que esperaban por ese motivo salen en la próxima vuelta de `igr:messages:requeue`. */
    public static function release(ChannelAccount $account, string $reason): void
    {
        Message::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->where('status', 'deferred')->where('channel_account_id', $account->id)
            ->where('policy_reason', $reason)->update(['deferred_until' => now()]);
    }

    /** Hasta cuándo espera un mensaje de una cuenta con problemas, o null si le toca salir de prueba. */
    public static function holdUntil(ChannelAccount $account): ?CarbonImmutable
    {
        if ($account->problem === null || Cache::add(RedisKey::for($account->workspace_id, 'channel_probe:'.$account->id), 1, now()->addMinutes((int) config('igr-messaging.health.probe_minutes', 5)))) {
            return null;
        }

        return self::retryAt();
    }

    public static function retryAt(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes((int) config('igr-messaging.health.retry_minutes', 15));
    }

    /**
     * Lo que ve quien contesta en la bandeja: por qué este número no está enviando (null: todo bien). `templates_only`: Meta no
     * deja iniciar conversaciones, pero responder sí.
     *
     * @return array{message: string, templates_only: bool}|null
     */
    public static function notice(ChannelAccount $account, string $timezone): ?array
    {
        if ($account->isMailbox()) {
            return null; // recibe: lo que se contesta sale por el correo del negocio (0.96.0)
        }
        if ($account->problem !== null) {
            return ['message' => ChannelFault::message($account, $account->problem), 'templates_only' => false];
        }
        $reply = WhatsAppRestriction::blocks($account, WhatsAppRestriction::REPLY);
        if (! $reply && ! WhatsAppRestriction::blocks($account, WhatsAppRestriction::START)) {
            return null;
        }

        return ['message' => WhatsAppRestriction::message($account, $timezone), 'templates_only' => ! $reply];
    }

    /** ¿Todavía se guarda un mensaje que espera desde esa hora? Un recordatorio de hace dos días ya no sirve. */
    public static function stillHolds(CarbonImmutable $since): bool
    {
        return $since->greaterThan(CarbonImmutable::now()->subHours((int) config('igr-messaging.health.hold_hours', 24)));
    }

    private static function watchKey(string $workspaceId, string $accountId): string
    {
        return RedisKey::for($workspaceId, 'channel_problem:'.$accountId);
    }
}
