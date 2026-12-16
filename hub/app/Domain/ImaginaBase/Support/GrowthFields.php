<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

use App\Domain\Contacts\Models\ContactField;
use App\Domain\ImaginaBase\Models\BaseSync;

/**
 * **El** catálogo de lo que Growth puede llevar a una lista de Base (0.64.0), por fuente.
 *
 * Cada dato tiene `key`, `kind` (`KINDS`), `both` (se puede editar desde Base y volver), `match` (sirve para encontrar
 * un registro que ya existe en Base y no duplicarlo) y `suggest` (nombres de campo de Base que probablemente son ese
 * dato, para emparejar solos). Los campos propios del contacto entran como `cf:{clave}` (nunca los sensibles).
 */
final class GrowthFields
{
    /** Tipos de campo de Base que acepta cada clase de dato; el primero es el que se crea con «Crear en Base». */
    public const KINDS = [
        'text' => ['text', 'long_text', 'select'],
        'long_text' => ['long_text', 'text'],
        'email' => ['email', 'text'],
        'phone' => ['phone', 'text'],
        'number' => ['number', 'currency', 'text'],
        'money' => ['currency', 'number', 'text'],
        'date' => ['date', 'datetime', 'text'],
        'datetime' => ['datetime', 'date', 'text'],
        'bool' => ['checkbox', 'text'],
        'select' => ['select', 'text'],
        'multi' => ['multi_select', 'text', 'long_text'],
        'url' => ['url', 'text'],
        'relation' => ['relation'],
    ];

    public const CUSTOM_PREFIX = 'cf:';

    private const CONTACTS = [
        ['growth_id', 'text', false, true, ['growth_id', 'id_growth', 'id_imagina_growth', 'id_en_growth']],
        ['name', 'text', true, false, ['nombre', 'nombre_completo', 'name', 'cliente', 'nombre_del_cliente']],
        ['first_name', 'text', true, false, ['nombres', 'primer_nombre', 'first_name']],
        ['last_name', 'text', true, false, ['apellidos', 'apellido', 'last_name']],
        ['email', 'email', false, true, ['correo', 'email', 'correo_electronico', 'e_mail', 'mail']],
        ['phone', 'phone', false, true, ['telefono', 'whatsapp', 'celular', 'movil', 'phone', 'numero_de_telefono']],
        ['city', 'text', true, false, ['ciudad', 'city', 'municipio']],
        ['country', 'text', false, false, ['pais', 'country']],
        ['birthday', 'date', true, false, ['cumpleanos', 'fecha_de_nacimiento', 'nacimiento', 'birthday']],
        ['lifecycle', 'select', false, false, ['tipo_de_cliente', 'etapa_del_cliente', 'tipo_de_contacto', 'ciclo_de_vida']],
        ['orders_count', 'number', false, false, ['pedidos', 'numero_de_pedidos', 'compras', 'total_pedidos', 'cantidad_de_pedidos']],
        ['revenue', 'money', false, false, ['total_gastado', 'total_comprado', 'ventas', 'valor_total', 'gasto_total', 'total_compras']],
        ['aov', 'money', false, false, ['ticket_promedio', 'valor_promedio', 'compra_promedio']],
        ['first_order_at', 'date', false, false, ['primera_compra', 'fecha_primera_compra', 'primer_pedido']],
        ['last_order_at', 'date', false, false, ['ultima_compra', 'fecha_ultima_compra', 'ultimo_pedido']],
        ['rfm', 'select', false, false, ['segmento', 'segmento_rfm', 'rfm']],
        ['churn', 'select', false, false, ['riesgo', 'riesgo_de_abandono', 'riesgo_de_perderlo']],
        ['clv', 'money', false, false, ['valor_futuro', 'clv', 'valor_de_vida']],
        ['lead_score', 'number', false, false, ['puntuacion', 'puntaje', 'score', 'lead_score']],
        ['points', 'number', false, false, ['puntos', 'saldo_de_puntos']],
        ['tags', 'multi', true, false, ['etiquetas', 'tags']],
        ['source', 'text', false, false, ['origen', 'fuente', 'canal', 'como_llego', 'canal_de_origen']],
        ['accepts_whatsapp', 'bool', false, false, ['acepta_whatsapp', 'permiso_whatsapp', 'autoriza_whatsapp']],
        ['accepts_email', 'bool', false, false, ['acepta_correo', 'permiso_correo', 'acepta_email', 'autoriza_correo']],
        ['created_at', 'datetime', false, false, ['fecha_de_registro', 'registrado', 'creado_en_growth']],
        ['url', 'url', false, false, ['ver_en_growth', 'enlace_growth', 'url_growth', 'perfil_en_growth']],
    ];

