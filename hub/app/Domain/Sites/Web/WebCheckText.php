<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Models\Site;

/**
 * Lo que dice `CheckWebLine`, en palabras: qué pasó y qué hacer (0.95.0). Los mismos textos en la app y en la página para quien maneja la web; a esa
 * persona no se le dice el nombre de otra web del negocio ni se le pide algo que solo se hace en la app.
 *
 * @phpstan-type Says array{tone: 'ok'|'wait'|'warning'|'error', title: string, text: string|null, copy: list<array{label: string, value: string}>}
 */
final class WebCheckText
{
    /**
     * @param  array<string, mixed>  $check
     * @return array<string, mixed> lo mismo, con `says`
     */
    public static function with(Site $site, array $check): array
    {
        return $check + ['says' => self::for($site, $check)];
    }

    /**
     * @param  array<string, mixed>  $check
     * @param  bool  $guest  lo lee quien maneja la web, sin cuenta
     * @return Says
     */
    public static function for(Site $site, array $check, bool $guest = false): array
    {
        $host = ['host' => WebAddress::labelOf($site->url)];
        $another = (string) __('Si a ti te abre, ábrela en otra pestaña: con esa visita la reconocemos.');

        return match ($check['result'] ?? null) {
            CheckWebLine::WORKS_HTML => self::says('ok', __('Funciona: ya lo vimos en tu página de inicio')),
            CheckWebLine::WORKS_VISIT => self::says('ok', trans_choice('{1} Funciona: alguien abrió tu web hace un minuto|[2,*] Funciona: alguien abrió tu web hace :count minutos', self::minutes($site))),
            CheckWebLine::TWICE => self::says('warning', trans_choice('{2} Está dos veces: deja uno|[3,*] Está :count veces: deja uno', max(2, (int) ($check['count'] ?? 2))),
                __('Con el código repetido, el chat puede salir doble. Borra los que sobran y guarda los cambios.')),
            CheckWebLine::ALSO_OTHER => self::says('warning', __('Funciona, pero también está el código de otra web'), self::whose($check, $guest, $host).' '.__('Borra ese y deja el de aquí.')),
            CheckWebLine::INNER_ONLY => self::says('warning', __('Está en una página, pero no en la de inicio'),
                __('Lo vimos en :page. Para que salga en todas, pégalo en la parte que comparten todas las páginas, como dicen los pasos.', ['page' => (string) ($check['page'] ?? '/')])),
            // La web usa Google Tag Manager, pero nadie dijo que el código vaya por ahí: pueden ser las dos cosas.
            CheckWebLine::ABSENT => ($check['tag_manager'] ?? false) === true
                ? self::says('warning', __('No vemos el código en esa página'), __('Si lo pusiste con Google Tag Manager, ahí no se ve: publica los cambios y abre tu web en otra pestaña, y lo reconocemos con esa visita. Si lo pegaste en :host, revisa que hayas publicado los cambios.', $host))
                : self::says('error', __('El código no está en esa página'), __('Revisa que hayas publicado los cambios y que lo pegaste en :host.', $host).' '.__('Si tu web lo carga de otra forma, ábrela en otra pestaña: lo reconocemos con esa visita.')),
            CheckWebLine::OTHER => self::says('error', __('Está el código de otra web'), self::whose($check, $guest, $host).' '.__('Bórralo y pega el de :host.', $host)),
            CheckWebLine::AS_TEXT => self::says('error', __('El código quedó escrito como un texto'), __('Está en la página, pero así no hace nada. Pégalo en un lugar para código, como dicen los pasos.')),
            CheckWebLine::CSP => self::says('error', __('Está, pero tu web no deja cargar nuestro servidor'),
                __('Tiene una regla de seguridad, `Content-Security-Policy`, que decide qué se puede cargar. Hay que agregarle estas direcciones, cada una en su parte.'), self::allow($check)),
            CheckWebLine::TAG_MANAGER => ($check['container'] ?? true) === true
                ? self::says('wait', __('Falta la primera visita'), __('Con Google Tag Manager el código no se ve en la página. Ábrela en otra pestaña: lo reconocemos con esa visita. Si no pasa nada en un minuto, falta publicar los cambios en Google Tag Manager.'))
                : self::says('warning', __('No vemos Google Tag Manager en tu web'), ($site->platform === 'tiendanube'
                    ? __('Revisa que el ID que empieza por `GTM-` esté guardado en Tiendanube, en Configuración → Códigos externos → Google Tag Manager, y que publicaste los cambios en Google Tag Manager.')
                    : __('Revisa que tu web tenga el código de Google Tag Manager, con el ID que empieza por `GTM-`, y que publicaste los cambios.')).' '.__('Después abre tu web en otra pestaña: lo reconocemos con esa visita.')),
            CheckWebLine::MOVED => self::says('error', __(':host lleva a :to', $host + ['to' => (string) ($check['to'] ?? '')]), match (true) {
                ($check['can_add'] ?? false) !== true => __('Ahí no se puede poner el chat. Escribe la dirección donde está tu web.'),
                $guest => __('Esa dirección no está en la lista y ahí el chat no conversa. Avísale al negocio para que la sume.'),
                default => __('Esa dirección no está en la lista y ahí el chat no conversa. Si es tuya, súmala.'),
            }),
            CheckWebLine::PASSWORD => self::says('error', __('Tu web pide una contraseña'), __('Así nadie más la puede ver. Cuando la abras al público, comprueba otra vez.')),
            CheckWebLine::BLOCKED => self::says('error', __('Un firewall no nos deja mirarla'), __('Eso no impide que el chat funcione: abre tu web en otra pestaña y lo reconocemos con esa visita. Para que podamos comprobarla, permite nuestra dirección.'),
                is_string($check['ip'] ?? null) ? [['label' => 'IP', 'value' => $check['ip']]] : []),
            default => self::closed($check, $host, $another),
        };
    }

