<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Flows\Health\BusinessPulse;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Dejaron de llegar correos donde siempre llegaban (0.96.0, docs/diseno/correo-que-entra.md §2): casi siempre es que alguien apagó el reenvío. Nadie
 * lo notaría, porque lo que falta no se ve. La dirección queda con ese problema (`ChannelHealth`) y se avisa una vez; el primero que vuelve a llegar
 * lo quita (`MailIsBack`).
 *
 * Si lo que está caído es la plataforma no se le dice a ningún negocio que revise su reenvío: lo sabe quien la administra (`forEveryone`).
 */
final class MailSilence
{
    public const TASK = 'igr:mail:silence';

    /** Desde cuándo no le llega a nadie. */
    private const EVERYONE = 'igr:mail:silence:everyone';

    /** A qué hora del negocio sale el aviso. */
    private const FROM_HOUR = 9;

    private const TO_HOUR = 18;

    public function __construct(private readonly CurrentWorkspace $current, private readonly ChannelHealth $health) {}

    /** Revisa todas las direcciones. Devuelve de cuántas se avisó. */
    public function watch(CarbonImmutable $now): int
    {
        if (! Reception::ready() || Reception::failing()) {
            return 0;
        }
        /** @var list<array{account: ChannelAccount, workspace: Workspace, rhythm: MailRhythm, open: bool}> $quiet */
        $quiet = [];
        $accounts = ChannelAccount::withoutWorkspaceScope()->where('provider', ChannelAccount::MAILBOX)->where('status', 'active')->whereNull('problem')->get()->keyBy('id');
        $boxes = InboundMailbox::withoutWorkspaceScope()->whereNotNull('verified_at')->whereBetween('last_received_at', [$now->subWeeks(MailRhythm::WEEKS), $now->subDay()])
            ->whereIn('channel_account_id', $accounts->modelKeys())->orderBy('id')->get()->groupBy('workspace_id');
        $workspaces = Workspace::query()->whereKey($boxes->keys()->all())->whereNull('closed_at')->get()->keyBy('id');
        KeepGoing::each(self::TASK, $workspaces, function (Workspace $workspace) use ($boxes, $accounts, $now, &$quiet): void {
            $this->current->run($workspace, function () use ($workspace, $boxes, $accounts, $now, &$quiet): void {
                $pulse = new BusinessPulse($workspace, $now);
                $today = $now->setTimezone($pulse->timezone());
                $closed = $pulse->closedSince($now->subWeeks(MailRhythm::WEEKS), season: true);
                foreach ($boxes->get($workspace->id) ?? [] as $box) {
                    $account = $accounts->get($box->channel_account_id);
                    $rhythm = $account !== null ? self::rhythm($box, $closed, $today) : null;
                    if ($rhythm !== null) {
                        $quiet[] = ['account' => $account, 'workspace' => $workspace, 'rhythm' => $rhythm, 'open' => ! isset($closed[$today->toDateString()]) && ! $today->isWeekend()
                            && $today->hour >= self::FROM_HOUR && $today->hour < self::TO_HOUR];
                    }
                }
            });
        }, fn (Workspace $workspace): array => ['workspace' => $workspace->id]);

        $told = 0;
        $last = self::lastOfAll();
        foreach (array_filter($quiet, fn (array $q): bool => $q['rhythm']->odd()) as $one) {
            if (self::allAtOnce($one, $quiet, $last)) {
                Cache::put(self::EVERYONE, $one['rhythm']->since->toIso8601String(), now()->addDays(7));
            } elseif ($one['open']) {
                $told += (int) KeepGoing::run(self::TASK, fn () => $this->current->run($one['workspace'], fn () => $this->health->report($one['account'], ChannelFault::QUIET)), ['workspace' => $one['workspace']->id]);
            }
        }

        return $told;
    }

    /** Desde cuándo no le llega nada a nadie, o null si está llegando. Lo ven Plataforma → Instalación y el aviso a quien la administra. */
    public static function forEveryone(): ?CarbonImmutable
    {
        $since = Cache::get(self::EVERYONE);
        if (! is_string($since)) {
            return null;
        }
        $since = CarbonImmutable::parse($since);
        if (self::lastOfAll()?->greaterThanOrEqualTo($since) !== true) {
            return $since;
        }
        Cache::forget(self::EVERYONE);

        return null;
    }

