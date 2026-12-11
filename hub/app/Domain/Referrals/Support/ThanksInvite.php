<?php

declare(strict_types=1);

namespace App\Domain\Referrals\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Models\Site;

/**
 * Invitar a referir en la página de gracias (0.34.0, revisión de módulos W7): después de comprar y después de dejar una
 * reseña, la persona ve el regalo para su amigo y «Comparte por WhatsApp» con su enlace. Solo con el programa activo
 * y la regla `invite_on_thanks` encendida (de fábrica). Debe correr dentro del contexto del espacio de trabajo.
 *
 * - `widget()`: lo que va en `referral` de `widgets.json` en la página de gracias, igual para todos (las dos
 *   recompensas, sin código ni enlace): así el navegador sabe que debe pedir el enlace del pedido.
 * - `forOrder()`: el código y el enlace del comprador del pedido (`GET /p/{clave}/referral/order`); `PENDING` si el
 *   pedido o su contacto aún no llegan al hub (el outbox del sitio envía cada minuto).
 * - `forContact()`: lo mismo para quien acaba de dejar su reseña.
 */
final class ThanksInvite
{
    public const PENDING = 'pending';

    public function __construct(private readonly Programs $programs, private readonly ReferralMeSection $section) {}

    /** @return array{friend_reward: string, referrer_reward: string}|null */
    public function widget(): ?array
    {
        $settings = $this->settings();

        return $settings === null ? null : ['friend_reward' => $settings->friendRewardLabel(), 'referrer_reward' => $settings->referrerRewardLabel()];
    }

    /** @return array{code: string, link: string, share_text: string, friend_reward: string, referrer_reward: string}|self::PENDING|null */
    public function forOrder(Site $site, string $externalOrderId): array|string|null
    {
        if ($this->settings() === null) {
            return null;
        }
        $contact = $this->orderContact($site, $externalOrderId);

        return $contact === null ? self::PENDING : $this->section->forContact($site, $contact);
    }

    /** El comprador del pedido (el contacto vigente si se fusionó), o null si aún no llega al hub. */
    public function orderContact(Site $site, string $externalOrderId): ?Contact
    {
        $contactId = Order::query()->where('site_id', $site->id)->where('external_id', $externalOrderId)->value('contact_id');

        return is_string($contactId) ? self::latest(Contact::query()->find($contactId)) : null;
    }

    /** @return array{code: string, link: string, share_text: string, friend_reward: string, referrer_reward: string}|null */
    public function forContact(Site $site, ?Contact $contact): ?array
    {
        $contact = self::latest($contact);

        return $this->settings() === null || $contact === null ? null : $this->section->forContact($site, $contact);
    }

    private function settings(): ?ProgramSettings
    {
        $settings = $this->programs->active();

        return $settings !== null && $settings->inviteOnThanks() ? $settings : null;
    }

    /** El contacto vigente si se fusionó con otro (como `SiteCustomer`). */
    public static function latest(?Contact $contact): ?Contact
    {
        for ($i = 0; $contact !== null && $contact->getAttribute('merged_into_id') !== null && $i < 5; $i++) {
            $contact = Contact::query()->find((string) $contact->getAttribute('merged_into_id'));
        }

        return $contact;
    }
}
