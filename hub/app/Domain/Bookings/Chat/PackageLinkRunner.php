<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PackageNotSellable;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Packages\PackageCatalog;
use App\Domain\Bookings\Packages\SellPackage;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Runners\Own\OwnRunner;
use App\Domain\Intelligence\Ai\Agent\Support\AgentPaymentLink;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Money\Decimal;
use Illuminate\Contracts\Cache\LockTimeoutException;

/**
 * Mandar el enlace de un paquete de sesiones (0.90.0), cuando lo confirma el cliente o lo autoriza el equipo. Es un cobro más: su permiso
 * es el de «Mandar un cobro». El paquete se vende como está: aquí no se cambia su precio.
 */
final class PackageLinkRunner extends OwnRunner
{
    public function __construct(private readonly PackageCatalog $catalog, private readonly SellPackage $sell) {}

    public function type(): string
    {
        return OwnThings::type(OwnThings::PACKAGE);
    }

    /** @return array<string, mixed> */
    public static function data(BookingPackage $package, string $currency): array
    {
        return ['package' => $package->id, 'name' => $package->name, 'sessions' => $package->sessions, 'price' => Decimal::of($package->price), 'currency' => $currency];
    }

    public function system(AgentAction $action): string
    {
        return (string) __('tu cuenta de cobros');
    }

    public function summary(ActionCall $call): string
    {
        return (string) __('Te mando el enlace para pagar :what: :amount. ¿Confirmas?', ['what' => self::str($call, 'name'), 'amount' => self::price($call)]);
    }

    public function fields(ActionCall $call): array
    {
        return [
            self::field('name', (string) __('Paquete'), self::str($call, 'name')),
            self::field('sessions', (string) __('Sesiones'), self::str($call, 'sessions')),
            self::field('price', (string) __('Valor'), self::price($call)),
        ];
    }

    public function cannot(ActionCall $call): ?string
    {
        $package = $this->package($call);

        return match (true) {
            $package === null => (string) __('El paquete «:name» ya no se vende por el chat. Revísalo en Agenda → Paquetes.', ['name' => self::str($call, 'name')]),
            ! Decimal::equals((string) $package->price, self::str($call, 'price')) => (string) __('El precio de «:name» cambió: ahora vale :now. Dile que no y, si el cliente lo sigue queriendo, la IA lo pide con el de ahora.',
                ['name' => self::str($call, 'name'), 'now' => ChatSlots::money((string) $package->price, self::str($call, 'currency'))]),
            default => null,
        };
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $started = hrtime(true);
        $ms = fn (): int => intdiv(hrtime(true) - $started, 1_000_000);
        [$package, $contact, $chat] = [$this->package($call), $call->contact, $call->conversation];
        if (($why = $this->cannot($call)) !== null || $package === null || $contact === null || $chat === null) {
            return ActionOutcome::failed('refused', $ms(), why: $why);
        }
        $by = $call->runId !== null ? AgentActionRun::query()->whereKey($call->runId)->first()?->decided_by : null;
        // En el chat de la web pudo escribir los datos de otra persona: no se le da el enlace que ella ya tenía.
        $web = ChannelAccount::query()->find($chat->channel_account_id)?->channel === Channel::Web;
        $rules = OwnThings::settingsOf(self::workspace()->id, $chat)->chargeRules();
        try {
            $link = AgentPaymentLink::locked($contact->workspace_id, fn () => $by === null && AgentPaymentLink::limited($contact, $rules) ? null
                : $this->sell->link(self::workspace(), $package, $contact, 'ai', $chat, userId: $by, reuse: ! $web)->link);
        } catch (LockTimeoutException|BookingBusy) {
            return ActionOutcome::failed('busy', $ms(), why: (string) __('Hay otro cobro en curso. Inténtalo otra vez en un momento.'));
        } catch (PackageNotSellable|PaymentLinkFailed $e) {
            // No se creó nada: la compra a medias se borró.
            return ActionOutcome::failed('refused', $ms(), why: $e->getMessage());
        }
        if ($link === null) {
            return ActionOutcome::failed('refused', $ms(), why: (string) __('La IA ya mandó todos los cobros que puede hoy.'));
        }

        return new ActionOutcome(true, null, $ms(), [(string) __('Paquete') => self::str($call, 'name'), (string) __('Valor') => self::price($call)],
            left: ['say' => (string) __('Aquí tienes el enlace para pagar :what: :amount.', ['what' => self::str($call, 'name'), 'amount' => self::price($call)]), 'link' => (string) $link->url, 'charge' => $link->id]);
    }

    private function package(ActionCall $call): ?BookingPackage
    {
        return collect($this->catalog->offered(self::workspace(), 'chat'))->first(fn (BookingPackage $p): bool => $p->id === self::str($call, 'package'));
    }

    private static function price(ActionCall $call): string
    {
        return ChatSlots::money(self::str($call, 'price'), self::str($call, 'currency'));
    }
}