    /** Qué pasó y dónde mirarlo, según el servicio donde esté el buzón. */
    public static function message(ChannelAccount $account): string
    {
        $box = Mailboxes::of($account);
        $workspace = Workspace::query()->find($account->workspace_id);
        $why = (string) match ($box?->provider) {
            MailHost::GMAIL => __('Casi siempre es que se apagó el reenvío: en Gmail abre Configuración → «Ver todos los ajustes» → «Reenvío y correo POP/IMAP» y revisa que siga encendido.'),
            MailHost::WORKSPACE => __('Casi siempre es que se apagó el reenvío en Gmail, o que quien administra Google Workspace lo bloqueó. Revisa «Reenvío y correo POP/IMAP» en la configuración de ese correo.'),
            MailHost::OUTLOOK => __('Casi siempre es que se apagó el reenvío: en Outlook.com abre Configuración → Correo → «Reenvío e IMAP» y revisa que siga encendido.'),
            MailHost::M365 => __('Casi siempre es que Microsoft 365 bloqueó el reenvío hacia afuera o que alguien lo quitó. Pídele a quien lo administra que lo revise.'),
            default => __('Casi siempre es que se apagó el reenvío: revísalo donde administras ese correo (tu hosting, Zoho u otro).'),
        };
        if ($box?->last_received_at === null) {
            return $why;
        }
        $last = CarbonImmutable::instance($box->last_received_at)->setTimezone((string) ($workspace?->timezone ?: 'America/Bogota'))->settings(['locale' => 'es'])->isoFormat('dddd D [de] MMMM');

        return __('El último llegó el :date, y antes te llegaban casi todos los días.', ['date' => $last]).' '.$why;
    }

    /** @param  array<string, true>  $closed */
    private static function rhythm(InboundMailbox $box, array $closed, CarbonImmutable $today): ?MailRhythm
    {
        $from = $today->startOfDay()->subWeeks(MailRhythm::WEEKS);
        $first = $box->verified_at !== null ? CarbonImmutable::instance($box->verified_at)->setTimezone($today->getTimezone())->startOfDay() : $from;
        $from = $first->greaterThan($from) ? $first : $from; // quitarla y volver a conectarla empieza de cero
        $hours = DB::table('inbound_emails')->where('workspace_id', $box->workspace_id)->where('mailbox_id', $box->id)->where('received_at', '>=', $from->utc())
            ->where(fn ($q) => $q->where('state', '!=', InboundEmail::TAKEN)->orWhere('reason', '!=', GmailConfirmation::REASON))
            ->selectRaw("DISTINCT DATE_FORMAT(received_at, '%Y-%m-%d %H:00:00') AS at")->pluck('at');
        $got = [];
        foreach ($hours as $hour) {
            $got[CarbonImmutable::parse((string) $hour, 'UTC')->setTimezone($today->getTimezone())->toDateString()] = true;
        }

        return MailRhythm::of($got, $closed, $from, $today);
    }

    /**
     * ¿Falla la plataforma y no el reenvío de este negocio? Desde que se calló no le ha llegado nada a nadie, y a otro negocio le pasó en los mismos
     * días. Dos direcciones del mismo negocio no cuentan: a las dos se les apaga el reenvío a la vez.
     *
     * @param  array{account: ChannelAccount, workspace: Workspace, rhythm: MailRhythm, open: bool}  $one
     * @param  list<array{account: ChannelAccount, workspace: Workspace, rhythm: MailRhythm, open: bool}>  $quiet
     */
    private static function allAtOnce(array $one, array $quiet, ?CarbonImmutable $last): bool
    {
        $since = $one['rhythm']->since;

        return ($last === null || $last->lessThan($since))
            && array_filter($quiet, fn (array $q): bool => $q['workspace']->id !== $one['workspace']->id && abs($q['rhythm']->since->diffInHours($since)) <= 24) !== [];
    }

    private static function lastOfAll(): ?CarbonImmutable
    {
        $last = InboundMailbox::withoutWorkspaceScope()->max('last_received_at');

        return is_string($last) ? CarbonImmutable::parse($last, 'UTC') : null;
    }
}
