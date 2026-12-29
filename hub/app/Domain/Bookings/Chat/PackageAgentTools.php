<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PackageNotSellable;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackageCatalog;
use App\Domain\Bookings\Packages\PackagePresenter;
use App\Domain\Bookings\Packages\PackagePrices;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Packages\SellPackage;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Support\AgentPaymentLink;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Tools\ActionTools;
use App\Domain\Intelligence\Ai\Agent\Tools\ChargeTools;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Support\Ids\PrefixedId;
use App\Support\Money\PlusTax;
use Illuminate\Contracts\Cache\LockTimeoutException;

/**
 * Los paquetes de sesiones para el agente (0.83.0, docs/diseno/paquetes-sesiones.md §4), solo si el negocio los usa:
 *
 * - `my_packages`: los de esta persona, con lo que lleva y lo que le queda. En el chat de la web pudo escribir los datos de otra persona:
 *   solo los que compró en ese mismo chat, con el criterio de `pay_appointment_balance`, o todos si comprobó quién es (0.90.0).
 * - `list_packages`: los que se venden por el chat, con su precio y cuándo ofrecerlos.
 * - `send_package_link`: el enlace para pagar uno. Solo si el negocio dejó que la IA mande cobros (`chargeRules`, 0.80.0), con sus
 *   mismos topes y cuando la IA atiende sola (`AgentRun::$organizing`). Si no, sigue una persona.
 *
 * El modelo no calcula nada: precios, ahorro, usadas y disponibles salen de `PackagePresenter`, y el enlace lo crea `SellPackage`.
 *
 * El enlace de un paquete es un cobro más: si el negocio pidió que los confirme el cliente o los autorice el equipo (0.90.0,
 * `OwnThings::CHARGE`), aquí no se crea y se pide por `ActionTools::own` (`PackageLinkRunner`).
 */
final class PackageAgentTools
{
    public const MINE = 'my_packages';

    public const FOR_SALE = 'list_packages';

    public const SEND = 'send_package_link';

    /** Los de una persona y los que se venden: los que caben en una respuesta. */
    private const MAX_MINE = 5;

    private const MAX_FOR_SALE = 12;

    /** En el chat de la web pudo escribir los datos de otra persona. */
    private const WHO = 'En el chat de la web no sabemos quién escribe: no digas si tiene paquetes ni cuántas sesiones le quedan. Ofrécele pedir su enlace personal en personal_link_url, que le llega a sus datos, o pásala a una persona.';

    private const TO_TEAM = 'Tú no puedes mandar el enlace de pago: si quiere uno, pasa el chat al equipo (ready_to_buy) con el nombre del paquete.';

    private const WEB_OTHERS = 'Solo salen los que compró en este mismo chat. Si dice que tiene otros, no se lo confirmes: ofrécele pedir su enlace personal en personal_link_url o pásala a una persona.';

    private const PROCESSING = 'Ya hay un pago en proceso por ese paquete: dile que no pague otra vez y que le avisamos por aquí apenas se apruebe.';

    public function __construct(private readonly PackageCatalog $catalog, private readonly PackagePresenter $present, private readonly SellPackage $sell, private readonly ActionTools $actions) {}

    /** @return list<AiTool> vacío si el negocio no usa paquetes: el agente ve lo mismo de siempre */
    public function for(AgentRun $run): array
    {
        if (! PackageCatalog::used()) {
            return [];
        }
        $forSale = $this->catalog->offered($run->workspace, 'chat');

        return [$this->mine($run), ...($forSale !== [] ? [$this->forSale($run, $forSale), ...($this->canSend($run) ? [$this->send($run)] : [])] : [])];
    }

    private function mine(AgentRun $run): AiTool
    {
        return new AiTool(self::MINE, 'Los paquetes de sesiones de la persona de este chat (solo los suyos): cuántas trae (total), cuántas usó (used), cuántas le quedan (available), hasta cuándo sirven y para qué servicios.', self::schema([]),
            function (array $in) use ($run): array {
                $web = ! $run->knowsWho();
                $rows = $run->contact === null ? [] : array_slice(array_values(array_filter($this->present->forContact($run->workspace, $run->contact, withPending: true),
                    fn (array $p): bool => $p['status'] !== 'refunded' && ($p['status'] !== 'pending' || ($p['link']['status'] ?? null) === 'pending') && (! $web || self::boughtHere($run, $p['id'])))), 0, self::MAX_MINE);

                return ['packages' => array_map(self::owned(...), $rows)]
                    + ($rows !== [] ? ['note' => 'Son cifras del sistema: dilas tal cual, sin sumar ni restar. status: active (puede usarlo), waiting_payment (falta pagarlo; si trae payment_link, compártelo cuando lo pida), processing (el pago está en proceso: que no pague otra vez), used (ya usó todas) o expired (venció).'] : [])
                    + ($web ? ['personal_link_url' => BookingSettings::pageUrl($run->workspace, 'mi-enlace'), 'personal_link_note' => $rows === [] ? self::WHO : self::WEB_OTHERS] : ($rows === [] ? ['note' => 'Esta persona no tiene paquetes.'] : []));
            });
    }

