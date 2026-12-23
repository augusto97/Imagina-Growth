<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Support;

use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Library\LibraryDiscount;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Liquid\LiquidSandbox;
use App\Domain\Templates\Rendering\SampleData;
use App\Domain\Templates\Rendering\TemplateVariables;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * La vista previa de una estrategia con lo que de verdad va a salir: los mensajes del flujo de la biblioteca (el correo
 * con la copia de M08 y los datos de ejemplo del país; el WhatsApp con el texto de la plantilla aprobada en la cuenta
 * del cliente, o cuál hace falta), el widget con sus textos por defecto o el resumen de un programa.
 */
final class Previews
{
    private const MAX_MESSAGES = 3;

    /**
     * @param  array<string, mixed>  $definition  definición de FlowLibrary
     * @param  bool  $new  todavía no existe: se dice cuántos mensajes suma conectar el correo antes de prenderla (`email_only`)
     * @return array{kind: string, messages: list<array<string, mixed>>, email_only: int}
     */
    public static function flow(StrategyContext $ctx, array $definition, bool $whatsapp, bool $new = false): array
    {
        // Con solo un WhatsApp no oficial, sus recordatorios de marketing se ven marcados «No sale por Imagina Whats»
        // (`blocked`), en su lugar, y no forman parte del flujo que se crea (LibraryAdapter).
        $blocked = $whatsapp && $ctx->waMarketingBlocked();
        $original = (array) ($definition['graph']['nodes'] ?? []);
        $emailOnly = $new && $whatsapp && ! $blocked && ! $ctx->hasChannel('email') ? self::emailOnly((array) $definition['graph']) : 0;
        $definition = LibraryAdapter::forWorkspace($definition, $ctx->id(), $whatsapp, $ctx->hasChannel('email'), ! $blocked);
        $kept = array_flip(array_map(fn ($n) => (string) ($n['id'] ?? ''), (array) ($definition['graph']['nodes'] ?? [])));
        $nodes = $blocked
            ? array_filter($original, fn ($n) => is_array($n) && (isset($kept[(string) ($n['id'] ?? '')]) || LibraryAdapter::isMarketingWhatsapp($n)))
            : (array) ($definition['graph']['nodes'] ?? []);
        // El cupón de este recorrido, no el del ejemplo: «15%» en «Recuperación» y lo que el negocio elija (0.84.0).
        $given = LibraryDiscount::coupon((array) ($definition['graph'] ?? []));
        $coupon = $given === null ? [] : [
            'descuento' => CampaignCoupon::discount((string) ($given['kind'] ?? 'percent'), (string) ($given['amount'] ?? '0'), (string) ($ctx->workspace->currency ?: 'COP')),
            'vence' => now()->addDays((int) ($given['expires_in_days'] ?? 7))->toDateString(),
        ];
        $messages = [];
        foreach ($nodes as $node) {
            $type = (string) ($node['type'] ?? '');
            $key = $node['config']['template_key'] ?? null;
            if (count($messages) >= self::MAX_MESSAGES) {
                break;
            }
            if ($blocked && is_string($key) && ! isset($kept[(string) ($node['id'] ?? '')])) {
                $messages[] = self::whatsapp($ctx, $key, $coupon) + ['blocked' => 'unofficial'];
            } elseif ($type === 'send_whatsapp' && is_string($key)) {
                $messages[] = self::whatsapp($ctx, $key, $coupon);
            } elseif ($type === 'send_email' && is_string($key)) {
                $messages[] = self::email($ctx, $key, $coupon);
            } elseif (in_array($type, ['lead_followup', 'ai_reactivate'], true)) {
                $messages[] = ['channel' => 'ai', 'template' => null, 'text' => __('strategies.preview.ai_message')];
            }
        }

        return ['kind' => 'messages', 'messages' => $messages, 'email_only' => $emailOnly];
    }

    /**
     * Los mensajes de un recorrido con WhatsApp que solo salen por correo: los que no son la alternativa de un WhatsApp que no se pudo
     * enviar ni la otra rama de una división por canal. Sin correo no entran en la automatización que se crea (LibraryAdapter).
     *
     * @param  array<string, mixed>  $graph
     */
    private static function emailOnly(array $graph): int
    {
        $types = array_column((array) ($graph['nodes'] ?? []), 'type', 'id');
        if (! in_array('send_whatsapp', $types, true)) {
            return 0;
        }
        $instead = [];
        foreach ((array) ($graph['edges'] ?? []) as $edge) {
            if (isset($edge['branch']) && in_array($types[$edge['from']] ?? '', ['send_whatsapp', 'channel_split'], true)) {
                $instead[$edge['to']] = true;
            }
        }

        return count(array_diff_key(array_filter($types, fn ($type) => $type === 'send_email'), $instead));
    }

