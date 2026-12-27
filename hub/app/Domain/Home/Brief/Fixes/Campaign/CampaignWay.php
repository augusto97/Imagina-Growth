<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes\Campaign;

use App\Domain\Campaigns\Support\CalendarChannel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Por dónde puede salir la campaña de un punto (0.89.0): el correo conectado, o el WhatsApp que manda campañas (`CalendarChannel`) con la
 * plantilla que Meta ya aprobó; si todavía no la aprobó, qué le falta. Mirarlo no envía nada a Meta.
 */
final readonly class CampaignWay
{
    /**
     * @param  'email'|'whatsapp'  $channel
     * @param  string  $key  el diseño de la biblioteca
     * @param  Template|null  $template  la plantilla de WhatsApp del negocio, si ya la tiene
     * @param  array{code: string, message: string, name: string|null}|null  $issue  por qué esa plantilla todavía no se puede enviar
     */
    public function __construct(public string $channel, public string $key, public ?Template $template = null, public ?array $issue = null) {}

    /** @return list<self> el primero es el que se propone */
    public static function all(Workspace $workspace, CampaignProposal $proposal): array
    {
        $ways = [];
        if ($proposal->email !== null && ChannelAccount::query()->sends()->where('channel', 'email')->whereIn('status', ChannelAccount::CONNECTED)->exists()) {
            $ways[] = new self('email', $proposal->email);
        }
        if ($proposal->whatsapp !== [] && CalendarChannel::for((string) $workspace->id)['channel'] === 'whatsapp') {
            $ways[] = self::whatsapp((string) $workspace->id, $proposal->whatsapp);
        }

        return $proposal->whatsappFirst ? array_reverse($ways) : $ways;
    }

    /** @param non-empty-list<string> $keys */
    private static function whatsapp(string $workspaceId, array $keys): self
    {
        $installed = Template::query()->inLibrary()->whereIn('library_key', $keys)->where('status', '!=', 'archived')->orderBy('created_at')->orderBy('id')->get()->groupBy('library_key');
        $waiting = null;
        foreach ($keys as $key) {
            foreach ($installed->get($key) ?? [] as $template) {
                $issue = WhatsAppApproval::issue($workspaceId, (string) $template->id);
                if ($issue === null) {
                    return new self('whatsapp', $key, $template);
                }
                $waiting ??= new self('whatsapp', $key, $template, $issue);
            }
        }
        // Un WhatsApp que no pasa por Meta (la demostración) manda el texto de la biblioteca tal cual.
        $missing = WhatsAppApproval::textOnly($workspaceId) ? null : ['code' => WhatsAppApproval::NOT_LINKED, 'message' => __('brief.campaign.meta.missing'), 'name' => null];

        return $waiting !== null && $missing !== null ? $waiting : new self('whatsapp', $keys[0], null, $missing);
    }
}