    /**
     * @param  array<string, mixed>  $p  de `PackagePresenter::purchases`
     * @return array<string, mixed>
     */
    private static function owned(array $p): array
    {
        $services = ['services' => array_column($p['services'], 'name')];
        if ($p['status'] === 'pending') {
            $link = PaymentLink::findByPublicId((string) $p['link']['id']);
            $processing = $link?->processing_at !== null;
            // El que empezó alguien escribiendo sus datos en la página no se comparte: esa página diría cuándo lo paga.
            $share = ! $processing && PackagePurchase::query()->find($link?->package_purchase_id)?->typed() === false;

            return ['name' => $p['name'], 'status' => $processing ? 'processing' : 'waiting_payment', 'price' => $p['price'], 'currency' => $p['currency']] + $services + ($share ? ['payment_link' => $p['link']['url']] : []);
        }

        return ['name' => $p['name'], 'status' => $p['status'], 'total' => $p['total'], 'used' => $p['used'], 'available' => $p['available'], 'left' => $p['left_text'],
            'expires' => $p['expires_text'] ?? (string) __('No vence.')] + $services;
    }

    /** @param list<BookingPackage> $packages */
    private function forSale(AgentRun $run, array $packages): AiTool
    {
        return new AiTool(self::FOR_SALE, 'Los paquetes de sesiones que vende el negocio: qué traen, cuánto valen, cuánto sale cada sesión y cuándo ofrecerlos.', self::schema([]),
            fn (array $in): array => ['packages' => $rows = array_map(fn (array $p): array => array_filter([
                'plus_tax' => $p['plus_tax'] ?: null,
                'package_id' => $p['id'], 'name' => $p['name'], 'sessions' => $p['sessions'], 'services' => array_column($p['services'], 'name'),
                'price' => $p['price'], 'currency' => $p['currency'], 'price_per_session' => $p['per_session'], 'saves_per_session' => $p['savings'],
                'valid' => PackageTexts::valid($p['valid_days']), 'if_cancels' => PackageTexts::returns($p['return_hours']),
                'offer_when' => $p['offer_when'] !== null && trim($p['offer_when']) !== '' ? mb_substr(trim($p['offer_when']), 0, 300) : null,
            ], fn ($v) => $v !== null), array_slice($this->present->packages($run->workspace, $packages), 0, self::MAX_FOR_SALE)),
                'note' => 'Di los valores tal cual, sin calcular nada. '.($this->canSend($run) ? 'Si dice que quiere uno, usa '.self::SEND.'.' : self::TO_TEAM)] + PlusTax::note(array_filter(array_column($rows, 'plus_tax')) !== []));
    }

    private function send(AgentRun $run): AiTool
    {
        $mode = OwnThings::mode($run->settings, OwnThings::PACKAGE);

        return new AiTool(self::SEND,
            'Crea el enlace para que la persona pague un paquete y te lo devuelve para que lo compartas. Úsala solo cuando ya dijo que quiere ese paquete y sabe cuánto vale. El precio es el del paquete: no lo cambies ni ofrezcas otro. Nunca digas que ya pagó: el sistema le avisa cuando el pago entre.'.ChargeTools::asks($mode),
            self::schema(['package_id' => ['type' => 'string', 'description' => 'ID del paquete (de '.self::FOR_SALE.')']]),
            function (array $in) use ($run, $mode): array {
                $id = is_string($in['package_id'] ?? null) ? $in['package_id'] : '';
                $package = collect($this->catalog->offered($run->workspace, 'chat'))->first(fn (BookingPackage $p) => $p->publicId() === $id);
                if ($package === null) {
                    return ['ok' => false, 'note' => 'Ese paquete no se vende: usa un package_id de '.self::FOR_SALE.'.'];
                }
                $row = $this->present->package($run->workspace, $package);
                $about = ['name' => $row['name'], 'sessions' => $row['sessions'], 'price' => $row['price'], 'currency' => $row['currency']] + ($package->plus_tax ? ['plus_tax' => true] + PlusTax::note(true) : []);
                [$contact, $chat] = [$run->contact, $run->conversation];
                if (($asked = $this->ask($run, $package, $mode)) !== null) {
                    return $asked;
                }
                if ($run->isTest || $contact === null || $chat === null) {
                    return ['ok' => true] + $about + ['note' => 'Es una prueba: no se crea el enlace. En un chat real iría aquí; responde como si lo compartieras, sin inventar una dirección.'];
                }
                try {
                    // El mismo candado de los demás cobros de la IA: dos mensajes seguidos no crean dos ni se saltan el tope.
                    $link = AgentPaymentLink::locked($run->workspace->id, fn (): PaymentLink|string => $this->link($run, $package, $contact, $chat));
                } catch (LockTimeoutException) {
                    $link = 'Hay otro cobro en curso. Dile que lo intente de nuevo en un momento.';
                }
                if (is_string($link)) {
                    return ['ok' => false, 'note' => $link];
                }
                $run->charge = $link;
                $run->requiredLink = (string) $link->url;

                return ['ok' => true] + $about + ['url' => (string) $link->url, 'note' => 'Comparte url tal cual con el nombre del paquete y el precio.'];
            });
    }

