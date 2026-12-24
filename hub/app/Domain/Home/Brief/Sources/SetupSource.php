<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Sources;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que falta para que algo funcione (0.89.0): la web sin conectar, el historial que se detuvo y ningún canal por donde escribir. Quien ya
 * atiende por WhatsApp sin tener una web puede quitar «Conecta tu web»; mientras no haya nada conectado, no. Al conectar un canal ya invita la
 * tarjeta de arriba si está: ahí solo sale en el aviso.
 */
final class SetupSource implements BriefSource
{
    public function __construct(private readonly HomeConversations $conversations) {}

    public function group(): string
    {
        return 'setup';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        $known = $context->strategies;
        $channel = $known->hasChannel('whatsapp', 'email', 'messenger', 'instagram');
        if (! $known->hasSite()) {
            $pending = $known->pendingSiteId();

            return [OwnPoint::make('connect_site', $this->group(), $channel ? BriefPoint::GAIN : BriefPoint::LOSING, ['kind' => 'link', 'to' => $pending !== null ? 'sitios/st_'.$pending : 'sitios?conectar=1'],
                ability: 'manageSites', dismissible: $channel)];
        }
        $points = [];
        $import = $known->import();
        if (in_array($import['status'], ['failed', 'paused'], true)) {
            $points[] = OwnPoint::make('import_failed', $this->group(), BriefPoint::LOSING, ['kind' => 'link', 'to' => 'sitios/st_'.$import['site_id']], ability: 'manageSites', dismissible: false);
        }
        if (! $known->hasChannel('whatsapp', 'email')) {
            $points[] = OwnPoint::make('connect_channel', $this->group(), BriefPoint::LOSING, ['kind' => 'link', 'to' => 'canales'], ability: 'manageWorkspace', dismissible: false,
                noticeOnly: $known->module('inbox') && ! $this->conversations->live($workspace, $known));
        }

        return $points;
    }
}
