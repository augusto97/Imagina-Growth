<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Notices\Support\LeadTeamNotices;
use App\Domain\Notices\Support\NoticeLogger;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadSeller;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Support\LeadFacts;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Aviso al instante al vendedor (M18) cuando un lead llega a «caliente» (y con
 * cada lead nuevo si está activado): WhatsApp de utilidad al teléfono del
 * vendedor con la plantilla aprobada `team_alert` y el enlace al lead en el
 * panel; si no hay plantilla de WhatsApp, teléfono o el envío no sale, por correo.
 * Sin vendedor asignado va a los dueños por correo. Un aviso por lead y motivo, y como mucho
 * `igr-public.forms.seller_alerts_per_hour` por espacio de trabajo y hora (después, un resumen).
 * `qualified` es la derivación de las preguntas de calificación del chat al dueño o a
 * un vendedor (Qualification): sale siempre, sin depender de los ajustes de avisos.
 * Corre con el espacio de trabajo activo.
 */
final class AlertSeller
{
    public function __construct(private readonly MessageDispatcher $dispatcher) {}

    /** @param 'hot'|'new'|'qualified' $reason */
    public function handle(Workspace $workspace, Lead $lead, LeadSettings $settings, string $reason): ?string
    {
        // Centro de avisos de la app (lote 0.4.0): sale aunque el aviso por WhatsApp o correo esté apagado; cada persona
        // lo apaga en «Mis avisos».
        LeadTeamNotices::queue($workspace, $lead, $reason);
        $rules = $settings->alertRules();
        if ($reason !== 'qualified' && ! (bool) ($reason === 'hot' ? $rules['on_hot'] : $rules['on_new'])) {
            return null;
        }
        if (LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'alert')->where('data->reason', $reason)->exists()) {
            return null;
        }
        // Un lead que sigue a nombre de quien ya no es del equipo se avisa como uno sin vendedor: a los dueños (0.75.0).
        $owned = TeamMembership::has($workspace->id, $lead->owner_id);
        $seller = $owned ? LeadSeller::query()->where('user_id', $lead->owner_id)->where('active', true)->first() : null;
        // Tope por espacio de trabajo y hora (0.67.0, B10): un robot que llena formularios ya no manda decenas de WhatsApp
        // por minuto al celular del vendedor. Pasado el tope sale un solo resumen en la hora; el aviso de la app sigue.
        $limiter = 'igr-seller-alerts:'.$workspace->id;
        if (RateLimiter::tooManyAttempts($limiter, max(1, (int) config('igr-public.forms.seller_alerts_per_hour', 20)))) {
            $channel = Cache::add('igr-seller-alerts-digest:'.$workspace->id, 1, max(60, RateLimiter::availableIn($limiter)))
                ? $this->deliver($workspace, $lead, $rules, $seller, $reason, self::digestContext($workspace), 'lead_alert_digest:'.$workspace->id.':'.now()->format('YmdH'))
                : null;
            LeadActivity::log($lead, 'alert', 'system', ['reason' => $reason, 'channel' => 'none', 'score' => $lead->score, 'limited' => true]);
            NoticeLogger::record($workspace->id, 'lead', $lead->id, 'team', 'lead_'.$reason, $channel, 'skipped', 'rate_limited',
                recipient: $seller !== null ? __('Vendedor asignado') : __('Dueños'));

            return null;
        }
        RateLimiter::hit($limiter, 3600);

        $contact = Contact::query()->find($lead->contact_id);
        $text = LeadFacts::alertText($lead, $contact, $reason);
        $url = rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/leads?lead='.$lead->publicId();
        $context = ['aviso' => [
            'titulo' => match ($reason) {
                'hot' => __('Lead caliente'),
                'qualified' => __('Lead calificado en el chat'),
                default => __('Lead nuevo'),
            },
            'resumen' => $text, 'detalle' => $text, 'texto' => $text, 'url' => $url,
        ]];