    private const LEADS = [
        ['growth_id', 'text', false, true, ['growth_id', 'id_growth', 'id_imagina_growth', 'id_en_growth']],
        ['contact', 'relation', false, false, ['cliente', 'contacto', 'persona']],
        ['name', 'text', false, false, ['nombre', 'nombre_completo', 'nombre_del_cliente']],
        ['email', 'email', false, false, ['correo', 'email', 'correo_electronico']],
        ['phone', 'phone', false, false, ['telefono', 'whatsapp', 'celular', 'movil']],
        ['stage', 'select', true, false, ['etapa', 'estado', 'fase', 'etapa_del_embudo']],
        ['pipeline', 'text', false, false, ['embudo', 'pipeline']],
        ['service', 'text', true, false, ['servicio', 'interes', 'producto', 'servicio_de_interes']],
        ['value', 'money', true, false, ['monto', 'valor', 'valor_estimado', 'presupuesto', 'valor_del_negocio']],
        ['owner', 'text', false, false, ['responsable', 'asesor', 'vendedor', 'encargado']],
        ['temperature', 'select', false, false, ['temperatura', 'interes_del_cliente']],
        ['score', 'number', false, false, ['puntuacion', 'puntaje', 'score']],
        ['origin', 'text', false, false, ['origen', 'fuente', 'canal']],
        ['campaign', 'text', false, false, ['campana', 'utm_campaign', 'campana_de_origen']],
        ['gclid', 'text', false, false, ['gclid', 'id_de_clic_de_google']],
        ['fbclid', 'text', false, false, ['fbclid', 'id_de_clic_de_meta', 'id_de_clic_de_facebook']],
        ['next_step', 'text', true, false, ['siguiente_paso', 'proximo_paso']],
        ['next_step_at', 'datetime', true, false, ['fecha_siguiente_paso', 'fecha_proximo_paso', 'seguimiento', 'fecha_de_seguimiento']],
        ['lost_reason', 'text', false, false, ['motivo_de_perdida', 'razon_de_perdida', 'motivo']],
        ['won_at', 'date', false, false, ['fecha_de_cierre', 'fecha_ganado', 'cerrado_el']],
        ['created_at', 'datetime', false, false, ['fecha_de_creacion', 'creado', 'fecha_de_ingreso']],
        ['url', 'url', false, false, ['ver_en_growth', 'enlace_growth', 'url_growth']],
    ];

    private const ORDERS = [
        ['growth_id', 'text', false, true, ['growth_id', 'id_growth', 'id_imagina_growth', 'id_en_growth']],
        ['number', 'text', false, true, ['numero', 'numero_de_pedido', 'pedido', 'orden', 'no_pedido']],
        ['contact', 'relation', false, false, ['cliente', 'contacto', 'comprador']],
        ['name', 'text', false, false, ['nombre', 'nombre_del_cliente', 'cliente_nombre']],
        ['email', 'email', false, false, ['correo', 'email', 'correo_electronico']],
        ['phone', 'phone', false, false, ['telefono', 'whatsapp', 'celular']],
        ['status', 'select', false, false, ['estado', 'estado_del_pedido']],
        ['total', 'money', false, false, ['total', 'valor', 'monto', 'valor_total']],
        ['subtotal', 'money', false, false, ['subtotal']],
        ['discount', 'money', false, false, ['descuento', 'descuentos']],
        ['shipping', 'money', false, false, ['envio', 'costo_de_envio', 'valor_envio']],
        ['currency', 'text', false, false, ['moneda']],
        ['paid', 'bool', false, false, ['pagado', 'esta_pagado']],
        ['paid_at', 'datetime', false, false, ['fecha_de_pago', 'pagado_el']],
        ['payment_method', 'text', false, false, ['metodo_de_pago', 'medio_de_pago', 'forma_de_pago']],
        ['items', 'long_text', false, false, ['productos', 'items', 'articulos', 'detalle', 'detalle_del_pedido']],
        ['items_count', 'number', false, false, ['cantidad_de_productos', 'unidades', 'cantidad']],
        ['coupons', 'text', false, false, ['cupon', 'cupones', 'codigo_de_descuento']],
        ['city', 'text', false, false, ['ciudad', 'ciudad_de_envio']],
        ['created_at', 'datetime', false, false, ['fecha', 'fecha_del_pedido', 'fecha_de_compra']],
        ['channel', 'text', false, false, ['canal', 'origen', 'fuente']],
        ['attributed', 'bool', false, false, ['generado_por_growth', 'venta_de_growth']],
        ['url', 'url', false, false, ['ver_cliente_en_growth', 'enlace_growth', 'url_growth']],
    ];

