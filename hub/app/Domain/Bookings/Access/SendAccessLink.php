<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Access;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Models\BookingAccessLink;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Manda el enlace personal de la agenda (0.79.0): por el chat, si se le puede escribir, o al correo guardado. Es
 * transaccional: no lleva ofertas ni pide consentimiento de marketing (docs/diseno/acciones-chat-citas-pago.md §13).
 */
final class SendAccessLink
{
    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly SendInboxMessage $inbox, private readonly Branding $branding) {}

    /**
     * Como mensaje de quien atiende: con la ventana cerrada no sale y hay que copiarlo.
     *
     * @param  string  $actor  ULID de quien lo manda
     */
    public function byChat(Workspace $workspace, Conversation $conversation, Contact $contact, BookingAccessLink $link, string $url, string $actor): bool
    {
        $result = $this->inbox->handle($conversation, ['type' => 'text', 'client_id' => 'booking-link-'.$link->id, 'text' => self::text($workspace, $contact, $link, $url)], $actor);

        return in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true);
    }

    /** Siempre al correo guardado en su ficha, nunca a uno que alguien escribió. */
    public function byEmail(Workspace $workspace, Contact $contact, BookingAccessLink $link, string $url): bool
    {
        if ($contact->email === null || $contact->email === '') {
            return false;
        }
        $business = self::business($workspace);

        return $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $contact->id, channel: Channel::Email, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $link->publicId(),
            context: [
                'subject' => __('Tu enlace para agendar con :business', ['business' => $business]),
                'text' => self::text($workspace, $contact, $link, $url),
                'html' => view('bookings.access-mail', [
                    'business' => $business, 'name' => self::firstName($contact), 'url' => $url, 'until' => self::until($workspace, $link),
                    'requested' => $link->created_via === 'page', 'color' => PublicBooking::accent($workspace, $this->branding->for($workspace)->primaryColor),
                ])->render(),
            ],
            idempotencyKey: 'booking-link:'.$link->id.':email',
        ))->sent();
    }

    private static function text(Workspace $workspace, Contact $contact, BookingAccessLink $link, string $url): string
    {
        $name = self::firstName($contact);

        return ($name !== null ? __('Hola, :name.', ['name' => $name]).' ' : '')
            .__('Este es tu enlace para agendar con :business sin escribir tus datos: :url', ['business' => self::business($workspace), 'url' => $url])."\n"
            .__('Es solo para ti: no lo compartas. Sirve hasta el :date.', ['date' => self::until($workspace, $link)]);
    }

    private static function until(Workspace $workspace, BookingAccessLink $link): string
    {
        $tz = $workspace->timezone ?: 'America/Bogota';
        $at = CarbonImmutable::instance($link->expires_at);

        return PublicBooking::day($at, $tz).($link->created_via === 'page' ? ', '.PublicBooking::time($at, $tz) : '');
    }

    private static function firstName(Contact $contact): ?string
    {
        $name = Str::squish((string) $contact->first_name);

        return $name !== '' ? $name : null;
    }

    private static function business(Workspace $workspace): string
    {
        return (string) ($workspace->getAttribute('legal_name') ?: $workspace->name);
    }
}
