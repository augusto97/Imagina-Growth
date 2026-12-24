<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Enums;

enum AccountRole: string
{
    case AgencyOwner = 'agency_owner';
    case AgencyMember = 'agency_member';

    /** @return 'owner'|'member' como lo dice la API: dueño de la agencia o equipo de la agencia */
    public function short(): string
    {
        return $this === self::AgencyOwner ? 'owner' : 'member';
    }

    public static function fromShort(string $value): self
    {
        return $value === 'owner' ? self::AgencyOwner : self::AgencyMember;
    }
}