    /**
     * El correo de la biblioteca de M08 con los ejemplos del espacio de trabajo. `coupon`: de cuánto es el cupón que lleva («15%»), que en
     * un correo va en su propio bloque, o null.
     *
     * @param  array<string, string>  $coupon
     * @return array<string, mixed>
     */
    public static function email(StrategyContext $ctx, string $key, array $coupon = []): array
    {
        $entry = TemplateLibrary::entry($key);
        if ($entry === null) {
            return ['channel' => 'email', 'template' => $key];
        }
        $industry = $ctx->workspace->getAttribute('industry');
        $copy = TemplateLibrary::copy($entry, is_string($industry) ? $industry : null);
        $vars = self::vars($ctx, $coupon);
        $out = ['channel' => 'email', 'template' => $key, 'coupon' => LibraryDiscount::shown($key) ? (string) ($vars['cupon']['descuento'] ?? '') : null];
        foreach (['subject', 'preheader', 'headline', 'intro', 'cta'] as $part) {
            $out[$part] = self::render($ctx, (string) ($copy[$part] ?? ''), $vars);
        }

        return $out;
    }

    /**
     * El texto de la plantilla de WhatsApp enlazada, el de la biblioteca o cuál falta.
     *
     * @param  array<string, string>  $coupon
     * @return array<string, mixed>
     */
    private static function whatsapp(StrategyContext $ctx, string $key, array $coupon): array
    {
        $status = $ctx->waTemplates()[$key] ?? null;
        $components = DB::table('templates as t')->join('wa_templates as w', 'w.id', '=', 't.wa_template_id')
            ->where('t.workspace_id', $ctx->id())->where('w.workspace_id', $ctx->id())->where('t.channel', 'whatsapp')
            ->where('t.library_key', $key)->where('t.status', '!=', 'archived')->orderByDesc('t.updated_at')->value('w.components');
        $text = null;
        foreach ((array) (is_string($components) ? json_decode($components, true) : []) as $component) {
            if (is_array($component) && strtoupper((string) ($component['type'] ?? '')) === 'BODY') {
                $text = (string) ($component['text'] ?? '');
            }
        }

        // Sin plantilla enlazada: el texto de la biblioteca con los ejemplos del negocio (0.28.0, revisión M1), que es el
        // que se envía a Meta al prender la estrategia.
        $entry = TemplateLibrary::entry($key);
        if ($entry !== null && $entry['channel'] === 'whatsapp') {
            $industry = $ctx->workspace->getAttribute('industry');
            $copy = TemplateLibrary::copy($entry, is_string($industry) ? $industry : null);
            $library = self::render($ctx, (string) ($copy['text'] ?? ''), self::vars($ctx, $coupon));
            if ($library !== '' && ($text === null || str_contains($text, '{{'))) {
                $text = $library;
            }
        }

        return [
            'channel' => 'whatsapp', 'template' => $key, 'template_status' => $status,
            'name' => is_string($entry['name'] ?? null) ? $entry['name'] : null,
            'text' => $text ?? __('strategies.preview.wa_template_needed'),
        ];
    }

    /**
     * @param  array<string, mixed>  $content  textos del widget (WidgetSchema::defaults)
     * @return array<string, mixed>
     */
    public static function widget(string $kind, array $content): array
    {
        return [
            'kind' => 'widget', 'widget_kind' => $kind,
            'title' => (string) ($content['title'] ?? ''), 'body' => (string) ($content['body'] ?? ''), 'cta' => (string) ($content['cta'] ?? ''),
            'fields' => array_values(array_map(fn ($f) => (string) ($f['label'] ?? ''), (array) ($content['fields'] ?? []))),
        ];
    }

    /**
     * Un resumen en frases (programas y ajustes).
     *
     * @param  list<string>  $lines
     * @return array{kind: string, lines: list<string>}
     */
    public static function summary(array $lines): array
    {
        return ['kind' => 'summary', 'lines' => array_values(array_filter($lines, fn ($l) => $l !== ''))];
    }

    /**
     * @param  array<string, string>  $coupon
     * @return array<string, mixed>
     */
    private static function vars(StrategyContext $ctx, array $coupon): array
    {
        $vars = $ctx->remember('preview_vars', function () use ($ctx): array {
            $store = TemplateVariables::store($ctx->workspace);

            return SampleData::forWorkspace($ctx->workspace, (string) $store['url']) + ['tienda' => $store];
        });

        return $coupon === [] ? $vars : array_replace($vars, ['cupon' => $coupon + (array) ($vars['cupon'] ?? [])]);
    }

    /** @param array<string, mixed> $vars */
    private static function render(StrategyContext $ctx, string $source, array $vars): string
    {
        if ($source === '') {
            return '';
        }
        try {
            return trim(app(LiquidSandbox::class)->render($source, $vars, app(TemplateVariables::class)->register($ctx->workspace)));
        } catch (Throwable) {
            return '';
        }
    }
}
