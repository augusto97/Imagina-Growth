<?php

declare(strict_types=1);

namespace App\Domain\Agency\Earnings;

use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Platform\Support\CurrentImpersonation;
use App\Domain\Workspaces\Models\User;

/**
 * La única puerta de lo que gana una agencia (0.94.0, docs/diseno/para-la-agencia.md §5): la abre quien es **dueño de esa agencia**, con su propia
 * cuenta. Nadie más: ni el cliente, ni su equipo, ni los demás de la agencia, ni el soporte de la plataforma, tampoco cuando entra como esa
 * persona. Todo lo que muestre, mande o guarde un valor de `agency_client_prices` pregunta aquí.
 */
final class EarningsDoor
{
    public static function opens(User $user, string $accountId): bool
    {
        return ! CurrentImpersonation::active() && AgencyAccess::isOwner($user, $accountId);
    }

    /** @return list<string> las agencias de las que es dueño */
    public static function accountIds(User $user): array
    {
        return array_values(array_filter(AgencyAccess::accountIds($user), fn (string $id): bool => self::opens($user, $id)));
    }
}
