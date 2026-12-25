<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Money\Decimal;

/**
 * Lo que el agente ya sabía hacer y compromete al negocio (0.90.0, docs/diseno/conexiones-abiertas.md §5): dar un cupón, mandar un
 * cobro, cancelar una cita y moverla. Desde la 0.92.0, también cotizar (docs/diseno/venta-en-el-chat.md §2.5) y, desde la 0.93.0,
 * abrir un caso (docs/diseno/casos-pqr-ayuda.md §3). No son acciones que cree el negocio, pero llevan el mismo permiso; para preguntarle al cliente o al equipo siguen el mismo camino (`ActionTools::own`) con una `AgentAction` sin guardar que sabe hacer su `ActionRunner` (`own_…`).
 *
 * **No hay un segundo interruptor.** Un cupón está apagado si lo está el descuento (`discount_rules`) y un cobro, si lo están los
 * cobros de la IA (`charges`): quien los apaga aquí, los apaga allá. Las citas no tenían uno, y su «Apagada» vive en
 * `ai_agent_settings.permissions` junto con lo que se le pregunta a cada quien. Vacío, todo queda como antes de la 0.90.0 (`BORN`).
 *
 * `permissions` se cambia al instante, fuera del borrador y de las versiones, y vale para todos los agentes del negocio.
 *
 * **Cotizar es nueva** y manda algo que ese negocio nunca había mandado: está apagada hasta que alguien elige (`untouched`), y para
 * mandarla sin que nadie del equipo la vea hace falta decir hasta cuánto (`quoteLimit`). **Abrir un caso también es nueva**: es un compromiso con
 * fecha, así que empieza apagada; al prenderla se dice cuándo (`caseWhen`) y a quién le llega (`CaseSettings`).
 */
final class OwnThings
{
    public const COUPON = 'coupon';

    public const CHARGE = 'charge';

    /** El enlace de un paquete de sesiones (0.83.0): un cobro más, con el permiso de los cobros. */
    public const PACKAGE = 'package';

    /** Armar una cotización y mandarla (0.92.0, `SalesQuotes\Chat`). */
    public const QUOTE = 'quote';

    /** Registrar un reclamo, una devolución o una garantía con número, responsable y fecha límite (0.93.0, `Cases\Chat`). */
    public const OPEN_CASE = 'open_case';

    /**
     * El cobro de un producto cuando la tienda no está en vivo (0.95.0, `Products\ProductChargeTools`). No tiene fila en Agente → Acciones: con un
     * precio que pudo cambiar, siempre lo manda una persona.
     */
    public const PRODUCT_CHARGE = 'product_charge';

    public const CANCEL = 'cancel_appointment';

    public const MOVE = 'reschedule_appointment';

    /** Las que tienen su fila en Agente → Acciones, con el permiso que ya tenían en la práctica. El de las nuevas (cotizar, abrir un caso), el que se propone al prenderlas. */
    public const BORN = [self::COUPON => 'alone', self::CHARGE => 'alone', self::QUOTE => 'team', self::OPEN_CASE => 'customer', self::CANCEL => 'customer', self::MOVE => 'customer'];

    /** La habilidad de «Lo que hace» que trae cada una: apagada, el agente no la tiene, diga lo que diga su permiso. */
    public const SKILLS = [self::COUPON => 'cart', self::QUOTE => 'quotes', self::PRODUCT_CHARGE => 'products', self::CANCEL => 'booking', self::MOVE => 'booking'];

    /** La herramienta de siempre con la que la IA hace cada una. */
    public const TOOLS = ['create_checkout_link' => self::COUPON, 'send_charge' => self::CHARGE, 'send_package_link' => self::PACKAGE, 'prepare_quote' => self::QUOTE,
        'open_case' => self::OPEN_CASE, 'prepare_product_charge' => self::PRODUCT_CHARGE, 'cancel_appointment' => self::CANCEL, 'reschedule_appointment' => self::MOVE];

