<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\FollowUp;

use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Engine\Handlers\AiReactivateHandler;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\AdFreeWindow;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Por dónde sale un seguimiento (0.73.0, modulos.md M11), en este orden:
 *
 * 1. `text`: por el mismo chat, mientras se pueda escribir libre: dentro de las 24 h en WhatsApp oficial, Messenger e
 *    Instagram. Es servicio: el cliente acaba de escribir. Un WhatsApp no oficial no tiene ventana, pero pasadas las 24 h
 *    el seguimiento cumple las reglas del marketing (`SendPolicy::followUp`: permiso, sin baja y horario legal).
 * 2. `template`: WhatsApp oficial con las 24 h cerradas, con la plantilla de reactivación. Gratis en la ventana de un
 *    anuncio (`AdFreeWindow`); si no, Meta la cobra y solo sale con `paid_templates`.
 * 3. Con `other_channels`, por otro canal de la persona: la plantilla por el WhatsApp del negocio o un correo. Es lo único
 *    que hay para el chat de la web (el visitante ya no está en la página) y para Messenger e Instagram pasadas las 24 h.
 *
 * Los caminos 2 y 3 son **marketing**: consentimiento de ese canal, horario legal y frecuencia (`SendPolicy`). Todo se
 * revisa antes de pedirle el texto a la IA: a quien no se le puede escribir no se le gasta una llamada.
 */
final class FollowUpRoute
{
    public const TEXT = 'text';

    public const TEMPLATE = 'template';

    public const EMAIL = 'email';

    /** Pasadas estas horas desde lo último que escribió el cliente, un seguimiento es comercial. */
    public const SERVICE_HOURS = 24;

    private function __construct(
        /** @var 'text'|'template'|'email'|null por dónde; null: ahora no se puede (`reason`) */
        public readonly ?string $via,
        public readonly ?ChannelAccount $account = null,
        public readonly ?string $templateId = null,
        public readonly MessageKind $kind = MessageKind::Service,
        /** Meta cobra esta plantilla (fuera de la ventana gratis de un anuncio). */
        public readonly bool $paid = false,
        /** Sale por un canal distinto al del chat. */
        public readonly bool $elsewhere = false,
        /** Se puede, pero no todavía (horario legal, festivo o frecuencia). */
        public readonly ?CarbonImmutable $until = null,
        public readonly ?string $reason = null,
    ) {}

    /** @param  array{paid_templates: bool, other_channels: bool}  $rules */
    public static function pick(Workspace $workspace, Conversation $c, Contact $contact, array $rules, CarbonImmutable $at): self
    {
        $policy = app(SendPolicy::class);
        $later = null;
        $reason = null;
        foreach (self::candidates($c, $contact, $rules, $at) as $route) {
            /** @var ChannelAccount $account */
            $account = $route->account;
            $request = new PolicyRequest($workspace, $contact, $account->channel, $route->kind, 'inbox', $account, $at);
            // Un texto por WhatsApp no oficial pasadas las 24 h: es del mismo chat, pero con las reglas del marketing.
            $decision = $route->via === self::TEXT && self::commercial($c, $at) ? $policy->followUp($request) : $policy->check($request);
            if ($decision->allowed()) {
                return $route;
            }
            if ($decision->deferred() && $decision->until !== null && ($later === null || $decision->until->lessThan($later->until))) {
                $later = new self($route->via, $account, $route->templateId, $route->kind, $route->paid, $route->elsewhere, $decision->until, $decision->reason);
            }
            $reason ??= $decision->reason;
        }

        return $later ?? new self(null, reason: $reason ?? self::blocked($c, $rules, $at));
    }

    /**
     * ¿Este mensaje lleva la pregunta de permiso? Solo un texto por WhatsApp a quien no ha dicho ni sí ni no, si es el
     * último que cabe en las primeras 24 horas y después quedan mensajes que sin permiso no pueden salir. En un número
     * oficial, además, tiene que haber con qué escribirle después (la ventana gratis de un anuncio o plantillas pagadas).
     *
     * @param  array{steps: list<int>, ask_permission: bool, paid_templates: bool}  $rules
     */
    public function asksPermission(Workspace $workspace, Conversation $c, FollowUpPlan $plan, array $rules, CarbonImmutable $at): bool
    {
        if ($this->via !== self::TEXT || ! $rules['ask_permission'] || $plan->isLast() || $plan->contact === null
            || $this->account?->channel !== Channel::WhatsApp || $c->last_inbound_at === null || self::commercial($c, $at)) {
            return false;
        }
        if (! $this->account->isUnofficial() && (! ($rules['paid_templates'] || AdFreeWindow::freeUntil($c, $at) !== null) || self::template($workspace->id, $this->account) === null)) {
            return false;
        }
        $ends = CarbonImmutable::instance($c->last_inbound_at)->addHours(self::SERVICE_HOURS);
        $next = FollowUpSchedule::at($rules['steps'][$plan->step], $at, FollowUpPlan::timezone($workspace, $plan->contact), $this->account->isUnofficial() ? null : $ends);

        return $next->greaterThanOrEqualTo($ends) && TeamOptIn::state($plan->contact, $c, $at)['state'] === TeamOptIn::AVAILABLE;
    }

