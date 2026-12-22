<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Actions;

use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Onsite\Jobs\SendWidgetCoupon;
use App\Domain\Onsite\Support\WidgetCoupons;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Doble opt-in (M12): el clic en el enlace del correo convierte el consentimiento
 * `pending_double_optin` en `granted` con RecordConsent (queda la prueba, con el
 * origen y la versión del texto que la persona aceptó en el widget, y sale
 * consent.granted, que arranca la bienvenida). Debe correr dentro del contexto del
 * espacio de trabajo.
 */
final class ConfirmDoubleOptIn
{
    public const CONFIRMED = 'confirmed';

    public const ALREADY = 'already';

    public const INVALID = 'invalid';

    /** El enlace es válido y el correo espera la confirmación: la página pide el clic en el botón (0.67.0, B11). */
    public const PENDING = 'pending';

    public function __construct(private readonly RecordConsent $consents) {}

    /**
     * Lo que muestra el enlace sin cambiar nada (0.67.0, B11): los escáneres de enlaces de los correos corporativos abren
     * el GET solos, así que el consentimiento solo cambia con el botón (`handle`, por POST).
     */
    public function state(string $contactId): string
    {
        $consent = self::consent($contactId);

        return match ($consent?->getAttribute('status')) {
            'granted' => self::ALREADY,
            'pending_double_optin' => self::PENDING,
            default => self::INVALID,
        };
    }

    /** @param  array<string, mixed>  $evidence */
    public function handle(Workspace $workspace, string $contactId, array $evidence = []): string
    {
        $consent = self::consent($contactId);
        if ($consent === null) {
            return self::INVALID;
        }
        if ($consent->getAttribute('status') === 'granted') {
            return self::ALREADY;
        }
        if ($consent->getAttribute('status') !== 'pending_double_optin') {
            return self::INVALID;
        }
        $this->consents->handle(
            $workspace, (string) $consent->getAttribute('contact_id'), 'email', 'marketing', 'granted',
            (string) ($consent->getAttribute('source') ?: 'widget'), $consent->getAttribute('legal_text_version'),
            CarbonImmutable::now(), $evidence + ['double_opt_in' => true], authoritative: true,
        );
        // Recién ahora se le puede escribir: el cupón que vio en el formulario le llega al correo (0.78.0).
        $widget = WidgetCoupons::widgetOf(['source' => $consent->getAttribute('source')]);
        if ($widget !== null) {
            SendWidgetCoupon::dispatch($workspace->id, $widget->id, (string) $consent->getAttribute('contact_id'), ['email']);
        }

        return self::CONFIRMED;
    }

    /** El consentimiento de correo del contacto; si el perfil se fusionó después de la captura, vive en el perfil final. */
    private static function consent(string $contactId): ?ContactConsent
    {
        $contact = self::canonical($contactId);
        if ($contact === null) {
            return null;
        }

        return ContactConsent::query()->whereIn('contact_id', [$contactId, $contact->id])
            ->where('channel', 'email')->where('purpose', 'marketing')->orderByRaw('contact_id = ? DESC', [$contact->id])->first();
    }

    /** El contacto, o el perfil en el que se fusionó. */
    public static function canonical(?string $id): ?Contact
    {
        $contact = $id !== null ? Contact::query()->whereKey($id)->first() : null;
        for ($i = 0; $contact !== null && is_string($contact->getAttribute('merged_into_id')) && $i < 10; $i++) {
            $contact = Contact::query()->whereKey((string) $contact->getAttribute('merged_into_id'))->first();
        }

        return $contact;
    }
}
