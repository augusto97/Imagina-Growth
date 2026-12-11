<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Cómo se le puede escribir a una persona, tenga o no consentimiento de marketing (0.32.0, K13: el filtro «Se le puede
 * escribir por» de Personas y el atributo `reach` de los grupos, con la misma regla). WhatsApp es tener un teléfono o una
 * identidad de WhatsApp (`wa_id`, `wa_bsuid`: coexistencia, sin el número); correo, tener correo.
 */
final class ContactReach
{
    public const CHANNELS = ['whatsapp', 'email'];

    /** Identidades que dicen que la persona tiene WhatsApp aunque no tengamos su teléfono (coexistencia). */
    public const WHATSAPP_IDENTITIES = ['wa_id', 'wa_bsuid'];

    /**
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @param  string  $alias  la tabla o el alias de `contacts` en la consulta
     * @return TQuery
     */
    public static function apply(Builder|QueryBuilder $query, string $workspaceId, string $channel, string $alias = 'contacts', bool $not = false): Builder|QueryBuilder
    {
        $reach = function ($q) use ($workspaceId, $channel, $alias): void {
            if ($channel === 'email') {
                $q->whereNotNull($alias.'.email_bidx');

                return;
            }
            $q->whereNotNull($alias.'.phone_bidx')
                ->orWhereExists(fn ($s) => $s->from('contact_identities as ci')->selectRaw('1')
                    ->whereColumn('ci.contact_id', $alias.'.id')->where('ci.workspace_id', $workspaceId)
                    ->whereIn('ci.type', self::WHATSAPP_IDENTITIES));
        };
        $not ? $query->whereNot($reach) : $query->where($reach);

        return $query;
    }
}
