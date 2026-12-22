<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/**
 * Meta restringe, suspende o devuelve una cuenta de WhatsApp (`account_update`, 0.77.0): queda guardado en cada número de esa
 * cuenta (`channel_accounts.restriction`) lo que no puede hacer y hasta cuándo, y se avisa una vez por negocio.
 *
 * Una restricción se quita sola al vencer (`igr:whatsapp:numbers`, cada hora: Meta no manda otro aviso) y una suspensión, cuando
 * Meta la levanta (`REINSTATE`) o cuando dice que la cuenta ya puede enviar (`recheck`). En la auditoría queda solo el tipo de aviso.
 */
final class RestrictWhatsAppAccount
{
    public const RESTRICTION = 'ACCOUNT_RESTRICTION';

    public const VIOLATION = 'ACCOUNT_VIOLATION';

    public const DISABLED = 'DISABLED_UPDATE';

    public const EVENTS = [self::RESTRICTION, self::VIOLATION, self::DISABLED];

    public function __construct(private readonly CurrentWorkspace $current, private readonly ConnectionAlerts $alerts, private readonly RecordAuditLog $audit) {}

    /**
     * @param  array<string, int|null>  $blocks  lo que frena (`WhatsAppRestriction::blocksFrom`)
     * @param  string|null  $ban  `waba_ban_state`: DISABLE, SCHEDULE_FOR_DISABLE o REINSTATE
     * @return int números que cambiaron
     */
    public function handle(string $waba, string $event, array $blocks = [], ?string $ban = null, ?int $at = null): int
    {
        $at ??= CarbonImmutable::now()->getTimestamp();
        $next = match (true) {
            $event === self::DISABLED && $ban === 'REINSTATE' => null,
            $event === self::DISABLED && $ban === 'DISABLE' => ['event' => $event, 'blocks' => [WhatsAppRestriction::START => null, WhatsAppRestriction::REPLY => null, WhatsAppRestriction::CALLS => null], 'at' => $at],
            $event === self::DISABLED && $ban === 'SCHEDULE_FOR_DISABLE' => ['event' => $event, 'scheduled' => true, 'at' => $at],
            // La infracción sola no prohíbe nada: si trae castigo, llega aparte como restricción.
            $event === self::VIOLATION => ['event' => $event, 'violation' => true, 'at' => $at],
            $event === self::RESTRICTION && $blocks !== [] => ['event' => $event, 'blocks' => $blocks, 'at' => $at],
            default => false, // un aviso que no frena nada de lo que se envía
        };
        if ($next === false) {
            return 0;
        }
        $count = 0;
        $told = [];
        $accounts = ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->where('status', '!=', 'disconnected')->orderBy('id')->get()
            ->filter(fn (ChannelAccount $a): bool => $a->credential('waba_id') === $waba);
        foreach ($accounts as $account) {
            $before = $account->restriction;
            if ((int) ($before['at'] ?? 0) > $at || ($next === null && $before === null)) {
                continue; // un aviso viejo que llegó tarde, o nada que quitar
            }
            // Una infracción no borra la restricción que ya tiene; una restricción nueva se suma a la que siga vigente.
            $restriction = match (true) {
                $next === null => null,
                isset($next['violation']) => $before !== null && WhatsAppRestriction::active($account) ? $before : $next,
                isset($next['scheduled'], $before['blocks']) => $before + ['scheduled' => true],
                isset($next['blocks']) && is_array($before['blocks'] ?? null) => ['blocks' => self::merge($before['blocks'], $next['blocks'])] + $next,
                default => $next,
            };
            if (self::same($before, $restriction)) {
                continue; // Meta repitió el aviso
            }
            $workspace = Workspace::query()->find($account->workspace_id);
            if ($workspace === null) {
                continue;
            }
            $this->current->run($workspace, function () use ($workspace, $account, $restriction, $event, &$told): void {
                $account->forceFill(['restriction' => $restriction])->save();
                $this->audit->handle($restriction === null ? 'channel.restriction_lifted' : 'channel.restricted', $account, ['event' => $event], $workspace->id);
                if ($restriction === null) {
                    ChannelHealth::release($account, PolicyDecision::CHANNEL_RESTRICTED);
                }
                if (! isset($told[$workspace->id])) {
                    $told[$workspace->id] = true; // la sanción es de la cuenta: un aviso aunque tenga varios números
                    $this->alerts->channelRestricted($account, $restriction !== null ? WhatsAppRestriction::message($account, (string) ($workspace->timezone ?: 'America/Bogota')) : null);
                }
            });
            $count++;
        }

        return $count;
    }

