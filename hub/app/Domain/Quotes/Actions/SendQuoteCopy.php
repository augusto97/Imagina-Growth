<?php

declare(strict_types=1);

namespace App\Domain\Quotes\Actions;

use App\Domain\Billing\Support\PlatformSending;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Quotes\Models\Quote;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Quotes\Support\QuoteCapture;
use App\Domain\Quotes\Support\QuotePage;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * La copia de la cotización que la persona pidió en la página o en el sitio (0.78.0): el precio y su enlace, al
 * WhatsApp o al correo que acaba de escribir. Es la respuesta a lo que pidió (transaccional, docs/cumplimiento.md §4.1):
 * no espera la ventana legal ni cuenta como publicidad, pero sí respeta la supresión.
 *
 * Por WhatsApp oficial sale solo con la plantilla aprobada que eligió el cotizador; con un WhatsApp no oficial, como
 * texto. Si no, por correo. El formulario es público, así que hay tres topes: por persona, por conexión (para que nadie
 * lo use para escribirles a números ajenos) y por negocio. Pasado un tope, la persona ve su precio y no se le promete copia.
 */
final class SendQuoteCopy
{
    private const PER_DAY = 3;

    /** Copias al día desde una misma conexión, y a la hora en todo el negocio. */
    private const PER_IP_DAY = 6;

