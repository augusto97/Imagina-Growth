<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Coexistence\BusinessAppContacts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/**
 * La persona detuvo o reanudó el marketing de esta empresa desde WhatsApp (0.45.0, cumplimiento.md §5.1). Meta lo
 * avisa con el campo `user_preferences` del webhook (`value = stop|resume`) y, si de todos modos se le manda una
 * promoción, con el error 131050 en el estado del mensaje.
 *
 * - **Detener** revoca el consentimiento de marketing de WhatsApp (fuente `whatsapp_stop`) con la hora de Meta. No es
 *   «autoritativa» a propósito: un permiso que la persona dio después (en el sitio, en el chat) gana, y un «detener»
 *   viejo que llega tarde no pisa un «reanudar» más nuevo. El error 131050 sí lo es (Meta lo dice al rechazar el envío).
 *   Los avisos transaccionales y de servicio siguen.
 * - **Reanudar** solo devuelve el permiso que había: si lo último del consentimiento es un «detener» de Meta y antes
 *   hubo un permiso (con su versión del texto legal). Nunca crea un permiso que no existía ni deshace una baja que la
 *   persona le dio al negocio (enlace, palabra «BAJA», el equipo): para eso tiene que volver a darlo.
 *
 * Solo para números oficiales (`meta_cloud`); la persona se busca por su número o por su BSUID (`wa_bsuid`).
 */
final class MetaMarketingPreference
{
    public const SOURCE_STOP = 'whatsapp_stop';

    public const SOURCE_RESUME = 'whatsapp_resume';

    public const ERROR_CODE = '131050';

    public function __construct(
        private readonly RecordConsent $consents,
        private readonly CurrentWorkspace $current,
        private readonly BusinessAppContacts $contacts,
    ) {}

    /** @param  'stop'|'resume'  $value */
    public function apply(ChannelAccount $account, ?string $phone, ?string $userId, string $value, ?int $timestamp): bool
    {
        if ($account->provider !== 'meta_cloud') {
            return false;
        }
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return false;
        }
        $at = $timestamp !== null && $timestamp > 0 ? CarbonImmutable::createFromTimestamp($timestamp) : CarbonImmutable::now();
        // Una hora en el futuro (reloj raro) no puede ganarle a lo que pase después.
        if ($at->isFuture()) {
            $at = CarbonImmutable::now();
        }

        return $this->current->run($workspace, function () use ($workspace, $account, $phone, $userId, $value, $at): bool {
            $digits = $phone !== null ? preg_replace('/\D/', '', $phone) : null;
            $contact = $this->contacts->find($workspace, $digits !== '' ? $digits : null, $userId);
            if ($contact === null) {
                return false;
            }

            return $value === 'stop' ? $this->stop($workspace, $contact, $account, $at, 'user_preferences') : $this->resume($workspace, $contact, $account, $at);
        });
    }

    /**
     * Revoca el marketing de WhatsApp de la persona (dentro del espacio de trabajo activo). `authoritative` para el error
     * 131050: es lo que Meta dice ahora mismo al rechazar un envío, y gana aunque el último permiso tenga una hora rara.
     */
    public function stop(Workspace $workspace, Contact $contact, ?ChannelAccount $account, CarbonImmutable $at, string $via, bool $authoritative = false): bool
    {
        return $this->consents->handle($workspace, $contact->id, 'whatsapp', 'marketing', 'revoked', self::SOURCE_STOP, null, $at,
            array_filter(['via' => $via, 'provider' => 'meta_cloud', 'account' => $account?->publicId()]), $authoritative);
    }

    private function resume(Workspace $workspace, Contact $contact, ChannelAccount $account, CarbonImmutable $at): bool
    {
        $current = ContactConsent::query()->where('contact_id', $contact->id)->where('channel', 'whatsapp')->where('purpose', 'marketing')->first();
        if ($current === null || $current->status !== 'revoked' || $current->source !== self::SOURCE_STOP || $current->granted_at === null) {
            return false;
        }

        return $this->consents->handle($workspace, $contact->id, 'whatsapp', 'marketing', 'granted', self::SOURCE_RESUME, $current->legal_text_version, $at,
            ['via' => 'user_preferences', 'provider' => 'meta_cloud', 'account' => $account->publicId(), 'restores' => $current->granted_at->toIso8601String()]);
    }
}
