<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Intelligence\Ai\Agent\Support\QualityTrends;
use App\Domain\Intelligence\Ai\Features\Analyst\WeeklyAnalyst;
use App\Domain\Reports\Mail\WeeklyReportMail;
use App\Domain\Reports\Support\ReportEmails;
use App\Domain\Services\Leads\Support\LeadFunnelReport;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Envía el resumen semanal a los dueños del espacio de trabajo que no lo apagaron (`ReportEmails`) y lo registra en
 * report_deliveries. Idempotente por semana.
 */
final class SendWeeklyReport
{
    public function __construct(
        private readonly WeeklyReport $report,
        private readonly WeeklyAnalyst $analyst,
        private readonly LeadFunnelReport $leads,
        private readonly QualityTrends $quality,
        private readonly CurrentWorkspace $current,
        private readonly Branding $branding,
    ) {}

    /** @return array{status: string, recipients: list<string>, delivery_id: string|null} */
    public function handle(Workspace $workspace, ?CarbonImmutable $weekStart = null, bool $force = false): array
    {
        $weekStart ??= WeeklyReport::lastWeekStart($workspace);
        $existing = DB::table('report_deliveries')->where('workspace_id', $workspace->id)->where('kind', 'weekly')
            ->where('period_start', $weekStart->toDateString())->first();
        if ($existing !== null && $existing->delivered_at !== null && ! $force) {
            return ['status' => 'already_sent', 'recipients' => [], 'delivery_id' => (string) $existing->id];
        }

        $recipients = ReportEmails::recipients($workspace, 'weekly');
        // Reenviar manda lo que ya se escribió de esa semana (0.84.0): antes volvía a pagar la IA y le ponía a una semana vieja las
        // recomendaciones de hoy. El texto es el que muestra Informes, también si alguien lo volvió a escribir.
        $sent = $existing === null ? null : json_decode((string) $existing->facts, true);
        $again = is_array($sent) && isset($sent['workspace'], $sent['numbers'], $sent['period'], $sent['action']);
        $facts = $again ? $sent : $this->report->facts($workspace, $weekStart);
        // Fase 4: el análisis del analista con IA (o su plantilla sin IA) va en el mismo correo.
        $analysis = $this->analyst->handle($workspace, $weekStart, false, $facts);
        $facts['analysis'] = [
            'id' => $analysis->publicId(), 'body' => $analysis->body_markdown, 'actions' => $analysis->actions ?? [], 'source' => $analysis->source,
        ];
        if (! $again) {
            // El embudo de leads del lunes (M18): consultas → … → ganados, dónde se cae y por qué.
            $facts['leads'] = $this->leads->forWeek($workspace, $weekStart);
            // «Qué cambió esta semana» en los chats (0.18.0): solo si hubo chats calificados.
            $facts['conversations'] = $this->conversations($workspace, $weekStart);
        }
        $brand = $this->branding->for($workspace);
        foreach ($recipients as $user) {
            Mail::to($user->email)->locale(WorkspaceLocale::of($workspace))->queue(new WeeklyReportMail($facts, $user->name, $brand));
        }

        $id = $existing->id ?? strtoupper((string) Str::ulid());
        DB::table('report_deliveries')->updateOrInsert(
            ['workspace_id' => $workspace->id, 'kind' => 'weekly', 'period_start' => $weekStart->toDateString()],
            [
                'id' => $id,
                'period_end' => $weekStart->addDays(6)->toDateString(),
                'facts' => json_encode($facts, JSON_UNESCAPED_UNICODE),
                'recipients' => json_encode($recipients->map(fn (User $u) => $u->publicId())->all()),
                'delivered_at' => $recipients->isEmpty() ? null : now(),
                'updated_at' => now(),
                'created_at' => $existing->created_at ?? now(),
            ],
        );

        if ($recipients->isNotEmpty()) {
            $analysis->forceFill(['delivered_at' => now()])->save();
        }

        return ['status' => $recipients->isEmpty() ? 'no_recipients' : 'sent', 'recipients' => array_values($recipients->map(fn (User $u) => $u->email)->all()), 'delivery_id' => (string) $id];
    }

    /**
     * Los chats calificados de la semana (0.18.0, inteligencia.md §6.15): la nota, lo que resolvió la IA, los temas y lo
     * que cambió, escrito solo con cifras de los hechos. Null si no hubo chats calificados.
     *
     * @return array<string, mixed>|null
     */
    private function conversations(Workspace $workspace, CarbonImmutable $weekStart): ?array
    {
        return $this->current->run($workspace, function () use ($workspace, $weekStart): ?array {
            $week = $this->quality->week($workspace->id, (string) $workspace->currency, $weekStart, false);
            if ((int) ($week['facts']['esta_semana']['chats_calificados'] ?? 0) === 0) {
                return null;
            }

            return ['facts' => $week['facts'], 'text' => $week['text'], 'source' => $week['source']];
        });
    }

    /**
     * ¿Le toca? Los lunes desde las 07:00 en la zona del espacio de trabajo (inteligencia.md §6.2). Desde las 7 y no
     * solo a las 7: si el programador se atrasó esa hora, el informe sale en la siguiente. `attempted()` evita repetir.
     */
    public static function isDue(Workspace $workspace, ?CarbonImmutable $now = null): bool
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone($workspace->timezone ?: 'UTC');

        return $local->isMonday() && $local->hour >= 7;
    }

    /** Ya se armó el informe de esta semana (enviado o sin destinatarios): el envío automático no lo repite. */
    public static function attempted(Workspace $workspace, ?CarbonImmutable $now = null): bool
    {
        return DB::table('report_deliveries')->where('workspace_id', $workspace->id)->where('kind', 'weekly')
            ->where('period_start', WeeklyReport::lastWeekStart($workspace, $now)->toDateString())->exists();
    }
}
