<?php

declare(strict_types=1);

namespace App\Domain\Agency\Alerts;

use App\Domain\Agency\Models\AgencyAlert;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Sites\Alerts\SiteAlerts;
use Illuminate\Support\Str;

/**
 * Cómo se le cuenta a la agencia lo que se cayó y lo que volvió (0.87.0): el nombre del cliente siempre primero. Con un solo cliente, qué
 * pasó y qué revisar; con varios, cuántos son y cuáles.
 *
 * `Client` es el ID público del negocio, su nombre y lo que se le cayó (o volvió).
 *
 * @phpstan-type Client array{id: string, name: string, alerts: non-empty-list<AgencyAlert>}
 */
final class AlertWords
{
    /** Cuántos nombres, o cuántas cosas de un mismo cliente, caben en la campana y en el celular; el correo los trae todos. */
    private const SHOWN = 4;

    /** «WhatsApp +57 300…», «Google (Pinturas SAS)», «pinturas.co». */
    public static function label(string $topic, string $provider, ?string $account): string
    {
        $account = $account !== null && trim($account) !== '' && trim($account) !== $provider ? trim($account) : null;

        return match (true) {
            $account === null => $provider,
            in_array($topic, [AgencyAlert::CHANNEL, AgencyAlert::ASSISTANT], true) => $provider.' '.$account,
            default => $provider.' ('.$account.')',
        };
    }

    /** Qué se cayó, sin decir de quién. */
    public static function down(AgencyAlert $alert): string
    {
        $what = ['what' => $alert->label];

        return match ($alert->state) {
            ConnectionAlerts::RECONNECTING => __(':what todavía no vuelve', $what),
            ConnectionAlerts::PROBLEM => __(':what dejó de enviar', $what),
            ConnectionAlerts::MAIL_QUIET => __('dejaron de llegar los correos de :what', $what),
            ConnectionAlerts::RESTRICTED => __('Meta restringió :what', $what),
            ConnectionAlerts::OTHER_ASSISTANT => __('otro asistente contesta los chats de :what', $what),
            ConnectionAlerts::EXPIRED => __('hay que volver a conectar :what', $what),
            ConnectionAlerts::AI_KEY => __('la clave de IA de :what dejó de funcionar', $what),
            ConnectionAlerts::LEADS => __('dejaron de llegar los leads de :what', $what),
            ConnectionAlerts::DISCONNECTED => __(':what se desconectó', $what),
            SiteAlerts::LINE_GONE => __(':what ya no tiene el código', $what),
            default => __(':what dejó de enviar datos', $what),
        };
    }

    /** Lo mismo, cuando ya volvió. */
    public static function back(AgencyAlert $alert): string
    {
        $what = ['what' => $alert->label];

        return match ($alert->topic) {
            AgencyAlert::ASSISTANT => __('los chats de :what vuelven a llegar', $what),
            AgencyAlert::CONNECTION => __(':what está conectado otra vez', $what),
            AgencyAlert::LEADS => __('vuelven a llegar los leads de :what', $what),
            AgencyAlert::AI => __('la clave de IA de :what ya funciona', $what),
            AgencyAlert::SITE => $alert->state === SiteAlerts::LINE_GONE ? __(':what ya tiene el código otra vez', $what) : __(':what volvió a enviar datos', $what),
            default => $alert->state === ConnectionAlerts::MAIL_QUIET ? __('vuelven a llegar los correos de :what', $what) : __(':what ya funciona', $what),
        };
    }