    private const PER_WORKSPACE_HOUR = 60;

    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly Branding $branding) {}

    /**
     * @param  array{lines: list<array{label: string, amount: string}>, ...}  $estimate
     * @param  string|null  $phone  el que escribió en este formulario
     * @param  string|null  $email  el que escribió en este formulario
     * @param  string|null  $ip  solo para el tope: se guarda como huella, nunca completa
     */
    public function handle(Workspace $workspace, QuoteCalculator $calculator, Quote $quote, array $estimate, Contact $contact, ?string $phone, ?string $email, ?string $ip = null): void
    {
        $caps = [
            [RedisKey::for($workspace->id, 'quote-copy:'.$contact->id), self::PER_DAY, 86400],
            [RedisKey::for($workspace->id, 'quote-copy:all'), self::PER_WORKSPACE_HOUR, 3600],
        ];
        if ($ip !== null && $ip !== '') {
            $caps[] = [RedisKey::for($workspace->id, 'quote-copy:ip:'.hash_hmac('sha256', $ip, (string) config('app.key'))), self::PER_IP_DAY, 86400];
        }
        foreach ($caps as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return;
            }
        }
        try {
            // Solo a lo que escribió ahora: si el contacto ya tenía otro número u otro correo, no se usa.
            $country = $workspace->setting('default_phone_country', $workspace->country);
            $toPhone = $phone !== null && $contact->phone !== null && Phone::toE164($phone, is_string($country) && $country !== '' ? $country : 'CO') === $contact->phone;
            $toEmail = $email !== null && $contact->email !== null && mb_strtolower(trim($email)) === mb_strtolower($contact->email);
            $sent = ($toPhone && $this->whatsapp($workspace, $calculator, $quote, $estimate, $contact)?->sent() === true)
                || ($toEmail && $this->email($workspace, $calculator, $quote, $estimate, $contact)->sent());
            if ($sent) {
                foreach ($caps as [$key, , $seconds]) {
                    RateLimiter::hit($key, $seconds);
                }
            }
        } catch (Throwable $e) {
            report($e); // La cotización ya quedó y la persona ve su precio: una copia que falla no la deshace.
        }
    }

    /**
     * Por dónde puede salir la copia con lo que hay conectado y lo que pide el cotizador: sin ninguno, la página no
     * promete enviarla.
     *
     * @return list<'whatsapp'|'email'>
     */
    public static function channels(Workspace $workspace, QuoteCalculator $calculator): array
    {
        $capture = QuoteCapture::for($calculator->capture);
        $account = in_array('phone', $capture['fields'], true) ? ChannelAccount::defaultFor(Channel::WhatsApp) : null;
        $out = [];
        if ($account !== null && ($account->isUnofficial() || $capture['whatsapp_template'] !== null)) {
            $out[] = 'whatsapp';
        }
        if (in_array('email', $capture['fields'], true) && self::emailWorks($workspace)) {
            $out[] = 'email';
        }

        return $out;
    }

    public static function emailWorks(Workspace $workspace): bool
    {
        return ChannelAccount::defaultFor(Channel::Email) !== null || (PlatformMail::available() && PlatformSending::emailAllowed($workspace));
    }

    /** El título del formulario: el del negocio o uno que solo ofrece enviarla si se puede. */
    public static function title(Workspace $workspace, QuoteCalculator $calculator): string
    {
        return QuoteCapture::for($calculator->capture)['title']
            ?? (self::channels($workspace, $calculator) !== [] ? __('¿A dónde te enviamos tu cotización?') : __('Déjanos tus datos y mira tu precio'));
    }

    /** El texto debajo del precio, con por dónde salió la copia si de verdad salió. */
    public static function message(QuoteCalculator $calculator, Quote $quote): string
    {
        $text = QuoteCapture::for($calculator->capture)['success'] ?? __('Es un valor estimado. Te contactaremos para confirmar el precio final.');
        $sent = Message::query()->whereIn('idempotency_key', [self::key($quote, 'wa'), self::key($quote, 'email')])
            ->whereNotIn('status', ['failed', 'bounced', 'denied', 'skipped'])->first(['channel']);

        return match ($sent?->channel) {
            Channel::WhatsApp => $text.' '.__('Te enviamos una copia por WhatsApp.'),
            Channel::Email => $text.' '.__('Te enviamos una copia a tu correo.'),
            default => $text,
        };
    }

    private static function key(Quote $quote, string $channel): string
    {
        return 'quote:'.$quote->id.':copy:'.$channel;
    }

    /** @param  array{lines: list<array{label: string, amount: string}>, ...}  $estimate */
    private function whatsapp(Workspace $workspace, QuoteCalculator $calculator, Quote $quote, array $estimate, Contact $contact): ?DispatchResult
    {
        $account = ChannelAccount::defaultFor(Channel::WhatsApp);
        if ($account === null) {
            return null;
        }
        $vars = QuotePage::vars($workspace, $calculator, $quote);
        if ($account->isUnofficial()) {
            return $this->dispatcher->dispatch(new OutboundMessage(
                workspaceId: $workspace->id, contactId: $contact->id, channel: Channel::WhatsApp, kind: MessageKind::Transactional,
                sourceType: 'system', sourceId: $quote->publicId(), context: ['cotizacion' => $vars, 'text' => self::text($workspace, $quote, $estimate, $contact, $vars)],
                idempotencyKey: self::key($quote, 'wa'), channelAccountId: $account->id,
            ));
        }
        $chosen = QuoteCapture::for($calculator->capture)['whatsapp_template'];
        $template = $chosen !== null ? Template::findByPublicId($chosen) : null;

        return $template === null ? null : $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $contact->id, channel: Channel::WhatsApp, kind: MessageKind::Utility,
            sourceType: 'system', sourceId: $quote->publicId(), templateId: $template->id, context: ['cotizacion' => $vars], idempotencyKey: self::key($quote, 'wa'),
        ));
    }

    /** @param  array{lines: list<array{label: string, amount: string}>, ...}  $estimate */
    private function email(Workspace $workspace, QuoteCalculator $calculator, Quote $quote, array $estimate, Contact $contact): DispatchResult
    {
        $vars = QuotePage::vars($workspace, $calculator, $quote);
        $brand = $this->branding->for($workspace);
        $includes = self::includes($estimate);
        $note = __('Es un valor estimado: te confirmamos el precio final.');
        $html = '<div style="font-family:Inter,Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#111827">'
            .'<p style="font-size:13px;color:#6B7280;margin:0 0 16px">'.e(self::business($workspace)).'</p>'
            .'<h1 style="font-size:20px;margin:0 0 8px">'.e(__('Tu cotización')).'</h1>'
            .'<p style="font-size:15px;margin:0 0 4px">'.e($vars['servicio']).'</p>'
            .'<p style="font-size:24px;font-weight:700;margin:0 0 12px">'.e($vars['rango']).'</p>'
            .($includes !== '' ? '<p style="font-size:14px;margin:0 0 12px">'.e(__('Incluye: :items.', ['items' => $includes])).'</p>' : '')
            .'<p style="font-size:14px;color:#6B7280;margin:0 0 20px">'.e($note).'</p>'
            .'<p style="margin:24px 0"><a href="'.e($vars['enlace']).'" style="background:'.e($brand->primaryColor).';color:#fff;padding:12px 20px;border-radius:8px;text-decoration:none;font-weight:600">'.e(__('Ver mi cotización')).'</a></p>'
            .'</div>';

        return $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $contact->id, channel: Channel::Email, kind: MessageKind::Transactional, sourceType: 'system',
            sourceId: $quote->publicId(), context: ['cotizacion' => $vars, 'subject' => __('Tu cotización: :servicio', ['servicio' => $vars['servicio']]),
                'text' => self::text($workspace, $quote, $estimate, $contact, $vars), 'html' => $html],
            idempotencyKey: self::key($quote, 'email'),
        ));
    }

    /**
     * @param  array{lines: list<array{label: string, amount: string}>, ...}  $estimate
     * @param  array<string, string>  $vars
     */
    private static function text(Workspace $workspace, Quote $quote, array $estimate, Contact $contact, array $vars): string
    {
        $name = trim((string) $contact->first_name);
        $includes = self::includes($estimate);

        return implode("\n\n", array_filter([
            ($name !== '' ? __('¡Hola, :name!', ['name' => $name]) : __('¡Hola!')).' '.__('Esta es tu cotización de :servicio con :business: :rango.',
                ['servicio' => $vars['servicio'], 'business' => self::business($workspace), 'rango' => $vars['rango']]),
            $includes !== '' ? __('Incluye: :items.', ['items' => $includes]) : '',
            __('Es un valor estimado: te confirmamos el precio final.').' '.__('Puedes verla aquí: :url', ['url' => $vars['enlace']]),
        ], fn (string $p) => $p !== ''));
    }

    /** @param  array{lines: list<array{label: string, amount: string}>, ...}  $estimate */
    private static function includes(array $estimate): string
    {
        return implode(', ', array_slice(array_column($estimate['lines'], 'label'), 0, 8));
    }

    private static function business(Workspace $workspace): string
    {
        return (string) ($workspace->getAttribute('legal_name') ?: $workspace->name);
    }
}