    /**
     * @param  array<string, mixed>  $check
     * @param  array<string, string>  $host
     * @return Says
     */
    private static function closed(array $check, array $host, string $another): array
    {
        return match ($check['reason'] ?? null) {
            WebPage::NOT_FOUND => self::says('error', __('No encontramos :host', $host), __('Revisa que la dirección esté bien escrita y que tu dominio siga activo.')),
            WebPage::TIMEOUT => self::says('error', __('Tu web no abre'), __('Esperamos varios segundos y no respondió.').' '.$another),
            WebPage::TOO_LARGE => self::says('error', __('No pudimos leer tu web'), __('La página de inicio es demasiado pesada para revisarla.').' '.$another),
            default => self::says('error', __('Tu web no abre'), (isset($check['status']) ? __('Respondió con un error (:status).', ['status' => (int) $check['status']]) : __('No pudimos entrar a :host.', $host)).' '.$another),
        };
    }

    /**
     * De quién es el otro código.
     *
     * @param  array<string, mixed>  $check
     * @param  array<string, string>  $host
     */
    private static function whose(array $check, bool $guest, array $host): string
    {
        $name = $check['name'] ?? null;

        return ! $guest && is_string($name) && $name !== '' ? __('Es el de :name.', ['name' => $name]) : __('No es el de :host.', $host);
    }

    /**
     * @param  array<string, mixed>  $check
     * @return list<array{label: string, value: string}>
     */
    private static function allow(array $check): array
    {
        $out = [];
        foreach ((array) ($check['allow'] ?? []) as $part => $hosts) {
            $out[] = ['label' => (string) $part, 'value' => implode(' ', array_map('strval', (array) $hosts))];
        }

        return $out;
    }

    private static function minutes(Site $site): int
    {
        return $site->script_seen_at === null ? 1 : max(1, (int) $site->script_seen_at->diffInMinutes(now(), true));
    }

    /**
     * @param  'ok'|'wait'|'warning'|'error'  $tone
     * @param  list<array{label: string, value: string}>  $copy
     * @return Says
     */
    private static function says(string $tone, string $title, ?string $text = null, array $copy = []): array
    {
        return ['tone' => $tone, 'title' => $title, 'text' => $text, 'copy' => $copy];
    }
}
