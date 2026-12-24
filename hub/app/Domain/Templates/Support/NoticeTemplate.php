<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;

/**
 * En qué va una plantilla de WhatsApp que la app usa para avisarle algo a un cliente: «Novedad de tu caso» (0.91.0) y «Tu cotización está lista»
 * (0.92.0). Solo dice estados: los textos los pone el panel. La pide `Actions\RequestNoticeTemplate`. Corre con el espacio de trabajo activo.
 */
final class NoticeTemplate
{
    /**
     * `none`: no hay WhatsApp; `unofficial`: sale como un mensaje normal, sin aprobar nada; `missing`: falta pedir la aprobación; `pending`,
     * `approved`, `rejected`, `paused` y `disabled`: lo que dijo Meta; `other_number`: está aprobada en un número que ya no está.
     *
     * @return array{status: string, number: string|null, template: array{id: string, name: string}|null, reason: string|null, advice: string|null}
     */
    public static function status(Workspace $workspace, ?Template $template): array
    {
        $number = ChannelAccount::defaultFor(Channel::WhatsApp);
        $template = $number !== null && ! $number->isUnofficial() ? $template : null;
        $issue = $template !== null ? WhatsAppApproval::issue($workspace->id, $template->id) : null;
        $status = match (true) {
            $number === null => 'none',
            $number->isUnofficial() => 'unofficial',
            $template === null, ($issue['code'] ?? null) === WhatsAppApproval::NOT_LINKED => 'missing',
            default => $issue['code'] ?? 'approved',
        };
        $code = $status === WhatsAppApproval::REJECTED ? (string) WaTemplate::query()->whereKey($template?->wa_template_id)->value('rejected_reason') : null;

        return [
            'status' => $status,
            'number' => $number?->identity,
            'template' => $template !== null ? ['id' => $template->publicId(), 'name' => $template->name] : null,
            'reason' => $code !== null ? WhatsAppApproval::reason($code) : null,
            'advice' => $code !== null ? WhatsAppApproval::advice($code) : null,
        ];
    }

    /** La de la biblioteca que el negocio tiene en Plantillas, si la tiene. */
    public static function installed(string $key): ?Template
    {
        return Template::query()->inLibrary()->where('library_key', $key)->where('status', '!=', 'archived')->oldest()->first();
    }
}
