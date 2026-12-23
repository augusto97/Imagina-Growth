<?php

declare(strict_types=1);

namespace App\Domain\Recommendations\Watches;

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Data\CaptureResult;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Push\Models\ShopperPushSubscription;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Recommendations\Models\CommerceSettings;
use App\Domain\Recommendations\Models\ProductWatch;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Avísame cuando vuelva» y «avísame si baja de precio» (modulos.md M16,
 * api-connector.md §8.3 `POST /watch`).
 *
 * El aviso es un mensaje comercial (cumplimiento.md §4.1: la persona lo pidió,
 * pero se trata como marketing por prudencia), así que hace falta el
 * consentimiento del canal: la casilla marcada ahora o uno que ya tenía. El canal
 * se elige en este orden: WhatsApp, correo, SMS, entre los que tienen dirección y
 * consentimiento y el comercio tiene activos.
 *
 * Por el navegador (0.57.0): con `push_token` (el `token` de `POST /push/subscribe`) válido y del mismo sitio, la
 * vigilancia queda en `push` con esa suscripción; `CaptureContact` solo se llama si además dejó correo o teléfono, y el
 * contacto es ese, el de la suscripción o ninguno.
 */
final class SubscribeToProduct
{
    public function __construct(private readonly CaptureContact $capture, private readonly HubEvents $events) {}

    /**
     * @param  array{product_id: string, kind: string, email?: string|null, phone?: string|null, consents?: array<string, bool>, anonymous_id?: string|null, page_url?: string|null, first_name?: string|null, push_token?: string|null}  $input
     * @return array{watch: ProductWatch|null, created: bool, available: bool}
     */
    public function handle(Workspace $workspace, Site $site, array $input, ?string $ip, ?string $userAgent): array
    {
        $settings = CommerceSettings::current()->watchSettings();
        if (! $settings['enabled']) {
            throw ValidationException::withMessages(['product_id' => __('Los avisos de producto no están activos en esta tienda.')]);
        }
        $push = null;
        if (($input['push_token'] ?? null) !== null) {
            $push = ShopperPush::fromToken($site, $input['push_token']);
            if ($push === null || ! in_array('push', $settings['channels'], true) || ! ShopperPush::enabledFor($site, $workspace)) {
                throw ValidationException::withMessages(['push_token' => __('No pudimos activar los avisos en este navegador. Vuelve a intentarlo.')]);
            }
        }
        $kind = $input['kind'];
        $product = DB::table('products')->where('workspace_id', $workspace->id)->where('site_id', $site->id)
            ->where('external_id', $input['product_id'])->whereNull('deleted_at')->first(['external_id', 'price', 'stock_status', 'status']);
        if ($product === null || $product->status !== 'publish') {
            throw ValidationException::withMessages(['product_id' => __('Ese producto no existe en la tienda.')]);
        }
        if ($kind === 'back_in_stock' && in_array($product->stock_status, ['instock', 'onbackorder'], true)) {
            return ['watch' => null, 'created' => false, 'available' => true];
        }

        if ($push !== null) {
            return $this->byPush($workspace, $site, $push, $product, $kind, $input, $ip, $userAgent);
        }

        $consents = [];
        foreach ((array) ($input['consents'] ?? []) as $channel => $checked) {
            if (in_array($channel, ['email', 'whatsapp', 'sms'], true)) {
                $consents[$channel] = $checked === true;
            }
        }
        // Antes de guardar a nadie (0.84.0): sin un medio con su casilla marcada, o aceptado de antes, no hay cómo avisar.
        if (! $this->reachable($workspace, $settings['channels'], $input, $consents)) {
            throw $this->noConsent();
        }
        $result = $this->captureContact($workspace, $site, $product, $input, $consents, $ip, $userAgent);
        $contact = $result->contact;

        $channel = null;
        foreach (['whatsapp', 'email', 'sms'] as $candidate) {
            if (! in_array($candidate, $settings['channels'], true)) {
                continue;
            }
            $hasAddress = $candidate === 'email' ? $contact->email !== null : $contact->phone !== null;
            $given = $candidate === 'email' ? ($input['email'] ?? null) !== null : ($input['phone'] ?? null) !== null;
            if (! $hasAddress || ! $given) {
                continue; // se avisa por la dirección que dejó en este formulario
            }
            $granted = in_array($candidate, $result->granted, true) || ContactConsent::query()->where('contact_id', $contact->id)
                ->where('channel', $candidate)->where('purpose', 'marketing')->where('status', 'granted')->exists();
            if ($granted) {
                $channel = $candidate;
                break;
            }
        }
        if ($channel === null) {
            throw $this->noConsent();
        }

        $existing = ProductWatch::query()->where('site_id', $site->id)->where('contact_id', $contact->id)
            ->where('external_product_id', (string) $product->external_id)->where('kind', $kind)->where('status', ProductWatch::ACTIVE)->first();
        if ($existing !== null) {
            if ($existing->channel !== $channel) {
                $existing->forceFill(['channel' => $channel])->save();
            }

            return ['watch' => $existing, 'created' => false, 'available' => false];
        }

        $price = number_format((float) $product->price, 2, '.', '');
        $watch = ProductWatch::query()->create([
            'workspace_id' => $workspace->id,
            'site_id' => $site->id,
            'contact_id' => $contact->id,
            'external_product_id' => (string) $product->external_id,
            'kind' => $kind,
            'threshold' => $kind === 'price_drop' ? $price : null,
            'price_at_subscribe' => $price,
            'channel' => $channel,
        ]);
        $this->events->emit($workspace, 'product_watch.created', array_filter([
            'watch_id' => $watch->publicId(),
            'product_id' => (string) $product->external_id,
            'kind' => $kind,
            'price' => $price,
            'threshold' => $kind === 'price_drop' ? $price : null,
        ], fn ($v) => $v !== null), $contact->id, $site, null, null, $input['anonymous_id'] ?? null);

        return ['watch' => $watch, 'created' => true, 'available' => false];
    }

