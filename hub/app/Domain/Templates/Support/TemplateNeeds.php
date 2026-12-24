<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * De qué habla un mensaje (0.84.0, modulos.md M08). El contacto, el negocio y los enlaces están en todos los envíos; un carrito, un
 * pedido, una cita o un cupón, solo en algunos. De cada plantilla dice:
 *
 * - `about`: los datos de esos que usa.
 * - `needs`: los que muestra tal cual, sin valor de respaldo (`| default: …`) ni condición (`{% if … %}`). Sin ellos, WhatsApp no
 *   acepta el mensaje (parámetro vacío) y un correo sale con huecos («Tu pedido # está esperando el pago»).
 *
 * Con eso una campaña no ofrece ni aprueba el recordatorio de carrito, y una automatización no se publica con una plantilla que
 * pide datos que su inicio no trae (`TriggerData`). Es un análisis del texto, sin enviar nada: ante la duda no exige.
 */
final class TemplateNeeds
{
    /**
     * Los datos que no están en todos los envíos. `pago`: los de un pedido que espera el pago (`pedido.url_pago`, `pedido.datos_pago`). `cobro_pendiente`: el
     * enlace de un cobro que se puede pagar (0.93.0): el de uno pagado o vencido ya no sirve.
     */
    public const DATA = ['carrito', 'pedido', 'pago', 'producto', 'envio', 'cupon', 'cita', 'paquete', 'lead', 'cotizacion', 'cobro', 'cobro_pendiente', 'suscripcion', 'caso', 'evento'];

    private const PAYMENT = ['url_pago', 'datos_pago'];

    /** Lo que hay que leer de una plantilla. */
    private const COLUMNS = ['id', 'channel', 'library_key', 'subject', 'preheader', 'body_mjml', 'body_html', 'body_text', 'variables', 'wa_compose', 'wa_template_id', 'updated_at'];

    /** @return array{about: list<string>, needs: list<string>} */
    public static function of(Template $template): array
    {
        return self::ofParts(self::parts((object) [
            'channel' => $template->channel, 'subject' => $template->subject, 'preheader' => $template->preheader, 'body_mjml' => $template->body_mjml,
            'body_html' => $template->body_html, 'body_text' => $template->body_text, 'variables' => $template->variables, 'wa_compose' => $template->wa_compose,
            'wa_template_id' => $template->wa_template_id,
        ]));
    }

    /**
     * De varias a la vez, sin leer el cuerpo de cada una cada vez que se abre una lista: el resultado se guarda por plantilla y
     * cambia al editarla.
     *
     * @param  list<string>|null  $ids  IDs internos; null, todas las que no están archivadas ni son de una campaña
     * @return array<string, array{about: list<string>, needs: list<string>, automation_only: bool}> por ID interno
     */
    public static function forWorkspace(string $workspaceId, ?array $ids = null): array
    {
        $rows = DB::table('templates')->where('workspace_id', $workspaceId)
            ->when($ids === null, fn ($q) => $q->where('status', '!=', 'archived')->whereNull('campaign_id'))
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->get(['id', 'updated_at']);
        $keys = [];
        foreach ($rows as $row) {
            $keys[(string) $row->id] = 'ws:'.$workspaceId.':templates:needs:2:'.$row->id.':'.$row->updated_at;
        }
        /** @var array<string, array{about: list<string>, needs: list<string>, automation_only: bool}|null> $cached */
        $cached = $keys === [] ? [] : Cache::many(array_values($keys));
        $out = [];
        $missing = [];
        foreach ($keys as $id => $key) {
            $found = $cached[$key] ?? null;
            if ($found !== null) {
                $out[$id] = $found;
            } else {
                $missing[] = $id;
            }
        }
        foreach (array_chunk($missing, 50) as $chunk) {
            foreach (DB::table('templates')->where('workspace_id', $workspaceId)->whereIn('id', $chunk)->get(self::COLUMNS) as $row) {
                $data = self::ofParts(self::parts($row));
                $out[(string) $row->id] = $data + ['automation_only' => self::automationOnly($data, $row->library_key !== null ? (string) $row->library_key : null)];
                Cache::put($keys[(string) $row->id], $out[(string) $row->id], 30 * 86400);
            }
        }

        return $out;
    }

    /**
     * ¿Es solo para automatizaciones? Si necesita un dato que una campaña no tiene, o si es de la biblioteca, hecha para una
     * automatización, y habla de uno de ellos («Se te quedó algo en el carrito»). El cupón sí lo puede dar una campaña.
     *
     * @param  array{about: list<string>, needs: list<string>}  $data
     */
    public static function automationOnly(array $data, ?string $libraryKey): bool
    {
        return array_diff($data['needs'], ['cupon']) !== []
            || (array_diff($data['about'], ['cupon']) !== [] && $libraryKey !== null && is_int(TemplateLibrary::entry($libraryKey)['flow'] ?? null));
    }

    /**
     * «un carrito», «un pedido y un cupón».
     *
     * @param  list<string>  $data
     */
    public static function words(array $data): string
    {
        $data = array_diff($data, in_array('pago', $data, true) ? ['pedido'] : [], in_array('cobro_pendiente', $data, true) ? ['cobro'] : []);
        $words = array_values(array_unique(array_map(fn (string $d): string => match ($d) {
            'carrito' => __('un carrito'),
            'pedido' => __('un pedido'),
            'pago' => __('un pedido que espera el pago'),
            'producto' => __('un producto'),
            'envio' => __('un envío'),
            'cupon' => __('un cupón'),
            'cita' => __('una cita'),
            'paquete' => __('un paquete de sesiones'),
            'lead' => __('una solicitud'),
            'cotizacion' => __('una cotización'),
            'cobro' => __('un cobro por enlace'),
            'cobro_pendiente' => __('un cobro sin pagar'),
            'suscripcion' => __('una suscripción'),
            'caso' => __('un caso'),
            'evento' => __('un evento'),
            default => $d,
        }, array_values($data))));
        $last = array_pop($words) ?? '';

        return $words === [] ? $last : __(':list y :last', ['list' => implode(', ', $words), 'last' => $last]);
    }

    /**
     * Los textos que se envían: en WhatsApp con su plantilla de Meta, lo que llena cada parámetro.
     *
     * @return list<string>
     */
    private static function parts(stdClass $row): array
    {
        $json = fn (mixed $v): mixed => is_string($v) ? json_decode($v, true) : $v;
        if ($row->channel === 'whatsapp' && $row->wa_template_id !== null) {
            return self::strings($json($row->variables));
        }
        if ($row->channel === 'whatsapp') {
            return [(string) $row->body_text, ...self::strings($json($row->wa_compose))];
        }
        if ($row->channel === 'sms') {
            return [(string) $row->body_text];
        }

        return [(string) $row->subject, (string) $row->preheader, (string) ($row->body_html ?: $row->body_mjml), (string) $row->body_text];
    }

    /** @return list<string> los textos de una estructura, a cualquier profundidad */
    private static function strings(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        return is_array($value) ? array_merge(...array_map(self::strings(...), array_values($value)), ...[[]]) : [];
    }

    /**
     * @param  list<string>  $parts
     * @return array{about: list<string>, needs: list<string>}
     */
    public static function ofParts(array $parts): array
    {
        $about = $needs = [];
        foreach ($parts as $text) {
            if (! str_contains($text, '{')) {
                continue;
            }
            // Los datos que una condición o un recorrido ya cuidan, por nivel.
            $guards = [];
            preg_match_all('/\{%-?\s*(\w+)(.*?)-?%\}|\{\{-?(.*?)-?\}\}/s', $text, $tokens, PREG_SET_ORDER);
            foreach ($tokens as $token) {
                if (! isset($token[3])) {
                    $tag = $token[1] ?? '';
                    $data = self::data($token[2] ?? '');
                    $about = [...$about, ...$data];
                    if (in_array($tag, ['if', 'unless', 'case', 'for', 'tablerow'], true)) {
                        if (in_array($tag, ['for', 'tablerow'], true)) {
                            $needs = [...$needs, ...array_diff($data, ...$guards, ...[[]])];
                        }
                        $guards[] = $data;
                    } elseif (in_array($tag, ['elsif', 'when'], true) && $guards !== []) {
                        $guards[count($guards) - 1] = [...$guards[count($guards) - 1], ...$data];
                    } elseif (in_array($tag, ['endif', 'endunless', 'endcase', 'endfor', 'endtablerow'], true)) {
                        array_pop($guards);
                    }

                    continue;
                }
                $data = self::data($token[3]);
                $about = [...$about, ...$data];
                if (preg_match('/\|\s*default\b/', $token[3]) !== 1) {
                    $needs = [...$needs, ...array_diff($data, ...$guards, ...[[]])];
                }
            }
        }
        $order = fn (array $found): array => array_values(array_filter(self::DATA, fn (string $d): bool => in_array($d, $found, true)));

        return ['about' => $order($about), 'needs' => $order($needs)];
    }

    /** @return list<string> los datos que nombra una expresión, sin mirar lo que va entre comillas */
    private static function data(string $code): array
    {
        $found = [];
        preg_match_all('/(?<![\w.])([a-z_]+)\.([a-z_]+)/', (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '', html_entity_decode($code, ENT_QUOTES)), $m, PREG_SET_ORDER);
        foreach ($m as [, $root, $field]) {
            if (in_array($root, self::DATA, true)) {
                $found[] = $root;
                if ($root === 'pedido' && in_array($field, self::PAYMENT, true)) {
                    $found[] = 'pago';
                }
                if ($root === 'cobro' && $field === 'enlace') {
                    $found[] = 'cobro_pendiente';
                }
            }
        }

        return array_values(array_unique($found));
    }
}
