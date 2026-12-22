<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Chat\ChatSlots;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Services\Leads\Models\LeadQualificationSet;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * **La** regla de los formularios de WhatsApp en un chat (0.52.0, modulos.md M11): qué se puede mandar y por qué no.
 *
 * - Solo por un número oficial (`ChannelCapabilities::$forms`, Meta Cloud) activo, con su cuenta de WhatsApp Business y
 *   su token: el formulario se publica en esa cuenta.
 * - Solo con la ventana de 24 h abierta: es un mensaje de servicio, como los botones.
 * - Agendar (`booking`) con el módulo de citas del plan y servicios que esa persona pueda agendar por el chat (`BookingRules`); cotizar (`quote`) con el cotizador y uno
 *   activo que quepa en una pantalla; calificar (`qualify`) con servicios en el plan y un juego de preguntas activo.
 *
 * La IA nunca manda un formulario sola: lo manda una persona desde la bandeja.
 */
final class ChatForms
{
    public const KINDS = ['booking', 'quote', 'qualify'];

    /** Lo que se busca para agendar: hasta 60 horarios, hasta 10 por día (`ChatSlots`, 14 días). */
    public const SLOT_MAX = 60;

    public const SLOTS_PER_DAY = 10;

    private const PLAN = ['booking' => 'bookings', 'quote' => 'quotes', 'qualify' => 'services'];

    private const SOURCES_MAX = 50;

    public function __construct(private readonly Entitlements $entitlements, private readonly DriverRegistry $drivers, private readonly BookingRules $rules) {}

    public function accountReady(?ChannelAccount $account): bool
    {
        return $account !== null && $account->channel === Channel::WhatsApp && $account->status === 'active'
            && $this->drivers->capabilitiesOf($account)->forms
            && $account->credential('waba_id') !== null && $account->credential('access_token') !== null;
    }

    /** `channel` (el número no los tiene), `window` (la ventana de 24 h está cerrada) o null. */
    public function blocked(Conversation $conversation, ?ChannelAccount $account): ?string
    {
        if (! $this->accountReady($account)) {
            return 'channel';
        }

        return ConversationWindow::state(Channel::WhatsApp, $conversation->window_expires_at, $conversation->last_inbound_at) === ConversationWindow::OPEN
            ? null : 'window';
    }

    public function allowed(Workspace $workspace, string $kind): bool
    {
        return isset(self::PLAN[$kind]) && $this->entitlements->allows($workspace, self::PLAN[$kind]);
    }

    /**
     * Lo que ve la bandeja: si se puede y, por tipo, de qué se puede mandar (`{id, name}`) o por qué no (`plan`, `empty`).
     *
     * @return array{blocked: string|null, kinds: list<array{kind: string, reason: string|null, sources: list<array{id: string, name: string}>}>}
     */
    public function options(Workspace $workspace, Conversation $conversation): array
    {
        $account = ChannelAccount::query()->find($conversation->channel_account_id);
        $kinds = [];
        foreach (self::KINDS as $kind) {
            if (! $this->allowed($workspace, $kind)) {
                $kinds[] = ['kind' => $kind, 'reason' => 'plan', 'sources' => []];

                continue;
            }
            $sources = $this->sources($workspace, $conversation, $kind);
            $kinds[] = ['kind' => $kind, 'reason' => $sources === [] ? 'empty' : null, 'sources' => $sources];
        }

        return ['blocked' => $this->blocked($conversation, $account), 'kinds' => $kinds];
    }

    /**
     * El servicio como sale en el formulario (0.79.0): «Soporte por horas · $80.000, se paga antes». El nombre se acorta para
     * que el precio siempre se lea.
     */
    public static function bookingName(BookingService $service, BookingDecision $decision): string
    {
        if ($decision->payment !== 'before') {
            return (string) $service->name;
        }
        $price = ' · '.__(':amount, se paga antes', ['amount' => ChatSlots::money($decision->amount, $decision->currency)]);

        return Str::limit((string) $service->name, max(10, FlowJson::SUBHEADING - mb_strlen($price) - 1), '…').$price;
    }

    /** @return list<array{id: string, name: string}> */
    private function sources(Workspace $workspace, Conversation $conversation, string $kind): array
    {
        return array_values(match ($kind) {
            // Solo lo que esa persona puede agendar por el chat (0.79.0).
            'booking' => array_slice(array_map(fn (array $r) => ['id' => $r['service']->publicId(), 'name' => self::bookingName($r['service'], $r['decision'])],
                array_filter($this->rules->offered($workspace, Contact::query()->find($conversation->contact_id), 'chat', 'chat'), fn (array $r) => $r['decision']->allowed)), 0, self::SOURCES_MAX),
            'quote' => QuoteCalculator::query()->where('status', 'active')->orderBy('name')->limit(self::SOURCES_MAX)->get()
                ->filter(fn (QuoteCalculator $c) => FlowJson::quote($c) !== null)
                ->map(fn (QuoteCalculator $c) => ['id' => $c->publicId(), 'name' => (string) $c->name])->values()->all(),
            default => LeadQualificationSet::query()->where('active', true)->orderBy('position')->limit(self::SOURCES_MAX)->get()
                ->filter(fn (LeadQualificationSet $s) => FlowJson::qualify($s) !== null)
                ->map(fn (LeadQualificationSet $s) => ['id' => $s->publicId(), 'name' => (string) $s->name])->values()->all(),
        });
    }
}
