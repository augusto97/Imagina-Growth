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
use App\Domain\Messaging\Forms\Exceptions\ChatFormFailed;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Services\Leads\Models\LeadQualificationSet;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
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
 * La IA nunca manda un formulario sola: lo manda una persona desde la bandeja o una automatización del negocio (0.81.0).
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
            $sources = $this->sources($workspace, $kind, Contact::query()->find($conversation->contact_id));
            $kinds[] = ['kind' => $kind, 'reason' => $sources === [] ? 'empty' : null, 'sources' => $sources];
        }

        return ['blocked' => $this->blocked($conversation, $account), 'kinds' => $kinds];
    }

    /**
     * Los formularios del negocio sin un chat a la vista (0.81.0): para el paso «Enviar un formulario» de una automatización y
     * el botón de una plantilla. Agendar trae todos los servicios activos: lo que cada persona puede se decide al enviar.
     *
     * @return array{available: bool, kinds: list<array{kind: string, reason: string|null, sources: list<array{id: string, name: string}>}>}
     */
    public function catalog(Workspace $workspace): array
    {
        $kinds = [];
        foreach (self::KINDS as $kind) {
            $sources = $this->allowed($workspace, $kind) ? ($kind !== 'booking' ? $this->sources($workspace, $kind, null)
                : array_values(BookingService::query()->where('active', true)->orderBy('name')->limit(self::SOURCES_MAX)->get()
                    ->map(fn (BookingService $s) => ['id' => $s->publicId(), 'name' => (string) $s->name])->all())) : null;
            $kinds[] = ['kind' => $kind, 'reason' => $sources === null ? 'plan' : ($sources === [] ? 'empty' : null), 'sources' => $sources ?? []];
        }

        return ['available' => ChannelAccount::query()->where('channel', Channel::WhatsApp->value)->get()->contains(fn (ChannelAccount $a) => $this->accountReady($a)), 'kinds' => $kinds];
    }

    /**
     * El formulario de cotizar o de calificar de una fuente activa: su JSON y lo que se guarda con cada envío.
     *
     * @return array{json: array<string, mixed>, data: array{title: string, fields: array<string, mixed>}, source_id: string, name: string}
     *
     * @throws ChatFormFailed
     */
    public static function built(Workspace $workspace, string $kind, string $sourceId): array
    {
        if ($kind === 'quote') {
            $id = PrefixedId::decode(QuoteCalculator::ID_PREFIX, $sourceId);
            $source = $id !== null ? QuoteCalculator::query()->where('workspace_id', $workspace->id)->where('status', 'active')->find($id) : null;
            $built = $source !== null ? FlowJson::quote($source) ?? throw new ChatFormFailed(__('Ese cotizador tiene demasiadas preguntas para un formulario de WhatsApp.'), 'too_long') : null;
        } else {
            $id = PrefixedId::decode(LeadQualificationSet::ID_PREFIX, $sourceId);
            $source = $id !== null ? LeadQualificationSet::query()->where('workspace_id', $workspace->id)->where('active', true)->find($id) : null;
            $built = $source !== null ? FlowJson::qualify($source) ?? throw new ChatFormFailed(__('Esas preguntas no caben en un formulario de WhatsApp.'), 'too_long') : null;
        }
        if ($source === null || $built === null) {
            throw new ChatFormFailed(__('Eso ya no está disponible. Elige otro.'), 'source');
        }

        return ['json' => $built['json'], 'data' => ['title' => (string) $source->name, 'fields' => $built['fields']], 'source_id' => $source->id, 'name' => (string) $source->name];
    }

    /**
     * El servicio como sale en el formulario (0.79.0): «Soporte por horas · $80.000, se paga antes» (con un anticipo, «$80.000,
     * reservas con $24.000») o, si usa uno, «Clase de yoga · Con tu paquete» (0.83.0). El nombre se acorta para que el precio siempre se lea.
     */
    public static function bookingName(BookingService $service, BookingDecision $decision): string
    {
        if (! in_array($decision->payment, ['before', 'package'], true)) {
            return (string) $service->name;
        }
        $price = ' · '.($decision->payment === 'package' ? __('Con tu paquete') : ChatSlots::cost($service, $decision));

        return Str::limit((string) $service->name, max(10, FlowJson::SUBHEADING - mb_strlen($price) - 1), '…').$price;
    }

    /** @return list<array{id: string, name: string}> */
    private function sources(Workspace $workspace, string $kind, ?Contact $contact): array
    {
        return array_values(match ($kind) {
            // Solo lo que esa persona puede agendar por el chat (0.79.0).
            'booking' => array_slice(array_map(fn (array $r) => ['id' => $r['service']->publicId(), 'name' => self::bookingName($r['service'], $r['decision'])],
                array_filter($this->rules->offered($workspace, $contact, 'chat', 'chat'), fn (array $r) => $r['decision']->allowed)), 0, self::SOURCES_MAX),
            'quote' => QuoteCalculator::query()->where('status', 'active')->orderBy('name')->limit(self::SOURCES_MAX)->get()
                ->filter(fn (QuoteCalculator $c) => FlowJson::quote($c) !== null)
                ->map(fn (QuoteCalculator $c) => ['id' => $c->publicId(), 'name' => (string) $c->name])->values()->all(),
            default => LeadQualificationSet::query()->where('active', true)->orderBy('position')->limit(self::SOURCES_MAX)->get()
                ->filter(fn (LeadQualificationSet $s) => FlowJson::qualify($s) !== null)
                ->map(fn (LeadQualificationSet $s) => ['id' => $s->publicId(), 'name' => (string) $s->name])->values()->all(),
        });
    }
}