    private function noConsent(): ValidationException
    {
        return ValidationException::withMessages(['consents' => __('Marca la casilla para que podamos avisarte por ese medio.')]);
    }

    /**
     * @param  list<string>  $channels
     * @param  array{email?: string|null, phone?: string|null}  $input
     * @param  array<string, bool>  $consents
     */
    private function reachable(Workspace $workspace, array $channels, array $input, array $consents): bool
    {
        $phone = ($input['phone'] ?? null) !== null ? Phone::toE164($input['phone'], $workspace->setting('default_phone_country', $workspace->country)) : null;
        $given = array_filter(['email' => $input['email'] ?? null, 'whatsapp' => $phone, 'sms' => $phone], fn (?string $v, string $c): bool => $v !== null && in_array($c, $channels, true), ARRAY_FILTER_USE_BOTH);
        if (array_intersect_key(array_filter($consents), $given) !== []) {
            return true;
        }
        $accepted = fn (string $column, string $bidx, array $by): bool => $by !== [] && ContactConsent::query()->whereIn('channel', $by)->where('purpose', 'marketing')->where('status', 'granted')
            ->whereIn('contact_id', Contact::query()->select('id')->where($column, $bidx)->whereNull('merged_into_id'))->exists();

        return (isset($given['email']) && $accepted('email_bidx', BlindIndex::email($workspace->id, $given['email']), ['email']))
            || ($phone !== null && $accepted('phone_bidx', BlindIndex::phone($workspace->id, $phone), array_values(array_intersect(['whatsapp', 'sms'], array_keys($given)))));
    }

    /**
     * @param  array{product_id: string, kind: string, email?: string|null, phone?: string|null, consents?: array<string, bool>, anonymous_id?: string|null, page_url?: string|null, first_name?: string|null, push_token?: string|null}  $input
     * @return array{watch: ProductWatch|null, created: bool, available: bool}
     */
    private function byPush(Workspace $workspace, Site $site, ShopperPushSubscription $push, \stdClass $product, string $kind, array $input, ?string $ip, ?string $userAgent): array
    {
        $contactId = null;
        if (($input['email'] ?? null) !== null || ($input['phone'] ?? null) !== null) {
            $consents = [];
            foreach ((array) ($input['consents'] ?? []) as $channel => $checked) {
                if (in_array($channel, ['email', 'whatsapp', 'sms'], true)) {
                    $consents[$channel] = $checked === true;
                }
            }
            $contactId = $this->captureContact($workspace, $site, $product, $input, $consents, $ip, $userAgent)->contact->id;
        }
        if ($contactId === null && $push->contact_id !== null) {
            $owner = Contact::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereKey($push->contact_id)->whereNull('merged_into_id')->first(['id']);
            $contactId = $owner?->id;
        }

        $existing = ProductWatch::query()->where('site_id', $site->id)->where('push_subscription_id', $push->id)
            ->where('external_product_id', (string) $product->external_id)->where('kind', $kind)->where('status', ProductWatch::ACTIVE)->first();
        if ($existing !== null) {
            if ($existing->contact_id === null && $contactId !== null) {
                $existing->forceFill(['contact_id' => $contactId])->save();
            }

            return ['watch' => $existing, 'created' => false, 'available' => false];
        }

        $price = number_format((float) $product->price, 2, '.', '');
        $watch = ProductWatch::query()->create([
            'workspace_id' => $workspace->id,
            'site_id' => $site->id,
            'contact_id' => $contactId,
            'push_subscription_id' => $push->id,
            'external_product_id' => (string) $product->external_id,
            'kind' => $kind,
            'threshold' => $kind === 'price_drop' ? $price : null,
            'price_at_subscribe' => $price,
            'channel' => 'push',
        ]);
        $this->events->emit($workspace, 'product_watch.created', array_filter([
            'watch_id' => $watch->publicId(),
            'product_id' => (string) $product->external_id,
            'kind' => $kind,
            'price' => $price,
            'threshold' => $kind === 'price_drop' ? $price : null,
        ], fn ($v) => $v !== null), $contactId, $site, null, null, $input['anonymous_id'] ?? $push->anonymous_id);

        return ['watch' => $watch, 'created' => true, 'available' => false];
    }

    /**
     * @param  array{product_id: string, kind: string, email?: string|null, phone?: string|null, consents?: array<string, bool>, anonymous_id?: string|null, page_url?: string|null, first_name?: string|null, push_token?: string|null}  $input
     * @param  array<string, bool>  $consents
     */
    private function captureContact(Workspace $workspace, Site $site, \stdClass $product, array $input, array $consents, ?string $ip, ?string $userAgent): CaptureResult
    {
        return $this->capture->handle($workspace, $site, new CaptureInput(
            source: 'watch:'.mb_substr((string) $product->external_id, 0, 40),
            email: $input['email'] ?? null,
            phone: $input['phone'] ?? null,
            firstName: $input['first_name'] ?? null,
            anonymousId: $input['anonymous_id'] ?? null,
            consents: $consents,
            pageUrl: $input['page_url'] ?? null,
            ip: $ip,
            userAgent: $userAgent,
        ));
    }
}
