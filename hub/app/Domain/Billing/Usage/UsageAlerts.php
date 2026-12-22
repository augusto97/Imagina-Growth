<?php

declare(strict_types=1);

namespace App\Domain\Billing\Usage;

use App\Domain\Billing\Mail\UsageAlertMail;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Avisos de uso al 80 % y al 100 % (M21) del volumen del plan (pedidos o contactos
 * activos) y de los correos incluidos: uno por umbral, métrica y periodo
 * (`usage_counters.alerts_sent`). Son correos de la plataforma al cliente (no salen
 * por los canales del cliente), con su marca (`Branding`).
 *
 * El cupo de IA del mes (0.77.0) también avisa: al 100 % la IA que paga el plan se detiene y el agente deja de contestar,
 * así que va además al centro de avisos de la app. Solo cuenta lo que paga la plataforma. El tope que el negocio le pone a su
 * propia clave (0.78.0, opcional) avisa igual, aparte.
 */
final class UsageAlerts
{
    public const AI = 'ai_cost_usd';

    public const OWN_AI = 'ai_own_usd';

    public function __construct(
        private readonly PlanResolver $plans,
        private readonly Branding $branding,
        private readonly AiMeter $meter,
        private readonly AiRouter $router,
    ) {}

    /** @return list<string> avisos enviados, p. ej. `orders:80` */
    public function check(Workspace $workspace, string $period): array
    {
        $row = DB::table('usage_counters')->where('workspace_id', $workspace->id)->where('period', $period)->first();
        if ($row === null) {
            return [];
        }
        $sent = json_decode((string) ($row->alerts_sent ?? '[]'), true);
        $sent = is_array($sent) ? $sent : [];
        $new = [];
        // Sin plan que rija no hay volumen que medir; el cupo de IA sí tiene un tope de fábrica (`igr-ai.monthly_budget_usd`).
        foreach ($this->plans->planFor($workspace) === null ? [] : [$this->plans->metric($workspace), 'emails'] as $metric) {
            $limit = $this->plans->limit($workspace, $metric);
            if ($limit === null || $limit <= 0) {
                continue;
            }
            $value = (int) ($row->{$metric} ?? 0);
            foreach ((array) config('igr-plans.alert_thresholds', [80, 100]) as $threshold) {
                $key = $metric.':'.(int) $threshold;
                if ($value * 100 < $limit * (int) $threshold || isset($sent[$key])) {
                    continue;
                }
                $sent[$key] = now()->toIso8601String();
                $new[] = $key;
                $this->notify($workspace, $metric, $value, $limit, (int) $threshold);
            }
        }
        foreach ([$this->ai($workspace, $period, $sent), $this->ownAi($workspace, $period, $sent)] as $ai) {
            if ($ai !== null) {
                $sent[$ai] = now()->toIso8601String();
                $new[] = $ai;
            }
        }
        if ($new !== []) {
            DB::table('usage_counters')->where('workspace_id', $workspace->id)->where('period', $period)->update(['alerts_sent' => json_encode($sent)]);
        }

        return $new;
    }