    /** Qué deja de funcionar y qué hacer: lo que dice el aviso del negocio y, si no trae nada (o solo el motivo que dio Google o Meta), en palabras. */
    public static function detail(AgencyAlert $alert): ?string
    {
        $why = trim((string) $alert->detail);
        $meanwhile = match ($alert->state) {
            ConnectionAlerts::EXPIRED => str_starts_with($alert->label, SheetsConnection::LABEL)
                ? (string) __('Mientras no se vuelva a conectar, sus hojas de Google no se actualizan. Lo que falta por guardar no se pierde.')
                : (string) __('Mientras no se vuelva a conectar no salen las ventas hacia sus anuncios, los mensajes de ese canal ni lo que dependa de esa conexión.'),
            ConnectionAlerts::RECONNECTING => (string) __('Hay que abrir WhatsApp Business en el celular del negocio y dejarlo un momento con internet. Si no vuelve, conéctalo otra vez en Conexiones: no se pierde ningún chat.'),
            ConnectionAlerts::DISCONNECTED => (string) __('Mientras no se vuelva a conectar no salen mensajes por ahí, y lo que escriban sus clientes no llega a la bandeja.'),
            default => null,
        };

        return match (true) {
            $why === '' => $meanwhile,
            $alert->state === ConnectionAlerts::EXPIRED => $meanwhile.' '.__('Detalle: :detail', ['detail' => $why]),
            default => $why,
        };
    }

    public static function line(AgencyAlert $alert, bool $down): string
    {
        return $down ? self::down($alert) : self::back($alert);
    }

    /** Lo mismo, cuando va solo o en una lista: con mayúscula, salvo la dirección de una web. */
    public static function sentence(AgencyAlert $alert, bool $down): string
    {
        return $alert->topic === AgencyAlert::SITE ? self::line($alert, $down) : Str::ucfirst(self::line($alert, $down));
    }

    /** @param  non-empty-list<Client>  $clients */
    public static function title(array $clients, bool $down): string
    {
        ['name' => $name, 'alerts' => $alerts] = $clients[0];
        if (count($clients) > 1) {
            $count = ['count' => count($clients)];

            return $down ? __(':count clientes de tu agencia tienen algo caído', $count) : __(':count clientes de tu agencia recuperaron algo que estaba caído', $count);
        }
        if (count($alerts) > 1) {
            $vars = ['client' => $name, 'count' => count($alerts)];

            return $down ? __(':client tiene :count cosas caídas', $vars) : __('En :client ya funcionan :count cosas que estaban caídas', $vars);
        }

        return $name.': '.self::line($alerts[0], $down);
    }

    /**
     * Con varios clientes, sus nombres; con varias cosas de uno, cuáles; con una sola, qué revisar.
     *
     * @param  non-empty-list<Client>  $clients
     */
    public static function body(array $clients, bool $down): ?string
    {
        $alerts = $clients[0]['alerts'];
        if (count($clients) === 1 && count($alerts) === 1) {
            return $down ? self::detail($alerts[0]) : null;
        }
        $parts = count($clients) > 1 ? array_column($clients, 'name') : array_map(fn (AgencyAlert $a): string => self::sentence($a, $down), $alerts);
        $more = count($parts) - self::SHOWN;

        return implode(' · ', array_slice($parts, 0, self::SHOWN)).($more > 0 ? ' · '.__('y :count más', ['count' => $more]) : '');
    }

    /**
     * Lo mismo para el correo, completo: cada cliente con lo suyo y a dónde ir.
     *
     * @param  non-empty-list<Client>  $clients
     * @return non-empty-list<array{name: string, lines: non-empty-list<array{what: string, detail: string|null}>, links: array<string, string>}>
     */
    public static function mail(array $clients, bool $down, string $base): array
    {
        return array_map(function (array $client) use ($down, $base): array {
            $links = [];
            foreach ($client['alerts'] as $alert) {
                $links[$base.'/w/'.$client['id'].'/'.$alert->path] = self::place($alert->path);
            }

            return ['name' => $client['name'], 'links' => $links, 'lines' => array_map(fn (AgencyAlert $a): array => [
                'what' => self::sentence($a, $down), 'detail' => $down ? self::detail($a) : null,
            ], $client['alerts'])];
        }, $clients);
    }

    /** Lo que dice el botón o el enlace que lleva ahí. */
    public static function place(string $path): string
    {
        return match (true) {
            $path === 'ia' => __('Abrir Ajustes → IA'),
            $path === 'leads-de-anuncios' => __('Abrir Leads de anuncios'),
            str_starts_with($path, 'sitios/') => __('Ver el sitio'),
            default => __('Abrir Conexiones'),
        };
    }
}
