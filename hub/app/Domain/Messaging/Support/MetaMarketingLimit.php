<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * El tope de Meta de mensajes de marketing por persona (error 131049, «to maintain healthy ecosystem engagement»,
 * 0.45.0): Meta no entregó un marketing porque esa persona ya recibió muchos de todas las empresas. Reintentar enseguida
 * no sirve y gasta reputación, así que el próximo marketing por WhatsApp a esa persona espera `HOLD_HOURS`
 * (`SendPolicy`, paso 5b, `meta_marketing_limit`) y, si en un día le pasa a `NOTICE_AT` personas o más, el dueño y los
 * administradores reciben un aviso con qué hacer. Los mensajes de servicio y utilidad no se frenan. **[verificar]** las
 * horas con la documentación de Meta vigente.
 */
final class MetaMarketingLimit
{
    public const ERROR_CODE = '131049';

    /**
     * Desde marzo de 2027 Meta responde `131066` (en lugar de `131049`) cuando no entrega un marketing por la calidad de
     * la plantilla; los dos frenan igual (0.69.9).
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/support/error-codes
     */
    public const ERROR_CODES = [self::ERROR_CODE, '131066'];

    public const HOLD_HOURS = 24;

    /** Cuántas personas frenadas en un día (hora del negocio) hacen el aviso. */
    public const NOTICE_AT = 5;

    /** ¿Es uno de los errores del tope de Meta por persona? */
    public static function matches(?string $code): bool
    {
        return $code !== null && in_array($code, self::ERROR_CODES, true);
    }

    /** Anota que Meta frenó un marketing a esa persona: la espera y la cuenta del día. */
    public static function record(Workspace $workspace, Message $message): void
    {
        if ($message->contact_id === null) {
            return;
        }
        $until = CarbonImmutable::now()->addHours(self::HOLD_HOURS);
        Cache::put(self::key($workspace->id, $message->contact_id), $until->getTimestamp(), $until);
        $day = CarbonImmutable::now((string) ($workspace->timezone ?: 'America/Bogota'))->format('Y-m-d');
        $countKey = RedisKey::for($workspace->id, 'wamktlimit:n:'.$day);
        Cache::add($countKey, 0, now()->addDays(2));
        $count = (int) Cache::increment($countKey);
        Log::info('igr.messaging.meta_marketing_limit', ['workspace' => $workspace->id, 'message' => $message->id, 'today' => $count]);
        if ($count === self::NOTICE_AT) {
            self::notify($workspace, $day);
        }
    }

    /** Hasta cuándo espera el marketing por WhatsApp a esa persona, o null si no espera. */
    public static function until(string $workspaceId, string $contactId): ?CarbonImmutable
    {
        $ts = Cache::get(self::key($workspaceId, $contactId));
        if (! is_numeric($ts) || (int) $ts <= CarbonImmutable::now()->getTimestamp()) {
            return null;
        }

        return CarbonImmutable::createFromTimestamp((int) $ts);
    }

    public static function key(string $workspaceId, string $contactId): string
    {
        return RedisKey::for($workspaceId, 'wamktlimit:'.$contactId);
    }

    private static function notify(Workspace $workspace, string $day): void
    {
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'messaging.meta_limit',
            group: 'connections',
            title: __('Meta frenó mensajes de marketing por WhatsApp hoy'),
            body: __('Meta limita cuántas promociones recibe cada persona de todas las empresas, y hoy no entregó las de :n personas o más. A ellas les escribimos de nuevo en :hours horas. Para que lleguen más, escribe a quienes compran o responden y manda mensajes útiles, no solo descuentos.', [
                'n' => self::NOTICE_AT, 'hours' => self::HOLD_HOURS,
            ]),
            path: 'consentimiento?seccion=envios',
            dedupe: 'meta_limit:'.$day,
        ));
    }
}