    public const OFF = 'off';

    /** De la más suelta a la más estricta: copiar un agente a otro negocio nunca afloja lo que ese negocio tenía. */
    private const STRICT = ['alone' => 0, 'customer' => 1, 'team' => 2, self::OFF => 3];

    /** En `permissions`, junto a los permisos: hasta cuánto cotiza sin que el equipo la vea, `{amount, currency}`. */
    public const QUOTE_LIMIT = 'quote_limit';

    /** También ahí: cuándo abre un caso, con las palabras del negocio. Sin nada, `caseWhenDefault`. */
    public const CASE_WHEN = 'case_when';

    /** Lo más largo que se guarda de «cuándo»: va en las instrucciones de cada respuesta. */
    public const CASE_WHEN_MAX = 500;

    /** En `action_key` de sus ejecuciones: la clave de una acción del negocio nunca lleva dos puntos. */
    private const PREFIX = 'own:';

    /** Lo que hace falta para hacerla cuando está encendida: alone, customer o team. */
    public static function permission(AgentSettings $settings, string $key): string
    {
        if ($key === self::PRODUCT_CHARGE) {
            return 'team';
        }
        $key = self::rowOf($key);
        $saved = ((array) ($settings->permissions ?? []))[$key] ?? null;

        return in_array($saved, AgentAction::PERMISSIONS, true) ? $saved : self::BORN[$key];
    }

    /** Lo que hace hoy ese agente: su permiso, o `off` si está apagada. */
    public static function mode(AgentSettings $settings, string $key): string
    {
        $saved = ((array) ($settings->permissions ?? []))[$key] ?? null;
        $off = match (self::rowOf($key)) {
            self::COUPON => ! self::hasDiscount((array) ($settings->discount_rules ?? [])),
            self::CHARGE => ! $settings->chargeRules()['enabled'],
            self::QUOTE, self::OPEN_CASE => ! in_array($saved, AgentAction::PERMISSIONS, true),
            default => $saved === self::OFF,
        };

        return $off ? self::OFF : self::permission($settings, $key);
    }

    /**
     * Lo que hace cada una mientras nadie elija: lo de siempre, y las nuevas, nada.
     *
     * @return array<string, string>
     */
    public static function untouched(): array
    {
        return [self::QUOTE => self::OFF, self::OPEN_CASE => self::OFF] + self::BORN;
    }

    /**
     * Hasta cuánto cotiza sin que nadie del equipo la vea. Null si no se ha dicho, o si el negocio cambió de moneda: ese número era de otra.
     */
    public static function quoteLimit(AgentSettings $settings, string $currency): ?string
    {
        $limit = (array) (((array) ($settings->permissions ?? []))[self::QUOTE_LIMIT] ?? []);
        $amount = $limit['amount'] ?? null;

        return is_numeric($amount) && (float) $amount > 0 && ($limit['currency'] ?? null) === strtoupper($currency) ? Decimal::of((string) $amount) : null;
    }

    /** Cuándo abre un caso (0.93.0): lo que escribió el negocio o, si no ha escrito nada, lo que casi todos esperan. */
    public static function caseWhen(AgentSettings $settings): string
    {
        $when = ((array) ($settings->permissions ?? []))[self::CASE_WHEN] ?? null;

        return is_string($when) && trim($when) !== '' ? trim($when) : self::caseWhenDefault();
    }

    public static function caseWhenDefault(): string
    {
        return (string) __('Cuando reclama por algo que no se puede resolver en el chat: algo dañado, un cobro equivocado o un servicio mal hecho.');
    }