    /** El enlace que ya tenía por ese paquete o uno nuevo; un texto si no se puede. */
    private function link(AgentRun $run, BookingPackage $package, Contact $contact, Conversation $chat): PaymentLink|string
    {
        $web = ! $run->knowsWho();
        $pending = PackagePurchase::query()->where('contact_id', $contact->id)->where('package_id', $package->id)->where('status', 'pending')->orderByDesc('id')->get();
        if ($web && ($mine = self::bornHere($package, $contact, $chat)) !== null) {
            return $mine->processing_at !== null ? self::PROCESSING : $mine;
        }
        // El que empezó alguien escribiendo sus datos en la página no se repite: sería otro cobro y cuenta para el tope.
        if (($web || $pending->every(fn (PackagePurchase $p): bool => $p->typed())) && AgentPaymentLink::limited($contact, $run->settings->chargeRules())) {
            return ChargeTools::LIMITED;
        }
        try {
            return $this->sell->link($run->workspace, $package, $contact, 'ai', $chat, reuse: ! $web)->link;
        } catch (PackageNotSellable $e) {
            return $e->reason === 'processing' ? self::PROCESSING : 'Ese paquete ya no se vende. Pasa el chat al equipo.';
        } catch (BookingBusy) {
            return 'Hay otra compra en curso. Dile que lo intente de nuevo en un momento.';
        } catch (PaymentLinkFailed $e) {
            report($e);

            return 'No se pudo crear el enlace. Dile a la persona que el equipo le ayuda con el pago y pasa el chat.';
        }
    }

    /** En el chat de la web pudo escribir los datos de otra persona: solo se repite el enlace que nació en este chat. */
    private static function bornHere(BookingPackage $package, Contact $contact, Conversation $chat): ?PaymentLink
    {
        return PackagePurchase::query()->where('contact_id', $contact->id)->where('package_id', $package->id)->where('status', 'pending')->orderByDesc('id')->get()
            ->map(fn (PackagePurchase $p) => PaymentLink::query()->find($p->payment_link_id))->first(fn (?PaymentLink $l) => $l !== null && $l->conversation_id === $chat->id
                && $l->isPending() && $l->url !== null && ($l->expires_at === null || $l->expires_at->gt(now()->addHour())) && (float) $l->amount === (float) $package->price);
    }

    /**
     * Si antes lo confirma el cliente o lo autoriza el equipo (0.90.0), lo que recibe la IA: que lo pidió. Null si se manda de una vez,
     * como siempre o porque la persona ya tiene ese mismo enlace y solo hay que repetírselo.
     *
     * @return array<string, mixed>|null
     */
    private function ask(AgentRun $run, BookingPackage $package, string $mode): ?array
    {
        if ($mode === 'alone') {
            return null;
        }
        if (! $run->isTest && $run->contact !== null && $run->conversation !== null) {
            if ((! $run->knowsWho() ? self::bornHere($package, $run->contact, $run->conversation) : SellPackage::reusable($package, $run->contact)) !== null) {
                return null;
            }
            // Los topes son de lo que la IA cobra sin que una persona lo autorice.
            if ($mode === 'customer' && AgentPaymentLink::limited($run->contact, $run->settings->chargeRules())) {
                return ['ok' => false, 'note' => ChargeTools::LIMITED];
            }
        }

        return $this->actions->own($run, OwnThings::action(OwnThings::PACKAGE, $mode), PackageLinkRunner::data($package, PackagePrices::currency($run->workspace)));
    }

    /** ¿La IA puede mandar el enlace? Lo prendió el negocio en los cobros del agente y atiende sola. */
    private function canSend(AgentRun $run): bool
    {
        return $run->organizing && $run->settings->chargeRules()['enabled'];
    }

    /** ¿Lo compró en este mismo chat? Es lo único que prueba, en el chat de la web, que es suyo. */
    private static function boughtHere(AgentRun $run, string $publicId): bool
    {
        $id = PrefixedId::decode(PackagePurchase::ID_PREFIX, $publicId);

        return $run->conversation !== null && $id !== null && PaymentLink::query()->where('package_purchase_id', $id)->where('conversation_id', $run->conversation->id)->exists();
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function schema(array $properties): array
    {
        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }
}