    /**
     * El umbral del cupo de IA que se alcanzó y no se había avisado: solo el más alto (de golpe del 70 al 100 % es un aviso).
     * La clave lleva el tope: si sube de plan a mitad de mes, los avisos empiezan de nuevo con el cupo nuevo.
     *
     * @param  array<string, mixed>  $sent
     */
    private function ai(Workspace $workspace, string $period, array $sent): ?string
    {
        $limit = AiAccess::platformPays() ? $this->meter->budgetFor($workspace) : 0.0;
        if ($limit <= 0) {
            return null;
        }
        $spent = $this->meter->spentThisMonth($workspace->id);
        $threshold = self::reached($spent, $limit);
        $key = self::AI.':'.$threshold.'@'.$limit;
        if ($threshold === null || isset($sent[$key])) {
            return null;
        }
        // Qué pasa con el agente: usa la clave del negocio y sigue, está apagado, o se detiene con el cupo.
        $agent = match (true) {
            ! (bool) AgentSettings::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->value('enabled') => 'off',
            $this->router->route($workspace->id)->own ?? false => 'own',
            default => 'stops',
        };
        $this->notify($workspace, self::AI, (int) floor($spent * 100 / $limit), 100, $threshold, $agent);
        $body = match (true) {
            $agent === 'own' => __('Tu agente sigue contestando con tu propia clave; se detiene lo demás que paga tu plan (análisis, redacción y resúmenes).'),
            $agent === 'off' => __('Al llegar al 100 % se detienen los análisis, la redacción y los resúmenes con IA hasta el 1 del mes. Sube de plan si los necesitas.'),
            $threshold >= 100 => __('Tu agente dejó de contestar y los chats esperan a tu equipo hasta el 1 del mes. Sube de plan para que vuelva hoy.'),
            default => __('Al llegar al 100 % tu agente deja de contestar hasta el 1 del mes. Sube de plan si lo vas a necesitar.'),
        };
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'ai.budget',
            group: 'connections',
            title: (string) ($threshold >= 100 ? __('Se acabó tu cupo de IA de este mes') : __('Ya usaste el :pct % de tu cupo de IA de este mes', ['pct' => $threshold])),
            body: (string) $body,
            path: 'facturacion',
            dedupe: 'ai.budget:'.$period.':'.$key,
        ));

        return $key;
    }

    /**
     * El tope opcional de la clave del negocio (0.78.0): mismo aviso y misma clave con el tope, por si lo cambia a mitad de mes.
     *
     * @param  array<string, mixed>  $sent
     */
    private function ownAi(Workspace $workspace, string $period, array $sent): ?string
    {
        $limit = $this->meter->ownBudget($workspace);
        if ($limit === null) {
            return null;
        }
        $spent = $this->meter->ownSpentThisMonth($workspace->id);
        $threshold = self::reached($spent, $limit);
        $key = self::OWN_AI.':'.$threshold.'@'.$limit;
        if ($threshold === null || isset($sent[$key])) {
            return null;
        }
        $stops = (bool) AgentSettings::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->value('enabled')
            && ($this->router->route($workspace->id)->own ?? false);
        $this->notify($workspace, self::OWN_AI, (int) floor($spent * 100 / $limit), 100, $threshold, $stops ? 'stops' : 'off');
        $body = match (true) {
            $threshold >= 100 && $stops => __('Tu agente dejó de contestar y los chats esperan a tu equipo hasta el 1 del mes. Sube el tope en Ajustes → IA para que vuelva hoy.'),
            $threshold >= 100 => __('Lo que usa tu clave se detuvo hasta el 1 del mes. Sube el tope en Ajustes → IA si lo necesitas hoy.'),
            $stops => __('Al llegar al 100 % tu agente deja de contestar hasta el 1 del mes. Sube el tope en Ajustes → IA si lo vas a necesitar.'),
            default => __('Al llegar al 100 % se detiene lo que usa tu clave hasta el 1 del mes. Sube el tope en Ajustes → IA si lo vas a necesitar.'),
        };
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'ai.budget',
            group: 'connections',
            title: (string) ($threshold >= 100 ? __('Tu clave de IA llegó al tope de este mes') : __('Tu clave de IA ya pasó el :pct % de tu tope del mes', ['pct' => $threshold])),
            body: (string) $body,
            path: 'ia',
            dedupe: 'ai.budget:'.$period.':'.$key,
        ));

        return $key;
    }

    /** El umbral más alto que ya se alcanzó, o null. */
    private static function reached(float $spent, float $limit): ?int
    {
        $reached = array_filter(array_map('intval', (array) config('igr-plans.alert_thresholds', [80, 100])), fn (int $t) => $spent * 100 >= $limit * $t);

        return $reached === [] ? null : max($reached);
    }

    private function notify(Workspace $workspace, string $metric, int $value, int $limit, int $threshold, string $agent = 'off'): void
    {
        $account = $workspace->account()->first();
        if ($account === null) {
            return;
        }
        $brand = $this->branding->for($workspace);
        foreach (BillingRecipients::for($account, $workspace) as $to) {
            try {
                Mail::to($to)->send(new UsageAlertMail($workspace->name, $metric, $value, $limit, $threshold, $brand, self::url($workspace, $metric === self::OWN_AI ? 'ia' : 'facturacion'), $agent, AiAccess::ownKeysAllowed()));
            } catch (Throwable $e) {
                Log::warning('igr.billing.alert_failed', ['workspace' => $workspace->id, 'metric' => $metric, 'error' => class_basename($e)]);
            }
        }
    }

    public static function url(Workspace $workspace, string $page = 'facturacion'): string
    {
        return rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/'.$page;
    }
}
