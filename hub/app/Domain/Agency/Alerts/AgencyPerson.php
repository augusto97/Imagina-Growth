<?php

declare(strict_types=1);

namespace App\Domain\Agency\Alerts;

use App\Domain\Notices\Support\NoticePreferences;
use App\Domain\Workspaces\Enums\WorkspaceRole;

/** Alguien del equipo de una agencia, con lo que hace falta para contarle lo de sus clientes (`AgencyPeople`). */
final class AgencyPerson
{
    /**
     * @param  array<string, bool>  $settings  por dónde quiere «Clientes de tu agencia» (`AgencyNotices`)
     * @param  string  $homeId  su negocio: el más antiguo de la agencia donde es del equipo (el propio de la agencia casi siempre)
     * @param  array<string, string>  $roles  los negocios de la agencia donde es del equipo, con su rol
     */
    public function __construct(
        public readonly string $id,
        public readonly string $email,
        public readonly array $settings,
        public readonly string $homeId,
        public readonly array $roles,
    ) {}

    /** ¿Lo de ese negocio le llega por la agencia? El suyo no: ahí ya recibe el aviso de siempre, completo y al momento. */
    public function follows(string $workspaceId): bool
    {
        return $workspaceId !== $this->homeId || ! NoticePreferences::manager(WorkspaceRole::tryFrom($this->roles[$workspaceId] ?? ''));
    }

    public function wants(string $channel): bool
    {
        return ($this->settings[$channel] ?? false) === true;
    }
}
