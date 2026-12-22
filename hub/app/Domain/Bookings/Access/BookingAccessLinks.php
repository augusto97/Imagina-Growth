<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Access;

use App\Domain\Bookings\Models\BookingAccessLink;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * El enlace personal de la agenda (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.3): abre la página de reservas como
 * esa persona, sin escribir sus datos. Es una credencial: solo se guarda su huella (sha256), se busca dentro del negocio de
 * la página, vence y se puede anular. El token no va a los registros, a la auditoría ni a los enlaces rastreados
 * (`LinkRewriter`). Corre con el espacio de trabajo activo.
 */
final class BookingAccessLinks
{
    /** Lo que vale el que manda el equipo o el agente. */
    public const DAYS = 30;

    /** Lo que vale el que se pide en la página: lo pudo pedir otra persona. */
    public const PAGE_HOURS = 24;

    /** Dos páginas abiertas en este rato son la misma visita (`uses`). */
    private const VISIT_MINUTES = 30;

    /** `/p/{clave}/reservar/mi/{token}`: no se cambia por un enlace rastreado (quedaría guardado en claro). */
    public const URL_PATTERN = '#^https?://[^/]+/p/[^/]+/reservar/mi/[A-Za-z0-9]{40}(?:[/?\#]|$)#';

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * Crea el enlace. La dirección en claro solo existe en esta respuesta.
     *
     * @param  'chat'|'team'|'page'  $via
     * @return array{link: BookingAccessLink, url: string}
     */
    public function create(Workspace $workspace, Contact $contact, string $via, ?string $userId = null): array
    {
        $token = Str::random(40);
        $link = BookingAccessLink::query()->create([
            'workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'token_hash' => self::hash($token), 'created_via' => $via, 'created_by' => $userId,
            'expires_at' => $via === 'page' ? now()->addHours(self::PAGE_HOURS) : now()->addDays(self::DAYS),
        ]);
        $this->audit->handle('booking_access_link.created', $link, ['contact' => $contact->publicId(), 'via' => $via], $workspace->id);

        return ['link' => $link, 'url' => BookingSettings::pageUrl($workspace, 'mi/'.$token)];
    }

    /** Quién abre la página con ese enlace; null si no existe, es de otro negocio, venció, se anuló o su perfil ya no está. */
    public function open(Workspace $workspace, string $token): ?BookingVisitor
    {
        if (preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }
        $link = BookingAccessLink::query()->where('token_hash', self::hash($token))->first();
        $contact = $link !== null && $link->isUsable() ? BookingRules::current($workspace, Contact::query()->find($link->contact_id)) : null;
        if ($link === null || $contact === null) {
            return null;
        }
        if ($link->last_used_at === null || $link->last_used_at->lt(now()->subMinutes(self::VISIT_MINUTES))) {
            $link->increment('uses', 1, ['last_used_at' => now()]);
        }

        return BookingVisitor::link($contact, $token);
    }

    public function revoke(BookingAccessLink $link): void
    {
        if ($link->revoked_at !== null) {
            return;
        }
        $link->forceFill(['revoked_at' => now()])->save();
        $this->audit->handle('booking_access_link.revoked', $link, [], $link->workspace_id);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