    /** ¿Ya pasaron las horas en que un mensaje es respuesta a lo que escribió el cliente? */
    public static function commercial(Conversation $c, CarbonImmutable $at): bool
    {
        return $c->last_inbound_at === null || $at->greaterThanOrEqualTo($c->last_inbound_at->copy()->addHours(self::SERVICE_HOURS));
    }

    /** La plantilla fuera de las 24 h: la de reactivación aprobada (la misma de «Reactivar con IA») y, con `$account`, aprobada en ese número (0.77.0). */
    public static function template(string $workspaceId, ?ChannelAccount $account = null): ?string
    {
        $template = AiReactivateHandler::template($workspaceId, null);

        return $template === null || $account === null || (new WhatsAppSender($workspaceId))->sends($account, $template) ? $template : null;
    }

    /**
     * @param  array{paid_templates: bool, other_channels: bool}  $rules
     * @return list<self>
     */
    private static function candidates(Conversation $c, Contact $contact, array $rules, CarbonImmutable $at): array
    {
        $out = [];
        $account = ChannelAccount::query()->find($c->channel_account_id);
        $own = $account !== null && $account->acceptsSends() ? $account : null;
        if ($own !== null && ! $own->channel->hasNoWindow()) {
            $open = ConversationWindow::state($own->channel, $c->window_expires_at, $c->last_inbound_at, $at, $own->isUnofficial()) === ConversationWindow::OPEN;
            if ($open) {
                $out[] = new self(self::TEXT, $own);
            } elseif ($own->channel === Channel::WhatsApp) {
                $out = [...$out, ...self::whatsapp($c, $own, $rules, $at, false)];
            }
        }
        if (! $rules['other_channels']) {
            return $out;
        }
        $phone = is_string($contact->phone_bidx) && $contact->phone_bidx !== '';
        if ($phone && $account?->channel !== Channel::WhatsApp && ($wa = self::whatsappFor($c->workspace_id, $contact)) !== null && ! $wa->isUnofficial()) {
            $out = [...$out, ...self::whatsapp(null, $wa, $rules, $at, true)];
        }
        $mail = is_string($contact->email_bidx) && $contact->email_bidx !== '' ? ChannelAccount::defaultFor(Channel::Email) : null;
        if ($mail !== null) {
            $out[] = new self(self::EMAIL, $mail, kind: MessageKind::Marketing, elsewhere: true);
        }

        return $out;
    }

    /** El WhatsApp para escribirle a quien escribió por otro canal: el de su último chat o el que tenga la plantilla (0.77.0). */
    private static function whatsappFor(string $workspaceId, Contact $contact): ?ChannelAccount
    {
        $template = self::template($workspaceId);

        return $template !== null ? (new WhatsAppSender($workspaceId))->pick($contact->id, $template, true) : ChannelAccount::defaultFor(Channel::WhatsApp);
    }

    /**
     * @param  array{paid_templates: bool}  $rules
     * @return list<self>
     */
    private static function whatsapp(?Conversation $c, ChannelAccount $account, array $rules, CarbonImmutable $at, bool $elsewhere): array
    {
        $free = $c !== null && AdFreeWindow::appliesTo($account) && AdFreeWindow::freeUntil($c, $at) !== null;
        if (! $free && ! $rules['paid_templates']) {
            return [];
        }
        $template = self::template($account->workspace_id, $account);

        return $template === null ? [] : [new self(self::TEMPLATE, $account, $template, MessageKind::Marketing, ! $free, $elsewhere)];
    }

    /**
     * Por qué no hay por dónde, para decirlo en el chat.
     *
     * @param  array{paid_templates: bool}  $rules
     */
    private static function blocked(Conversation $c, array $rules, CarbonImmutable $at): string
    {
        $account = ChannelAccount::query()->find($c->channel_account_id);
        if ($account === null || ! $account->acceptsSends()) {
            return PolicyDecision::CHANNEL_UNAVAILABLE;
        }
        if ($account->channel === Channel::WhatsApp && ($rules['paid_templates'] || AdFreeWindow::freeUntil($c, $at) !== null)) {
            return 'no_template';
        }

        return $account->channel->hasNoWindow() ? PolicyDecision::NO_ADDRESS : PolicyDecision::OUTSIDE_24H_WINDOW;
    }
}
