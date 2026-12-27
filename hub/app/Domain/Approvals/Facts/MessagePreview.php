<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Facts;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Rendering\LiquidTemplateRenderer;
use App\Domain\Templates\Rendering\SampleData;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Html\EmailHtmlSanitizer;
use Carbon\CarbonImmutable;

/**
 * El mensaje como va a llegar (0.94.0), con los datos de una persona de ejemplo, los de este negocio y el cupón de esta campaña. Nunca con
 * los de un cliente de la lista. Parte de `MessageFacts`: lo que se ve es exactamente lo que cuenta la huella.
 */
final class MessagePreview
{
    /** Separa los pedazos de un WhatsApp (encabezado, texto, botones…) que se llenan de una vez. */
    private const CUT = "\x1E";

    public function __construct(private readonly LiquidTemplateRenderer $renderer) {}

    /** @return array<string, mixed> los datos de ejemplo de una campaña */
    public static function sample(Workspace $workspace, Campaign $campaign): array
    {
        $sample = SampleData::forWorkspace($workspace, (string) (TemplateVariables::store($workspace)['url'] ?? ''));
        if (! CampaignCoupon::enabled($campaign)) {
            return $sample;
        }
        $rules = (array) $campaign->coupon;
        $at = CarbonImmutable::instance($campaign->send_mode === 'now' || $campaign->send_at === null ? CarbonImmutable::now() : $campaign->send_at)
            ->setTimezone($workspace->timezone ?: 'America/Bogota');

        return ['cupon' => [
            'codigo' => ($rules['prefix'] ?? CampaignCoupon::DEFAULT_PREFIX).'-7K2Q9XAB',
            'descuento' => CampaignCoupon::discount((string) ($rules['kind'] ?? 'percent'), (string) ($rules['amount'] ?? '0'), (string) ($workspace->currency ?: 'COP')),
            'vence' => $at->addDays((int) ($rules['expires_in_days'] ?? CampaignCoupon::DEFAULT_DAYS))->toDateString(),
        ]] + $sample;
    }

    /**
     * @param  array<string, mixed>  $message  `MessageFacts`
     * @param  array<string, mixed>  $sample
     * @return array<string, mixed> el mismo mensaje con sus datos puestos; el SMS, con sus partes
     */
    public function handle(Workspace $workspace, array $message, array $sample): array
    {
        $context = new RenderContext($workspace, null, $sample);

        return match ($message['kind']) {
            'email' => $this->email($message, $context),
            'whatsapp' => $this->whatsapp($message, $context),
            default => ['kind' => 'sms', 'text' => $text = $this->fill([(string) $message['text']], $context)[0]] + TemplateChecks::smsSegments($text),
        };
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function email(array $message, RenderContext $context): array
    {
        try {
            $seen = $this->renderer->renderTemplate(new Template(['channel' => 'email', 'subject' => $message['subject'], 'preheader' => $message['preheader'],
                'body_html' => $message['html'], 'body_text' => $message['text']]), $context);
        } catch (TemplateRenderException $e) {
            report($e);

            return ['kind' => 'email', 'subject' => $message['subject'], 'preheader' => $message['preheader'], 'html' => ''];
        }

        return ['kind' => 'email', 'subject' => $seen->subject, 'preheader' => $seen->preheader, 'html' => (string) EmailHtmlSanitizer::clean($seen->html)];
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function whatsapp(array $message, RenderContext $context): array
    {
        $buttons = array_values((array) ($message['buttons'] ?? []));
        $pieces = $this->fill([(string) $message['text'], (string) ($message['header']['value'] ?? ''), (string) ($message['footer'] ?? ''),
            ...array_map(fn (array $b): string => (string) ($b['to'] ?? ''), $buttons)], $context);
        [$text, $header, $footer] = $pieces;

        return [
            'kind' => 'whatsapp',
            'header' => is_array($message['header'] ?? null) ? ['type' => $message['header']['type'], 'value' => $header] : null,
            'text' => $text,
            'footer' => $footer !== '' ? $footer : null,
            'buttons' => array_map(fn (array $b, int $i): array => ['type' => $b['type'], 'text' => $b['text'], 'to' => $b['to'] === null ? null : $pieces[$i + 3]], $buttons, array_keys($buttons)),
            'asks_to_call' => (bool) ($message['asks_to_call'] ?? false),
        ];
    }

    /**
     * Los datos puestos en cada texto, de una sola vez. Uno que no se deja llenar se ve como está escrito.
     *
     * @param  list<string>  $pieces
     * @return list<string>
     */
    private function fill(array $pieces, RenderContext $context): array
    {
        try {
            $filled = explode(self::CUT, (string) $this->renderer->renderTemplate(new Template(['channel' => 'sms', 'body_text' => implode(self::CUT, $pieces)]), $context)->text);
            if (count($filled) === count($pieces)) {
                return array_map(trim(...), $filled);
            }
        } catch (TemplateRenderException $e) {
            report($e);
        }

        return $pieces;
    }
}
