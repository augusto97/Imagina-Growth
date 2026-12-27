<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;

/**
 * Qué datos escribió quien agendó en la página (0.79.0). Con el correo de otra persona, «te enviamos los detalles por
 * WhatsApp» le contaría que ella ya es cliente y tiene teléfono: la confirmación solo nombra los canales cuyo dato escribió.
 * Se recuerda en la caché con la huella del enlace de la cita; sin registro no se nombra ninguno.
 */
final class TypedContact
{
    private const DAYS = 7;

    public const ALL = ['whatsapp', 'email'];

    /** @param list<string> $channels `ALL` si entró con su enlace personal: ahí sí sabemos quién es */
    public static function remember(Workspace $workspace, string $token, array $channels): void
    {
        Cache::put(self::key($workspace, $token), $channels, now()->addDays(self::DAYS));
    }

    /** @return list<string> los canales que la página de esa cita puede nombrar */
    public static function channels(Workspace $workspace, Appointment $appointment): array
    {
        $typed = Cache::get(self::key($workspace, (string) $appointment->manage_token));

        return match (true) {
            is_array($typed) => array_values(array_intersect(self::ALL, $typed)),
            $appointment->channel === 'page' => [],
            // En el chat de la web también se escribe el correo sin probar que es suyo, y a un correo se le puede poner otro remitente.
            in_array($appointment->channel, ['agent', 'inbox'], true) && Conversation::query()->where('contact_id', $appointment->contact_id)
                ->whereIn('channel_account_id', ChannelAccount::query()->select('id')->whereIn('channel', array_column(ChatIdentity::UNSURE, 'value')))->exists() => [],
            default => self::ALL,
        };
    }

    /** @return list<string>|null los que escribió quien tiene esa página (0.83.0, la compra de un paquete); null si no se sabe */
    public static function of(Workspace $workspace, string $token): ?array
    {
        $typed = Cache::get(self::key($workspace, $token));

        return is_array($typed) ? array_values(array_intersect(self::ALL, $typed)) : null;
    }

    private static function key(Workspace $workspace, string $token): string
    {
        return 'igr-booking-typed:'.$workspace->id.':'.ManageToken::hash($token);
    }
}
