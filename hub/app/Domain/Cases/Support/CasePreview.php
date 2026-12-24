<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que le va a llegar al cliente, antes de mandarlo (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.3): el mismo texto que arma `CaseMessenger`,
 * con `{enlace}` donde va el de su caso. Por una plantilla de WhatsApp, el que aprobó Meta con sus datos.
 */
final class CasePreview
{
    public const LINK = '{enlace}';

    public function __construct(private readonly TemplateRenderer $templates) {}

    public function text(Workspace $ws, SupportCase $case, SupportCaseEvent $event, CaseRoute $route): string
    {
        $text = $route->via === 'template' ? $this->template($ws, $case, $event, $route) : null;

        return str_replace(CaseLink::url($ws, $case), self::LINK, $text ?? CaseTexts::message($ws, $case, $event));
    }

    private function template(Workspace $ws, SupportCase $case, SupportCaseEvent $event, CaseRoute $route): ?string
    {
        $account = $route->account;
        $template = $route->template;
        if ($account === null || $template === null) {
            return null;
        }
        $body = null;
        foreach ((array) ((new WhatsAppSender($ws->id))->version($account, $template->id)->components ?? []) as $part) {
            $body = is_array($part) && strtoupper((string) ($part['type'] ?? '')) === 'BODY' ? (string) ($part['text'] ?? '') : $body;
        }
        try {
            $filled = $this->templates->render($template->id, new RenderContext($ws, Contact::query()->find($case->contact_id), ['caso' => CaseTexts::vars($ws, $case, $event->kind)], $account));
        } catch (TemplateRenderException) {
            return null;
        }
        $values = [];
        foreach ($filled->waComponents as $part) {
            $values = $part['type'] === 'body' ? array_map(fn (array $p): string => (string) ($p['text'] ?? ''), $part['parameters']) : $values;
        }

        return $body === null || trim($body) === '' ? null
            : trim((string) preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', fn (array $m): string => $values[(int) $m[1] - 1] ?? $m[0], $body));
    }
}
