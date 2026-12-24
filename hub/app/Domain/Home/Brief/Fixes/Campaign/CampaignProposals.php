<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes\Campaign;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CalendarWhatsApp;
use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Support\Moment;
use App\Domain\Intelligence\Insights\Support\InsightAudience;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Segments\Models\Segment;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Qué campaña propone cada punto (0.89.0, docs/diseno/se-mantiene-solo.md §2.4):
 *
 * - `{insight: ins_…}`: la de una recomendación, para el grupo que dice su cifra (`InsightAudience`) o para una fecha del calendario
 *   comercial, con los textos y el día que sugiere el calendario.
 * - `{segments: [sg_…], name, about, email, whatsapp[], purpose, people?}`: la que arma cualquier otra fuente de «Para hoy».
 *
 * Nunca propone un cupón: un descuento lo decide una persona.
 */
final class CampaignProposals
{
    /** Los grupos de quienes dejaron de comprar: sus campañas invitan a volver. */
    private const AWAY = ['rfm_at_risk', 'rfm_cant_lose', 'rfm_about_to_sleep', 'rfm_hibernating', 'rfm_lost'];

    /** @param array<string, mixed> $payload */
    public static function understands(array $payload): bool
    {
        return is_string($payload['insight'] ?? null) || (is_array($payload['segments'] ?? null) && $payload['segments'] !== [] && (isset($payload['email']) || isset($payload['whatsapp'])));
    }

    /**
     * Corre con el espacio de trabajo activo. Null si el grupo, la fecha o la recomendación ya no están.
     *
     * @param  array<string, mixed>  $payload
     */
    public function for(Workspace $workspace, array $payload, BriefContext $context): ?CampaignProposal
    {
        if (! is_string($payload['insight'] ?? null)) {
            return $this->given($payload);
        }
        $insight = Insight::findByPublicId($payload['insight']);
        if ($insight === null) {
            return null;
        }
        $action = (array) ($insight->recommended_action ?? []);
        $asked = (array) ($action['payload'] ?? []);

        return match ($action['kind'] ?? null) {
            'create_campaign' => $this->winback($insight, $asked, $context->strategies),
            'calendar_campaign' => $this->calendar($workspace, $insight, $asked, $context),
            default => null,
        };
    }

    /**
     * Para quien dejó de venir: una tienda muestra lo más vendido y un negocio de servicios invita a agendar otra vez.
     *
     * @param  array<string, mixed>  $asked
     */
    private function winback(Insight $insight, array $asked, StrategyContext $known): ?CampaignProposal
    {
        $key = (string) ($asked['system_key'] ?? '');
        $segments = in_array($key, self::AWAY, true) ? InsightAudience::segments($key) : [];
        if ($segments === []) {
            return null;
        }
        $services = $known->businessType() === 'services';
        $people = ((array) ($insight->facts ?? []))['customers'] ?? null;

        return new CampaignProposal(
            name: (string) ($asked['name'] ?? $segments[0]->name),
            about: __('brief.campaign.about.'.($services ? 'away_services' : 'away')),
            audience: self::groups($segments),
            email: $services ? 'services_reactivation' : 'winback_1',
            whatsapp: match ($known->businessType()) {
                'services' => ['wa_services_reactivation', 'wa_winback'],
                'both' => ['wa_winback', 'wa_services_reactivation'],
                default => ['wa_winback'],
            },
            purpose: $services ? 'Invitar a volver a clientes buenos que hace tiempo no vienen' : 'Invitar a volver a clientes buenos que hace tiempo no compran',
            group: 'segmentos/'.$segments[0]->publicId(),
            expected: is_numeric($people) ? (int) $people : null,
            insight: $insight,
        );
    }