    /**
     * Lo que alguien eligió, sin lo demás que se guarda ahí: vacío si nadie ha tocado nada.
     *
     * @param  array<array-key, mixed>|null  $permissions  `ai_agent_settings.permissions`
     * @return array<string, string>
     */
    public static function chosen(?array $permissions): array
    {
        $out = [];
        foreach (self::BORN as $key => $born) {
            $mode = $permissions[$key] ?? null;
            // El cupón y el cobro no se apagan aquí: tienen su interruptor.
            if (is_string($mode) && isset(self::STRICT[$mode]) && ($mode !== self::OFF || ! in_array($key, [self::COUPON, self::CHARGE], true))) {
                $out[$key] = $mode;
            }
        }

        return $out;
    }

    public static function stricter(string $mode, string $than): bool
    {
        return self::STRICT[$mode] > self::STRICT[$than];
    }

    /** ¿Tiene la habilidad que la trae? */
    public static function skilled(AgentSettings $settings, string $key): bool
    {
        $skill = self::SKILLS[$key] ?? ($key === self::PACKAGE ? 'booking' : null);

        return $skill === null || $settings->skillRules()[$skill];
    }

    /** @param  array<string, mixed>  $rules `discount_rules`: prendido y con su código */
    public static function hasDiscount(array $rules): bool
    {
        return ! empty($rules['enabled']) && trim((string) ($rules['coupon_code'] ?? '')) !== '';
    }

    /** La acción, sin guardar, con el permiso que se le aplica. */
    public static function action(string $key, string $permission): AgentAction
    {
        return (new AgentAction)->forceFill(['key' => self::PREFIX.$key, 'type' => self::type($key), 'name' => self::name($key), 'kind' => 'write', 'permission' => $permission,
            'status' => 'active', 'when' => '', 'fields' => [], 'version_hash' => '']);
    }

    /** El tipo de su `ActionRunner`. */
    public static function type(string $key): string
    {
        return 'own_'.$key;
    }

    /** De la clave de una ejecución o de lo que se pidió: cuál es, o null si es una acción del negocio. */
    public static function keyOf(string $actionKey): ?string
    {
        $key = str_starts_with($actionKey, self::PREFIX) ? substr($actionKey, strlen(self::PREFIX)) : '';

        return in_array($key, [self::PACKAGE, self::PRODUCT_CHARGE], true) || isset(self::BORN[$key]) ? $key : null;
    }

    /** Cómo se llama, en la fila, en la tarjeta que la autoriza y en la historia del chat. */
    public static function name(string $key): string
    {
        return (string) match ($key) {
            self::COUPON => __('Dar un cupón'),
            self::CHARGE => __('Mandar un cobro'),
            self::PACKAGE => __('Mandar el enlace de un paquete'),
            self::PRODUCT_CHARGE => __('Cobrar lo que quiere comprar'),
            self::QUOTE => __('Cotizar'),
            self::OPEN_CASE => __('Abrir un caso'),
            self::CANCEL => __('Cancelar una cita'),
            default => __('Mover una cita'),
        };
    }

    /**
     * La acción como está **ahora** para el agente que atiende ese chat, o null si está apagada: la apagaron, o quitaron la habilidad,
     * mientras el cliente o el equipo decidían.
     */
    public static function now(string $key, string $workspaceId, ?Conversation $conversation): ?AgentAction
    {
        $settings = self::settingsOf($workspaceId, $conversation);
        $mode = self::mode($settings, $key);

        return $mode === self::OFF || ! self::skilled($settings, $key) ? null : self::action($key, $mode);
    }

    /** Los ajustes publicados del agente que atiende ese chat (el principal, si no tiene otro). */
    public static function settingsOf(string $workspaceId, ?Conversation $conversation): AgentSettings
    {
        $view = AgentConfig::published($workspaceId);
        $agent = $conversation?->ai_agent_id !== null
            ? collect($view->agents)->first(fn (AgentProfile $a): bool => $a->id === $conversation->ai_agent_id && $a->isActive()) : null;

        return AgentConfig::forAgent($view, $agent?->key)->settings;
    }

    /** Los paquetes son cobros: su permiso es el de esa fila. */
    private static function rowOf(string $key): string
    {
        return $key === self::PACKAGE ? self::CHARGE : $key;
    }
}