    /** ¿Ya venció todo lo que tenía? Se quita, sale lo que esperaba y se avisa. Corre cada hora. */
    public function expire(ChannelAccount $account): bool
    {
        if ($account->restriction === null || WhatsAppRestriction::active($account)) {
            return false;
        }
        // Una infracción sola era un aviso, no una prohibición: se deja ver una semana y no hay nada que levantar.
        $violation = isset($account->restriction['violation']);
        if ($violation && (int) ($account->restriction['at'] ?? 0) > CarbonImmutable::now()->subDays(WhatsAppRestriction::VIOLATION_DAYS)->getTimestamp()) {
            return false;
        }
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return false;
        }
        $this->current->run($workspace, function () use ($workspace, $account, $violation): void {
            $waba = $account->credential('waba_id');
            $account->forceFill(['restriction' => null])->save();
            ChannelHealth::release($account, PolicyDecision::CHANNEL_RESTRICTED);
            if ($violation) {
                return;
            }
            $this->audit->handle('channel.restriction_lifted', $account, ['event' => 'expired'], $workspace->id);
            // El último número de la cuenta en quedar libre es el que avisa.
            $others = ChannelAccount::query()->where('provider', 'meta_cloud')->whereKeyNot($account->id)->whereNotNull('restriction')->get()
                ->contains(fn (ChannelAccount $a): bool => $a->credential('waba_id') === $waba);
            if (! $others) {
                $this->alerts->channelRestricted($account, null);
            }
        });

        return true;
    }

    /**
     * ¿Meta ya la devolvió? Se le pregunta cada hora, en «Comprobar conexión» y al volver a conectar el número, porque el aviso
     * se pierde si llegó mientras estaba desconectado. Al reconectar, si Meta no contesta con el bloqueo, lo que no tiene fecha
     * se quita: si sigue, el próximo rechazo lo vuelve a poner. Lo que vence solo (`until`) espera su fecha si Meta no dice nada.
     */
    public function recheck(ChannelAccount $account, MetaCloudDriver $meta, bool $reconnected = false): bool
    {
        $before = $account->restriction;
        $blocks = is_array($before['blocks'] ?? null) ? $before['blocks'] : [];
        if ($before === null || ($blocks === [] && ! ($reconnected && isset($before['scheduled'])))) {
            return false;
        }
        $can = $meta->canSend($account);
        $start = WhatsAppRestriction::START;
        $reply = WhatsAppRestriction::REPLY;
        $suspended = array_key_exists($start, $blocks) && $blocks[$start] === null && array_key_exists($reply, $blocks) && $blocks[$reply] === null;
        $left = match (true) {
            // Una cuenta suspendida no puede enviar nada: si puede, aunque sea con límites, ya la devolvieron.
            $suspended && in_array($can, ['AVAILABLE', 'LIMITED'], true) => [],
            $can === 'AVAILABLE' => array_diff_key($blocks, [$start => true, $reply => true]), // de las llamadas no dice nada
            default => $blocks,
        };
        $next = $before;
        if ($reconnected && $can !== 'BLOCKED') {
            $left = array_filter($left, fn ($until): bool => $until !== null);
            unset($next['scheduled']);
        }
        if ($left === $blocks && $next === $before) {
            return false;
        }
        $next['blocks'] = $left;
        $next = $left === [] && ! isset($next['scheduled']) ? null : $next;
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return false;
        }
        $this->current->run($workspace, function () use ($workspace, $account, $next, $can): void {
            $account->forceFill(['restriction' => $next])->save();
            if ($next === null) {
                ChannelHealth::release($account, PolicyDecision::CHANNEL_RESTRICTED);
                $this->audit->handle('channel.restriction_lifted', $account, ['event' => 'checked'], $workspace->id);
                if ($can !== null) {
                    $this->alerts->channelRestricted($account, null);
                }
            }
        });

        return true;
    }

    /**
     * @param  array<string, int|null>  $before
     * @param  array<string, int|null>  $next
     * @return array<string, int|null>
     */
    private static function merge(array $before, array $next): array
    {
        $now = CarbonImmutable::now()->getTimestamp();

        return $next + array_filter($before, fn ($until): bool => $until === null || $until > $now);
    }

    /**
     * @param  array<string, mixed>|null  $a
     * @param  array<string, mixed>|null  $b
     */
    private static function same(?array $a, ?array $b): bool
    {
        return array_diff_key($a ?? [], ['at' => true, 'event' => true]) == array_diff_key($b ?? [], ['at' => true, 'event' => true]) && ($a === null) === ($b === null);
    }
}
