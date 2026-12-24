<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Detectors;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CalendarChannel;
use App\Domain\Campaigns\Support\CalendarWhatsApp;
use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Intelligence\Insights\Detector;
use App\Domain\Intelligence\Insights\InsightCandidate;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Dates\CalendarDays;
use Carbon\CarbonImmutable;

/**
 * #24 Momento comercial cerca (rediseño v2 §11.5): unas semanas antes del día sugerido para enviar la campaña de un
 * momento del calendario comercial del país (Día de la Madre, Black Friday, inscripciones de enero, chequeo antes de
 * vacaciones…) que aplica al tipo de negocio y la vertical, y que todavía no tiene su campaña, avisa con la campaña
 * lista para crear en un clic (`calendar_campaign`). Sin dinero estimado: no hay con qué calcularlo sin inventar.
 * Vence el día del momento (`OpenInsights` la cierra ese día aunque la revisión de la noche no haya corrido) y dice la
 * fecha, no los días que faltan: el título se guarda y al día siguiente ya serían otros (0.84.0). El canal es el de
 * `CalendarChannel` (0.28.0, M7): sin WhatsApp oficial ni correo, el aviso lleva a Conexiones en lugar de crear una
 * campaña que no podría salir. Si la fecha todavía no tiene su WhatsApp propio (0.85.0, `CalendarWhatsApp`), sugiere
 * prepararlo antes en el calendario: Meta lo revisa y no se manda solo.
 */
final class CommercialMomentDetector implements Detector
{
    public function key(): string
    {
        return 'commercial_moment';
    }

    public function detect(Workspace $workspace, CarbonImmutable $now): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        $today = $now->setTimezone($tz)->startOfDay();
        $profile = VerticalCatalog::forWorkspace($workspace);
        $created = (array) ($workspace->setting('calendar_campaigns') ?? []);
        $alive = Campaign::query()->whereIn('id', array_values(array_filter($created, 'is_string')))->where('status', '!=', Campaign::CANCELLED)->pluck('id')->flip();
        $sending = CalendarChannel::for((string) $workspace->id);
        $out = [];
        foreach (CommercialCalendar::upcoming((string) $workspace->country, $profile['business_type'], $profile['vertical'], $today, 120) as $m) {
            $ref = $m['key'].':'.$m['year'];
            $date = CarbonImmutable::parse((string) $m['date'], $tz);
            if ($today->toDateString() < $m['notice_from'] || $today->greaterThanOrEqualTo($date) || (isset($created[$ref]) && $alive->has($created[$ref]))) {
                continue;
            }
            $sendOn = (string) $m['starts_communicating'];
            $suggested = $sendOn > $today->toDateString() ? __('Sugerimos enviarla el :date.', ['date' => CalendarDays::inWords($sendOn)]) : __('Ya es buen momento para enviarla.');
            $names = ['name' => $m['name'], 'date' => CalendarDays::inWords((string) $m['date'])];
            $own = $sending['whatsapp']?->needsApproval() === true ? $m['campaign']['whatsapp'] : null;
            $prepare = is_string($own) && $sending['whatsapp']->state($own)['status'] === CalendarWhatsApp::MISSING;
            $out[] = new InsightCandidate(
                fingerprint: $ref,
                severity: 'opportunity',
                title: $sending['channel'] === null
                    ? __(':name, :date: conecta WhatsApp o un correo para enviar tu campaña', $names)
                    : __(':name, :date: tu campaña ya está lista para revisar', $names),
                facts: ['moment_name' => $m['name'], 'date' => $m['date'], 'send_on' => $sendOn, 'channel' => $sending['channel']],
                assumptions: [
                    $sending['channel'] === null
                        ? __('Cuando lo conectes, te la dejamos en borrador para que la revises.').' '.$suggested
                        : $suggested.' '.__('La campaña queda en borrador: revísala, ajusta el texto y apruébala.'),
                    ...($prepare ? [__('Prepara antes su WhatsApp en el calendario para que nombre :date: Meta lo revisa una sola vez y te sirve todos los años.', ['date' => CalendarWhatsApp::mention($own)])] : []),
                ],
                action: $sending['channel'] === null
                    ? ['label' => __('Conectar WhatsApp o un correo'), 'to' => 'conexiones?tarjeta=whatsapp']
                    : ['label' => __('Crear la campaña de :name', ['name' => $m['name']]), 'to' => 'campanas?vista=calendario', 'kind' => 'calendar_campaign', 'payload' => ['moment' => $m['key'], 'year' => $m['year']]],
                periodStart: $today->toDateString(),
                periodEnd: $m['date'],
                validDays: max(1, (int) $today->diffInDays($date)),
            );
        }

        return $out;
    }
}
