<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Send;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Support\WaTemplateText;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteVars;
use App\Domain\Templates\Actions\RequestNoticeTemplate;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\NoticeTemplate;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Tu cotización está lista» (0.92.0, docs/diseno/venta-en-el-chat.md §2.2): la plantilla con la que sale por WhatsApp oficial cuando ya pasaron 24 horas
 * desde el último mensaje de la persona. Está en la biblioteca y **la manda a aprobar una persona**, desde los ajustes o al ir a mandar una.
 */
final class QuoteTemplate
{
    /** La de la biblioteca. */
    public const KEY = 'wa_quote_ready';

    public function __construct(private readonly RequestNoticeTemplate $request, private readonly TemplateRenderer $renderer) {}

    public static function find(): ?Template
    {
        return NoticeTemplate::installed(self::KEY);
    }

    /** @return array{status: string, number: string|null, template: array{id: string, name: string}|null, reason: string|null, advice: string|null} como `NoticeTemplate::status` */
    public static function status(Workspace $ws): array
    {
        return NoticeTemplate::status($ws, self::find());
    }

    public function request(Workspace $ws, ?string $userId): void
    {
        $this->request->handle($ws, self::KEY, self::find(...), $userId);
    }

    /** Cómo le va a llegar, sin el botón. Null si no se pudo armar: la manda igual y ahí dice por qué. */
    public function preview(Workspace $ws, SalesQuote $quote, Contact $contact, QuoteRoute $route): ?string
    {
        $wa = $route->template !== null ? (new WhatsAppSender($ws->id))->version($route->account, $route->template->id) : null;
        if ($route->template === null || $wa === null) {
            return null;
        }

        return rescue(function () use ($ws, $quote, $contact, $route, $wa): string {
            $components = $this->renderer->render($route->template->id, new RenderContext($ws, $contact, ['cotizacion' => QuoteVars::of($ws, $quote)], $route->account))->waComponents;
            $text = $wa->replicate()->forceFill(['components' => array_values(array_filter($wa->components, fn (array $c): bool => strtolower((string) ($c['type'] ?? '')) !== 'buttons'))]);

            return WaTemplateText::compose($text, $components);
        });
    }
}
