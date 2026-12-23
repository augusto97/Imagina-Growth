<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Support\CalendarChannel;
use App\Domain\Campaigns\Support\CalendarWhatsApp;
use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * «Preparar el de Navidad» en el calendario comercial (0.85.0, M22): instala en Plantillas el WhatsApp que nombra la fecha y lo manda a
 * revisión de Meta por el número oficial. **Siempre lo pide una persona**, nunca se manda solo. Idempotente: si Meta ya lo tiene (en
 * revisión, aprobado, rechazado o pausado) no manda otro; lo rechazado se corrige en la plantilla. La revisión es una sola y sirve todos los
 * años y para todas las fechas que comparten la plantilla (la prima de junio y la de diciembre).
 *
 * Va el texto de la biblioteca para ese negocio o, si alguien ya lo cambió en Plantillas, el suyo.
 */
final class PrepareCalendarWhatsApp
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly InstallLibraryTemplate $install,
        private readonly SubmitWhatsAppTemplate $submit,
    ) {}

    /** @return array{whatsapp: array<string, mixed>|null, sent: bool} en qué quedó el de la fecha y si se mandó ahora */
    public function handle(Workspace $workspace, string $moment, ?string $userId, ?CarbonImmutable $today = null): array
    {
        return $this->current->run($workspace, fn (): array => $this->inWorkspace($workspace, $moment, $userId, $today));
    }

    /** @return array{whatsapp: array<string, mixed>|null, sent: bool} */
    private function inWorkspace(Workspace $workspace, string $moment, ?string $userId, ?CarbonImmutable $today): array
    {
        $today ??= CarbonImmutable::now((string) ($workspace->timezone ?: 'America/Bogota'))->startOfDay();
        $profile = VerticalCatalog::forWorkspace($workspace);
        $found = CommercialCalendar::next($moment, (string) $workspace->country, $profile['business_type'], $profile['vertical'], $today);
        if ($found === null) {
            throw ValidationException::withMessages(['moment' => __('Ese momento del calendario no aplica a tu negocio o ya pasó.')]);
        }
        $key = $found['campaign']['whatsapp'];
        if (! is_string($key)) {
            throw ValidationException::withMessages(['moment' => __('Esa fecha no tiene un WhatsApp propio: su campaña sale con el mensaje de siempre.')]);
        }
        $sending = CalendarChannel::for((string) $workspace->id);
        $account = $sending['whatsapp']?->account;
        if ($account === null) {
            throw ValidationException::withMessages(['whatsapp' => $sending['notice'] === 'official_incomplete'
                ? __('El número de WhatsApp oficial no tiene completa la conexión con Meta: vuelve a conectarlo en Conexiones para prepararlo.')
                : __('Para prepararlo conecta un número oficial de WhatsApp en Conexiones.')]);
        }
        $lock = Cache::lock('igr:calendar-whatsapp:'.$workspace->id.':'.$key, 60);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['whatsapp' => __('Ya lo estamos enviando a Meta: espera unos segundos.')]);
        }
        try {
            // Con el turno, otra vez: la segunda petición encuentra lo que mandó la primera.
            $state = CalendarChannel::for((string) $workspace->id)['whatsapp']?->state($key);
            $sent = $state !== null && $state['status'] === CalendarWhatsApp::MISSING && $this->send($workspace, $key, $state['template'], $account, $profile, $userId);

            return ['whatsapp' => CalendarChannel::for((string) $workspace->id)['whatsapp']?->present($key, $workspace, $profile), 'sent' => $sent];
        } finally {
            $lock->release();
        }
    }

    /**
     * ¿La mandó? (no, si Meta ya tenía una con ese nombre: queda enlazada con la suya).
     *
     * @param  array{business_type: string, vertical: string|null, ...}  $profile
     */
    private function send(Workspace $workspace, string $key, ?Template $template, ChannelAccount $account, array $profile, ?string $userId): bool
    {
        $untouched = $template === null || ($template->wa_template_id === null && $template->wa_compose === null && $template->body_text === CalendarWhatsApp::proposed($key, $workspace, $profile));
        if ($untouched) {
            $result = $this->install->handle($workspace, $key, null, $userId, account: $account->publicId())['whatsapp'] ?? ['status' => 'failed'];
        } else {
            // Con el texto del negocio, o enlazada a la de un número que ya no está: se manda como nueva. Si Meta no la acepta, la
            // plantilla queda como estaba (el enlace viejo solo se quita aquí, sin guardarlo).
            $template->wa_template_id = null;
            $result = $this->submit->handle($workspace, $template, $account->publicId());
        }
        if (in_array($result['status'], ['failed', 'not_connected'], true)) {
            throw ValidationException::withMessages(['whatsapp' => $result['message'] ?? __('No pudimos enviarlo a Meta. Inténtalo de nuevo.')]);
        }

        return $result['status'] === 'submitted';
    }
}
