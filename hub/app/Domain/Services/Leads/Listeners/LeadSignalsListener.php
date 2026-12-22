<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Listeners;

use App\Domain\Capture\Forms\FormAnswers;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Support\LeadFacts;
use App\Domain\Services\Leads\Support\LeadScorer;
use App\Domain\Services\Leads\Support\LeadSource;
use App\Domain\Services\Leads\Support\LeadWriter;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Escucha la ingesta en vivo para leads (M18):
 *
 * - `form.submitted` de una persona identificada → LeadIntake (origen `form`,
 *   referencia = event_id, servicio y presupuesto de los campos mapeados, fuente
 *   del contexto del evento y el mensaje para la calificación con IA).
 * - `page.viewed` de una página de precios o servicios y visitas en días
 *   distintos, y `cta.clicked` de WhatsApp, llamada o correo → señales del
 *   puntaje del lead abierto del contacto.
 *
 * La importación histórica no publica EventIngested; los eventos del hub
 * (`lead.*`) se ignoran.
 */
final class LeadSignalsListener
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly LeadIntake $intake,
        private readonly LeadScorer $scorer,
        private readonly LeadWriter $writer,
    ) {}

    public function handle(EventIngested $event): void
    {
        if ($event->contactId === null || ! in_array($event->event, ['form.submitted', 'page.viewed', 'cta.clicked'], true)) {
            return;
        }
        $type = $event->envelope['source']['type'] ?? null;
        if ($type !== 'browser' && $type !== 'server') {
            return;
        }
        if ($event->event === 'form.submitted') {
            $this->form($event);

            return;
        }
        // Sin leads abiertos (la mayoría de las tiendas) no hay a quién sumarle señales: se sale antes de cargar el
        // espacio de trabajo, en cada vista de página (0.42.0). La misma marca de la caché que usa OrderWinsLead.
        if (! self::anyOpen($event->workspaceId)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, fn () => $this->signal($workspace, $event));
    }

    private function form(EventIngested $event): void
    {
        $props = is_array($event->envelope['properties'] ?? null) ? $event->envelope['properties'] : [];
        $fields = is_array($props['fields'] ?? null) ? $props['fields'] : [];
        $str = fn (mixed $v): ?string => is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
        $site = $event->siteId !== '' ? Site::withoutWorkspaceScope()->find($event->siteId) : null;
        $budget = self::amount($str($fields['budget'] ?? null));

        $leadId = $this->intake->capture(new LeadIntakeInput(
            workspaceId: $event->workspaceId,
            contactId: (string) $event->contactId,
            origin: 'form',
            originRef: $event->eventId,
            service: $str($fields['service'] ?? null),
            value: $budget,
            source: LeadSource::fromEnvelope($event->envelope, $site !== null ? (parse_url((string) $site->url, PHP_URL_HOST) ?: null) : null),
            siteId: $event->siteId !== '' ? $event->siteId : null,
            // Todas las respuestas con su pregunta (0.75.0), no solo el mensaje.
            message: FormAnswers::text($props['answers'] ?? null) ?? $str($fields['message'] ?? null),
        ));
        if ($leadId !== null) {
            DB::table('form_submissions')->where('workspace_id', $event->workspaceId)->where('event_id', $event->eventId)->update(['lead_id' => $leadId]);
        }
    }

    /**
     * Presupuesto escrito por la persona a número (pesos):
     * - «$2.500.000», «1,250,000.50»: punto o coma seguidos de dos cifras al final son decimales; los demás, miles.
     * - «1,5 millones», «800 mil», «3M», «500k»: la palabra multiplica (la coma o el punto ahí es decimal).
     * - Rangos de un `<select>` como «2 a 8 millones» o «entre 500 mil y 1 millón»: el punto medio (la
     *   palabra del final vale para los dos extremos). «Menos de 2 millones» o «Más de 8 millones»: ese número.
     * - Sin cifras («no sé»): null.
     */
    public static function amount(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $text = mb_strtolower($raw);
        if (preg_match_all('/(\d[\d.,]*)\s*(millones|millón|millon|mill|mil|m\b|k\b)?/u', $text, $m, PREG_SET_ORDER) === 0) {
            return null;
        }
        $parts = [];
        foreach (array_slice($m, 0, 2) as $match) {
            $parts[] = ['number' => rtrim($match[1], '.,'), 'unit' => $match[2] ?? ''];
        }
        // «2 a 8 millones»: la unidad del último número vale para los anteriores que no la tienen.
        $last = $parts[count($parts) - 1]['unit'];
        $values = [];
        foreach ($parts as $part) {
            $unit = $part['unit'] !== '' ? $part['unit'] : $last;
            $factor = match (true) {
                in_array($unit, ['millones', 'millón', 'millon', 'mill', 'm'], true) => 1_000_000,
                in_array($unit, ['mil', 'k'], true) => 1_000,
                default => 1,
            };
            $number = self::number($part['number'], $factor > 1);
            if ($number === null) {
                return null;
            }
            $values[] = $number * $factor;
        }
        $value = count($values) === 2 ? ($values[0] + $values[1]) / 2 : $values[0];
        if ($value <= 0 || $value >= 1e13) {
            return null;
        }

        return number_format($value, 2, '.', '');
    }

    /** Una cifra con separadores. Con palabra («1,5 millones») la coma o el punto es decimal. */
    private static function number(string $digits, bool $scaled): ?float
    {
        if ($scaled && preg_match('/^(\d+)[.,](\d{1,3})$/', $digits, $m) === 1 && strlen($m[2]) < 3) {
            return (float) ($m[1].'.'.$m[2]);
        }
        $decimals = '';
        if (preg_match('/[.,](\d{2})$/', $digits, $m) === 1) {
            $decimals = '.'.$m[1];
            $digits = substr($digits, 0, -3);
        }
        $integer = (string) preg_replace('/\D/', '', $digits);
        if ($integer === '' || strlen($integer) > 13) {
            return null;
        }

        return (float) ($integer.$decimals);
    }

    /** ¿Hay algún lead abierto? En la caché 5 minutos (`ws:{id}:leads:any`; CaptureLead la prende al crear uno). */
    private static function anyOpen(string $workspaceId): bool
    {
        return (bool) Cache::remember(RedisKey::for($workspaceId, 'leads:any'), 300,
            fn () => DB::table('leads')->where('workspace_id', $workspaceId)->whereNull('won_at')->whereNull('lost_at')->exists());
    }

    private function signal(Workspace $workspace, EventIngested $event): void
    {
        $lead = Lead::query()->where('contact_id', $event->contactId)->whereNull('won_at')->whereNull('lost_at')->orderByDesc('created_at')->first();
        if ($lead === null) {
            return;
        }
        $settings = LeadSettings::for($workspace->id);
        $changed = false;
        if ($event->event === 'cta.clicked') {
            $kind = $event->envelope['properties']['kind'] ?? null;
            // Los clics que valen (rediseño v2 §11.3): WhatsApp, llamada o correo suman la señal de contacto directo.
            if (in_array($kind, LeadScorer::CONTACT_CLICKS, true)) {
                $changed = $this->scorer->signal($lead, $settings, 'whatsapp_click', ['kind' => $kind]);
            }
        } else {
            $path = $event->envelope['context']['page']['path'] ?? null;
            if (LeadScorer::isPricingPath(is_string($path) ? $path : null, (array) $settings->scoringRules()['pricing_paths'])) {
                $changed = $this->scorer->signal($lead, $settings, 'pricing_page', ['views' => LeadFacts::pricingViews($lead) + 1]);
            }
            $days = $this->visitDays($workspace, $lead);
            if ($days >= 2) {
                $changed = $this->scorer->signal($lead, $settings, 'recurring_visit', ['days' => $days]) || $changed;
            }
        }
        if ($changed) {
            $lead->last_activity_at = now();
            $this->writer->save($workspace, $lead, $settings);
        }
    }

    /** Días distintos con visitas en los últimos 7 (en Redis, por lead). */
    private function visitDays(Workspace $workspace, Lead $lead): int
    {
        $key = RedisKey::for($workspace->id, "lead:{$lead->id}:days");
        $today = now()->toDateString();
        $limit = now()->subDays(6)->toDateString();
        /** @var list<string> $days */
        $days = array_values(array_filter((array) Cache::get($key, []), fn ($d) => is_string($d) && $d >= $limit));
        if (! in_array($today, $days, true)) {
            $days[] = $today;
            Cache::put($key, $days, now()->addDays(8));
        }

        return count(array_unique($days));
    }
}