        $channel = $this->deliver($workspace, $lead, $rules, $seller, $reason, $context, "lead_alert:{$lead->id}:{$reason}");
        LeadActivity::log($lead, 'alert', 'system', ['reason' => $reason, 'channel' => $channel ?? 'none', 'score' => $lead->score]);
        NoticeLogger::record($workspace->id, 'lead', $lead->id, 'team', 'lead_'.$reason, $channel, $channel !== null ? 'queued' : 'skipped',
            $channel === null ? 'no_channel' : null, recipient: $seller !== null ? __('Vendedor asignado') : __('Dueños'));

        return $channel;
    }

    /**
     * WhatsApp al vendedor con la plantilla `team_alert`, o correo si no sale.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $context
     */
    private function deliver(Workspace $workspace, Lead $lead, array $rules, ?LeadSeller $seller, string $reason, array $context, string $key): ?string
    {
        $channel = null;
        if (($rules['channel'] ?? 'whatsapp') === 'whatsapp' && $seller !== null && is_string($seller->phone) && $seller->phone !== '') {
            $templateId = TemplateRef::resolve($workspace->id, 'whatsapp', $rules['whatsapp_template_id'] ?? null, TemplateRef::TEAM_ALERT);
            if ($templateId !== null && $this->send($workspace, $lead, Channel::WhatsApp, $templateId, $context, $seller->phone, $key.':wa')) {
                $channel = 'whatsapp';
            }
        }
        if ($channel === null) {
            $channel = $this->email($workspace, $lead, $context, $key) ? 'email' : null;
        }

        return $channel;
    }

    /** @return array<string, mixed> */
    private static function digestContext(Workspace $workspace): array
    {
        $text = __('Llegaron muchos leads en la última hora. Revísalos en el panel: no te avisaremos de cada uno hasta la próxima hora.');

        return ['aviso' => [
            'titulo' => __('Muchos leads seguidos'),
            'resumen' => $text, 'detalle' => $text, 'texto' => $text,
            'url' => rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/leads',
        ]];
    }

    /** @param array<string, mixed> $context */
    private function email(Workspace $workspace, Lead $lead, array $context, string $key): bool
    {
        $templateId = TemplateRef::resolve($workspace->id, 'email', null, TemplateRef::TEAM_ALERT);
        if ($templateId === null) {
            // La biblioteca solo instala la de correo si no hay otra `team_alert` (p. ej. la de WhatsApp).
            TemplateLibrary::install($workspace, TemplateRef::TEAM_ALERT, copy: true);
            $templateId = TemplateRef::resolve($workspace->id, 'email', null, TemplateRef::TEAM_ALERT);
        }
        if ($templateId === null) {
            return false;
        }
        $owner = TeamMembership::has($workspace->id, $lead->owner_id) ? User::query()->find($lead->owner_id) : null;
        $recipients = $owner !== null && is_string($owner->email)
            ? [$owner->email]
            : $workspace->users()->wherePivot('role', WorkspaceRole::Owner->value)->pluck('email')->map(fn ($e) => (string) $e)->all();
        $sent = false;
        foreach (array_slice(array_values(array_unique($recipients)), 0, 5) as $i => $to) {
            $sent = $this->send($workspace, $lead, Channel::Email, $templateId, $context, $to, $key.':mail:'.$i) || $sent;
        }

        return $sent;
    }

    /** @param array<string, mixed> $context */
    private function send(Workspace $workspace, Lead $lead, Channel $channel, string $templateId, array $context, string $to, string $key): bool
    {
        try {
            return $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $workspace->id,
                contactId: $lead->contact_id,
                channel: $channel,
                kind: MessageKind::Utility,
                sourceType: 'system',
                sourceId: $lead->id,
                templateId: $templateId,
                context: $context,
                idempotencyKey: $key,
                to: $to,
            ))->sent();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
