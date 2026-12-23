<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentPerformance;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Notices\Support\NoticePreferences;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * El resumen de cada mañana de las conversaciones (0.15.0, investigación de competencia #1, como el «morning briefing»
 * del agente de Meta): entre las 7:00 y las 11:00 en la zona del negocio, una vez al día, a cada dueño o administrador
 * que lo tenga en «Mis avisos» (`daily_summary`: correo encendido de fábrica, WhatsApp si lo elige y tiene su número).
 * Dice lo de las últimas 24 horas: chats que atendió la IA, cuántos resolvió sola, ventas desde conversaciones y quién
 * espera a una persona, con el enlace al Inicio. Solo hechos calculados (principio 6) y sin datos de clientes: es un aviso
 * interno con la plantilla de utilidad `team_alert`. Si no pasó nada, no sale; y dice «Buenos días», así que el del primer
 * chat de la tarde espera a la mañana siguiente. Solo cuenta como enviado el que salió: si no, lo intenta otra vez a la
 * hora siguiente (0.84.0).
 */
final class DailySummary
{
    public const HOUR = 7;

    /** Desde esta hora ya no es «Buenos días». */
    public const UNTIL = 11;

    public function __construct(
        private readonly AgentPerformance $performance,
        private readonly MoneyGenerated $money,
        private readonly MessageDispatcher $dispatcher,
        private readonly CurrentWorkspace $current,
    ) {}

    /** @return int cuántos resúmenes salieron */
    public function handle(Workspace $workspace, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $local = $now->setTimezone($tz);
        if ($local->hour < self::HOUR || $local->hour >= self::UNTIL) {
            return 0;
        }

        return $this->current->run($workspace, function () use ($workspace, $local): int {
            // Primero a quién le falta el de hoy: corre cada hora de la mañana y, si ya salió para todos, no se
            // vuelven a calcular los hechos (chats de la IA, ventas y quién espera) en cada vuelta (0.42.0).
            $owners = $workspace->users()->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])->get();
            $saved = NoticePreference::query()->whereIn('user_id', $owners->pluck('id')->all())->get()->keyBy('user_id');
            $due = [];
            foreach ($owners as $user) {
                $role = WorkspaceRole::tryFrom((string) $user->getRelationValue('pivot')?->getAttribute('role'));
                $row = $saved->get($user->id);
                $row = $row instanceof NoticePreference ? $row : null;
                $prefs = NoticePreferences::for((string) $user->id, $role, $row)['daily_summary'];
                if ((! $prefs['email'] && ! $prefs['whatsapp']) || Cache::has(self::sentKey($workspace, $local, $user))) {
                    continue;
                }
                $due[] = [$user, $prefs, $row];
            }
            if ($due === []) {
                return 0;
            }
            $facts = $this->facts($workspace, $local);
            if ($facts === null) {
                return 0;
            }
            $sent = 0;
            foreach ($due as [$user, $prefs, $row]) {
                $text = self::text($user, $facts, (string) ($workspace->currency ?: 'COP'));
                $phone = $prefs['whatsapp'] ? NoticePreferences::phone((string) $user->id, $row) : null;
                // La marca va después de enviar; la clave de cada envío ya impide que salga dos veces.
                if ($this->send($workspace, $user, $prefs['email'] ? $user->email : null, $phone, $text, $local->toDateString())) {
                    Cache::put(self::sentKey($workspace, $local, $user), 1, now()->addHours(30));
                    $sent++;
                }
            }

            return $sent;
        });
    }

    /** La marca de «ya salió el de hoy» para esa persona (una vez al día, en la fecha local del negocio). */
    private static function sentKey(Workspace $workspace, CarbonImmutable $local, User $user): string
    {
        return RedisKey::for($workspace->id, 'home:daily:'.$local->toDateString().':'.$user->id);
    }

    /**
     * Lo de las últimas 24 horas; null si no pasó nada que contar.
     *
     * @return array{attended: int, resolved_alone: int, sales_total: string, sales_orders: int, waiting: int}|null
     */
    public function facts(Workspace $workspace, CarbonImmutable $now): ?array
    {
        $from = $now->subDay();
        $ai = $this->performance->counts($from, $now);
        $sales = $this->money->fromConversations($workspace, $from, $now);
        $facts = [
            'attended' => $ai['attended'],
            'resolved_alone' => $ai['alone'],
            'sales_total' => $sales['total'],
            'sales_orders' => $sales['orders'],
            'waiting' => HomeConversations::waitingQuery($workspace->id)->count(),
        ];

        return $facts['attended'] + $facts['sales_orders'] + $facts['waiting'] > 0 ? $facts : null;
    }

    /** @param array{attended: int, resolved_alone: int, sales_total: string, sales_orders: int, waiting: int} $facts */
    public static function text(User $user, array $facts, string $currency): string
    {
        $parts = array_filter([
            $facts['attended'] > 0 ? trans_choice('home.daily.attended', $facts['attended'], ['n' => $facts['attended'], 'alone' => $facts['resolved_alone']]) : null,
            $facts['sales_orders'] > 0 ? trans_choice('home.daily.sales', $facts['sales_orders'], ['n' => $facts['sales_orders'], 'amount' => Money::format((float) $facts['sales_total'], $currency)]) : null,
            $facts['waiting'] > 0 ? trans_choice('home.daily.waiting', $facts['waiting'], ['n' => $facts['waiting']]) : __('home.daily.nobody_waiting'),
        ]);
        $first = trim(explode(' ', trim((string) $user->name))[0]);

        return __('home.daily.text', ['name' => $first !== '' ? ', '.$first : '', 'list' => implode('; ', $parts)]);
    }

    private function send(Workspace $workspace, User $user, ?string $email, ?string $phone, string $text, string $date): bool
    {
        $context = ['aviso' => [
            'titulo' => __('home.daily.title'), 'resumen' => $text, 'detalle' => $text, 'texto' => $text,
            'url' => rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId(),
        ]];
        if (is_string($phone) && $phone !== '') {
            $template = TemplateRef::resolve($workspace->id, 'whatsapp', null, TemplateRef::TEAM_ALERT);
            if ($template !== null && $this->dispatch($workspace, Channel::WhatsApp, $template, $context, $phone, "home_daily:{$user->id}:{$date}:wa")) {
                return true;
            }
        }
        if (! is_string($email) || $email === '') {
            return false;
        }
        $template = TemplateRef::resolve($workspace->id, 'email', null, TemplateRef::TEAM_ALERT);
        if ($template === null) {
            TemplateLibrary::install($workspace, TemplateRef::TEAM_ALERT, copy: true);
            $template = TemplateRef::resolve($workspace->id, 'email', null, TemplateRef::TEAM_ALERT);
        }

        return $template !== null && $this->dispatch($workspace, Channel::Email, $template, $context, $email, "home_daily:{$user->id}:{$date}:mail");
    }

    /** @param array<string, mixed> $context */
    private function dispatch(Workspace $workspace, Channel $channel, string $template, array $context, string $to, string $key): bool
    {
        try {
            return $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $workspace->id, contactId: null, channel: $channel, kind: MessageKind::Utility, sourceType: 'system',
                templateId: $template, context: $context, idempotencyKey: $key, to: $to,
            ))->sent();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
