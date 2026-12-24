<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Por dónde le llegan al cliente las novedades de su caso y qué falta para que le lleguen (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4 y §5):
 * por WhatsApp, en qué va la plantilla «Novedad de tu caso»; por correo, desde cuál sale. Es la misma regla con la que sale cada una
 * (`CaseMessenger`). Solo dice estados: los textos los pone el panel. Corre con el espacio de trabajo activo.
 */
final class CaseNews
{
    /** La de la biblioteca: se la manda a aprobar `Actions\PrepareCaseTemplate`. */
    public const TEMPLATE = 'wa_case_update';

    /** @return array{whatsapp: array{status: string, number: string|null, template: array{id: string, name: string}|null, reason: string|null, advice: string|null}, email: array{status: string, from: string|null}} */
    public static function for(Workspace $workspace): array
    {
        return ['whatsapp' => self::whatsApp($workspace), 'email' => self::email($workspace)];
    }

    /**
     * `none`: no hay WhatsApp; `unofficial`: sale como un mensaje normal, sin aprobar nada; `missing`: falta pedir la aprobación; `pending`,
     * `approved`, `rejected`, `paused` y `disabled`: lo que dijo Meta; `other_number`: está aprobada en un número que ya no está.
     *
     * @return array{status: string, number: string|null, template: array{id: string, name: string}|null, reason: string|null, advice: string|null}
     */
    public static function whatsApp(Workspace $workspace): array
    {
        $number = ChannelAccount::defaultFor(Channel::WhatsApp);
        $template = $number !== null && ! $number->isUnofficial() ? self::template($workspace) : null;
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

    /** La elegida en los ajustes de los casos, si sigue en Plantillas. */
    public static function template(Workspace $workspace): ?Template
    {
        $chosen = CaseSettings::for($workspace)['template'];

        return $chosen !== null ? Template::findByPublicId($chosen) : null;
    }

    /**
     * `own`: desde el correo del negocio; `platform`: desde el de la plataforma, con el nombre del negocio; `none`: no sale ninguno.
     *
     * @return array{status: string, from: string|null}
     */
    private static function email(Workspace $workspace): array
    {
        $own = ChannelAccount::defaultFor(Channel::Email);

        return match (true) {
            $own !== null => ['status' => 'own', 'from' => $own->credential('from_email') ?? $own->identity],
            PlatformMail::covers($workspace, Channel::Email, MessageKind::Transactional) => ['status' => 'platform', 'from' => (string) config('mail.from.address')],
            default => ['status' => 'none', 'from' => null],
        };
    }
}