    /**
     * El catálogo de una fuente (con los campos propios del contacto en `contacts`).
     *
     * @return list<array{key: string, kind: string, label: string, both: bool, match: bool, suggest: list<string>, options?: list<string>}>
     */
    public static function for(string $source): array
    {
        $rows = match ($source) {
            BaseSync::CONTACTS => self::CONTACTS,
            BaseSync::LEADS => self::LEADS,
            BaseSync::ORDERS => self::ORDERS,
            default => [],
        };
        $out = [];
        foreach ($rows as [$key, $kind, $both, $match, $suggest]) {
            $out[] = ['key' => $key, 'kind' => $kind, 'label' => (string) __('imagina_base.fields.'.$source.'.'.$key), 'both' => $both, 'match' => $match, 'suggest' => $suggest];
        }
        if ($source === BaseSync::CONTACTS) {
            array_push($out, ...self::customFields());
        }

        return $out;
    }

    /**
     * @return array{key: string, kind: string, label: string, both: bool, match: bool, suggest: list<string>, options?: list<string>}|null
     */
    public static function find(string $source, string $key): ?array
    {
        foreach (self::for($source) as $field) {
            if ($field['key'] === $key) {
                return $field;
            }
        }

        return null;
    }

    /** ¿Ese tipo de campo de Base sirve para esa clase de dato? */
    public static function accepts(string $kind, string $baseType): bool
    {
        return in_array($baseType, self::KINDS[$kind] ?? [], true);
    }

    public static function defaultType(string $kind): string
    {
        return self::KINDS[$kind][0] ?? 'text';
    }

    /** Un nombre de campo como lo compara Base y nuestras sugerencias: minúsculas, sin tildes, `_` entre palabras. */
    public static function slug(string $text): string
    {
        $ascii = strtolower((string) preg_replace('/[^\x20-\x7E]/', '', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text)));

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $ascii), '_');
    }

    /**
     * Emparejar solos: para cada dato de Growth, el primer campo de la lista con un nombre sugerido y un tipo que sirve
     * (cada campo una sola vez). La dirección sugerida es «ida y vuelta» si el dato lo permite.
     *
     * @param  list<array<string, mixed>>  $baseFields
     * @return list<array{growth: string, field_id: int, direction: string}>
     */
    public static function suggest(string $source, array $baseFields): array
    {
        $taken = [];
        $out = [];
        foreach (self::for($source) as $field) {
            foreach ($baseFields as $base) {
                $id = (int) ($base['id'] ?? 0);
                if ($id === 0 || isset($taken[$id]) || ! self::accepts($field['kind'], (string) ($base['type'] ?? ''))) {
                    continue;
                }
                $names = [self::slug((string) ($base['slug'] ?? '')), self::slug((string) ($base['label'] ?? ''))];
                $wanted = array_merge($field['suggest'], [self::slug($field['label'])]);
                if (array_intersect($names, $wanted) === []) {
                    continue;
                }
                $taken[$id] = true;
                $out[] = ['growth' => $field['key'], 'field_id' => $id, 'direction' => $field['both'] ? 'both' : 'out'];
                break;
            }
        }

        return $out;
    }

    /**
     * Los campos propios del contacto que no son sensibles.
     *
     * @return list<array{key: string, kind: string, label: string, both: bool, match: bool, suggest: list<string>, options?: list<string>}>
     */
    private static function customFields(): array
    {
        $out = [];
        foreach (ContactField::query()->where('is_sensitive', false)->orderBy('position')->orderBy('label')->get() as $field) {
            $kind = match ($field->type) {
                'number' => 'number',
                'date' => 'date',
                'bool' => 'bool',
                'enum' => 'select',
                default => 'text',
            };
            $row = ['key' => self::CUSTOM_PREFIX.$field->key, 'kind' => $kind, 'label' => (string) $field->label, 'both' => true, 'match' => false, 'suggest' => [self::slug((string) $field->key), self::slug((string) $field->label)]];
            if ($kind === 'select') {
                $row['options'] = array_values(array_map(fn ($o) => is_array($o) ? (string) ($o['label'] ?? $o['value'] ?? '') : (string) $o, (array) $field->options));
            }
            $out[] = $row;
        }

        return $out;
    }
}