    /**
     * La de una fecha: los textos, el grupo y el día son los del calendario (`CommercialCalendar`); por WhatsApp, la plantilla que nombra
     * la fecha, porque la de la galería promete una promoción que nadie ha ofrecido.
     *
     * @param  array<string, mixed>  $asked
     */
    private function calendar(Workspace $workspace, Insight $insight, array $asked, BriefContext $context): ?CampaignProposal
    {
        $known = $context->strategies;
        $year = is_numeric($asked['year'] ?? null) ? (int) $asked['year'] : null;
        $moment = CommercialCalendar::next((string) ($asked['moment'] ?? ''), (string) $workspace->country, $known->businessType(), $known->vertical(), $context->now->startOfDay(), $year);
        if ($moment === null) {
            return null;
        }
        $suggested = $moment['campaign'];
        $ref = $moment['key'].':'.$moment['year'];
        $created = ((array) ($workspace->setting('calendar_campaigns') ?? []))[$ref] ?? null;
        $campaign = is_string($created) ? Campaign::query()->find($created) : null;
        $segment = $suggested['segment'] !== null ? Segment::query()->where('system_key', $suggested['segment'])->first() : null;
        $about = is_string($suggested['whatsapp']) ? CalendarWhatsApp::mention($suggested['whatsapp']) : (string) $moment['name'];
        $day = CarbonImmutable::parse((string) $moment['date'], $context->now->getTimezone());

        return new CampaignProposal(
            name: $moment['name'].' '.$moment['year'],
            about: $about,
            audience: $segment !== null ? self::groups([$segment]) : AudienceQuery::normalize(['all_contacts' => true]),
            email: (string) $suggested['template'],
            whatsapp: [is_string($suggested['whatsapp']) ? $suggested['whatsapp'] : 'wa_'.$suggested['template']],
            purpose: 'Escribirles a los clientes por '.$about.', que es el '.Moment::day($day),
            // El diseño de la galería deja una parte para que la escriba una persona: aquí va un cierre que no promete nada.
            copy: $suggested['copy'] + ['body' => __('brief.campaign.closing')],
            whatsappFirst: true,
            group: $segment !== null ? 'segmentos/'.$segment->publicId() : null,
            on: CarbonImmutable::parse((string) $moment['starts_communicating'], $context->now->getTimezone())->setTime(10, 0),
            calendar: $ref,
            existing: $campaign !== null && $campaign->status !== Campaign::CANCELLED ? $campaign->publicId() : null,
            insight: $insight,
        );
    }

    /** @param array<string, mixed> $payload */
    private function given(array $payload): ?CampaignProposal
    {
        $ids = array_values(array_filter((array) ($payload['segments'] ?? []), is_string(...)));
        $segments = array_values(array_filter(array_map(fn (string $id) => Segment::findByPublicId($id), $ids)));
        $of = fn (string $channel, mixed $key): bool => is_string($key) && (TemplateLibrary::entry($key)['channel'] ?? null) === $channel;
        $email = $of('email', $payload['email'] ?? null) ? (string) $payload['email'] : null;
        $whatsapp = array_values(array_filter((array) ($payload['whatsapp'] ?? []), fn (mixed $key) => $of('whatsapp', $key)));
        if ($segments === [] || ($email === null && $whatsapp === [])) {
            return null;
        }
        $name = (string) ($payload['name'] ?? $segments[0]->name);

        return new CampaignProposal(
            name: $name, about: (string) ($payload['about'] ?? '«'.$name.'»'), audience: self::groups($segments), email: $email, whatsapp: $whatsapp,
            purpose: (string) ($payload['purpose'] ?? $name), copy: array_map(strval(...), array_filter((array) ($payload['copy'] ?? []), is_string(...))),
            group: 'segmentos/'.$segments[0]->publicId(), expected: is_numeric($payload['people'] ?? null) ? (int) $payload['people'] : null,
        );
    }

    /**
     * @param  list<Segment>  $segments
     * @return array<string, mixed>
     */
    private static function groups(array $segments): array
    {
        return AudienceQuery::normalize(['segments_include' => array_map(fn (Segment $s) => $s->publicId(), $segments)]);
    }
}
