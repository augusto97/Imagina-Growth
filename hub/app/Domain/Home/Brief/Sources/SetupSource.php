<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Sources;

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Queries\HomeConversations;
use App\Domain\Onboarding\Queries\OnboardingState;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que falta para que algo funcione (0.89.0): la web sin conectar, el historial que se detuvo y ningún canal por donde escribir. Quien ya
 * atiende por WhatsApp sin tener una web puede quitar «Conecta tu web»; mientras no haya nada conectado, no.
 *
 * Conectar la web o un canal no se repite en el Inicio si ya lo dice una tarjeta de arriba (la de la configuración mientras no termine, o la que
 * invita a conectar WhatsApp): ahí solo va en el aviso, y con la configuración abierta lleva a ese paso, que espera la conexión en vivo. Si el
 * WhatsApp que había se desconectó, basta con el aviso rojo de arriba; y lo que se detuvo por no tener canal se arregla con este mismo punto (`cause`).
 */
final class SetupSource implements BriefSource
{
    public function __construct(private readonly HomeConversations $conversations, private readonly OnboardingState $onboarding) {}

    public function group(): string
    {
        return 'setup';
    }

    public function points(Workspace $workspace, BriefContext $context): array
    {
        $known = $context->strategies;
        $channel = $known->hasChannel('whatsapp', 'email', 'messenger', 'instagram');
        $open = $this->onboarding->open($known);
        if (! $known->hasSite()) {
            $pending = $known->pendingSiteId();
            $to = $open ? 'configurar?paso=connect' : ($pending !== null ? 'sitios/st_'.$pending : 'sitios?conectar=1');

            return [OwnPoint::make('connect_site', $this->group(), $channel ? BriefPoint::GAIN : BriefPoint::LOSING, ['kind' => 'link', 'to' => $to], ability: 'manageSites', dismissible: $channel, noticeOnly: $open)];
        }
        $points = [];
        $import = $known->import();
        if (in_array($import['status'], ['failed', 'paused'], true)) {
            $points[] = OwnPoint::make('import_failed', $this->group(), BriefPoint::LOSING, ['kind' => 'link', 'to' => 'sitios/st_'.$import['site_id']], ability: 'manageSites', dismissible: false);
        }
        if (! $known->hasChannel('whatsapp', 'email')) {
            $points[] = OwnPoint::make('connect_channel', $this->group(), BriefPoint::LOSING,
                ['kind' => 'link', 'to' => $open ? 'configurar?paso=channels' : 'canales', 'payload' => ['cause' => ['whatsapp_down', 'channel:whatsapp', 'channel:email']]], ability: 'manageWorkspace', dismissible: false,
                noticeOnly: $open || ($known->module('inbox') && ! $this->conversations->live($workspace, $known)));
        }

        return $points;
    }
}
