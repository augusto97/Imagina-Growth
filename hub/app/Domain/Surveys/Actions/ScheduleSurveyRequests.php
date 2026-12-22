<?php

declare(strict_types=1);

namespace App\Domain\Surveys\Actions;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Commerce\Models\Order;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Surveys\Models\SurveyDefinition;
use App\Domain\Surveys\Models\SurveyRequest;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Programa las encuestas NPS y CSAT activas (M15, flujo 17), N días después del evento elegido: una por encuesta y
 * pedido (entrega o pago) o, en un negocio de servicios (0.78.0), una por cita cumplida o lead ganado.
 * Corre dentro del contexto del espacio de trabajo.
 */
final class ScheduleSurveyRequests
{
    /** Quien va cada semana a su cita no recibe la misma pregunta cada semana. */
    public const SERVICE_EVERY_DAYS = 30;

    /** @return list<SurveyRequest> */
    public function handle(Workspace $workspace, Order $order, string $trigger, ?CarbonImmutable $now = null): array
    {
        if ($order->contact_id === null || in_array($order->status, ['cancelled', 'refunded', 'failed', 'trash'], true)) {
            return [];
        }

        return $this->schedule($workspace, $trigger, $order->contact_id, $order->site_id, 'order_id', $order->id, $now ?? CarbonImmutable::now());
    }

    /** @return list<SurveyRequest> */
    public function forService(Workspace $workspace, Appointment|Lead $subject, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        if ($subject instanceof Lead) {
            return $subject->won_at === null ? [] : $this->schedule($workspace, 'lead_won', $subject->contact_id, $subject->site_id, 'lead_id', $subject->id, $now);
        }

        return $subject->status !== 'completed' ? []
            : $this->schedule($workspace, 'appointment', $subject->contact_id, BookingSettings::site($workspace)?->id, 'appointment_id', $subject->id, $now);
    }

    /**
     * @param  'order_id'|'appointment_id'|'lead_id'  $column
     * @return list<SurveyRequest>
     */
    private function schedule(Workspace $workspace, string $trigger, string $contactId, ?string $siteId, string $column, string $subjectId, CarbonImmutable $now): array
    {
        $out = [];
        $surveys = SurveyDefinition::query()->whereIn('kind', NpsSurvey::KINDS)->where('status', 'active')->get();
        foreach ($surveys as $survey) {
            $t = NpsSurvey::trigger($survey);
            if ($t['after'] !== $trigger) {
                continue;
            }
            $existing = SurveyRequest::query()->where('survey_id', $survey->id)->where($column, $subjectId)->first();
            if ($existing !== null) {
                $out[] = $existing;

                continue;
            }
            if ($column !== 'order_id' && $this->askedRecently($survey, $contactId, $now)) {
                continue;
            }
            $at = $now->addDays($t['days']);
            try {
                $out[] = SurveyRequest::query()->create([
                    'workspace_id' => $workspace->id,
                    'survey_id' => $survey->id,
                    'site_id' => $siteId,
                    'contact_id' => $contactId,
                    $column => $subjectId,
                    'status' => 'scheduled',
                    'scheduled_for' => $at,
                    'expires_at' => $at->addDays(30),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Otro proceso la programó al mismo tiempo.
            }
        }

        return $out;
    }

    /** Ya se le programó o se le envió esta encuesta hace poco. */
    private function askedRecently(SurveyDefinition $survey, string $contactId, CarbonImmutable $now): bool
    {
        return SurveyRequest::query()->where('contact_id', $contactId)->where('survey_id', $survey->id)
            ->whereIn('status', ['scheduled', 'sent', 'answered'])->where('created_at', '>', $now->subDays(self::SERVICE_EVERY_DAYS))->exists();
    }
}
