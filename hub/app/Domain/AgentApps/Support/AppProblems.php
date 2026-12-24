<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Mcp\AppClient;

/**
 * Qué pasó con una app y qué hacer, en palabras de quien no maneja sistemas (0.90.0). Lo mismo en la pantalla, en el aviso y al conectar. Nunca
 * lleva el enlace ni lo que contestó la app.
 */
final class AppProblems
{
    /**
     * @param  string  $auth  cómo se entra: none | key | login
     * @param  string|null  $link  qué tiene de raro el enlace que pegó: trial | old (`AppLink::kind`)
     * @param  bool  $alone  se vuelve a intentar solo: no hay que pedirle a la persona que lo haga
     */
    public static function text(string $reason, string $app, string $auth = 'none', ?string $link = null, bool $alone = false): string
    {
        if ($link !== null && in_array($reason, ['gone', 'not_app', 'moved', 'http_5xx', 'timeout'], true)) {
            return $link === 'trial'
                ? __('Ese es el enlace de prueba de n8n: solo contesta mientras lo pruebas allá. Copia el de producción («Production URL») y activa el flujo.')
                : __('Ese enlace es de los de antes: termina en /sse. Busca en :app el que no termina así y pégalo.', ['app' => $app]);
        }
        $data = ['app' => $app, 'seconds' => AppClient::seconds()];
        $again = $alone ? '' : ' '.__('Inténtalo otra vez en un momento.');

        return match ($reason) {
            'bad_link' => __('Eso no parece un enlace. Cópialo completo desde la app: empieza por https://'),
            'unsafe_url' => __('No encontramos esa dirección en internet. Revisa que el enlace esté completo y que no sea de una red interna.'),
            'connection' => __('No pudimos conectarnos con :app. Revisa que el enlace esté completo y que esa app esté encendida.', $data),
            'timeout' => __(':app tardó más de :seconds segundos en contestar.', $data).$again,
            'gone' => __('En ese enlace ya no hay nada. Vuelve a copiarlo desde :app.', $data),
            'moved' => __('Ese enlace nos manda a otra dirección. Vuelve a copiarlo desde :app.', $data),
            'auth' => match ($auth) {
                'login' => __(':app ya no nos deja entrar con tu cuenta. Vuelve a entrar.', $data),
                'key' => __(':app no aceptó la clave. Revisa que esté completa o crea una nueva en esa app y pégala.', $data),
                default => __(':app pide una clave para entrar.', $data),
            },
            'forbidden' => __(':app nos dejó entrar, pero no nos da permiso para esto. Revisa allá los permisos de esa conexión.', $data),
            'unpaid' => __(':app dice que hay un pago pendiente. Revisa si tu plan de esa app está al día.', $data),
            'busy' => __(':app recibe más llamadas de las que acepta.', $data).$again,
            'too_large' => __(':app manda más información de la que podemos leer.', $data),
            'http_5xx' => __(':app responde con un error interno: la falla está allá.', $data).$again,
            'no_login' => __(':app pide entrar con tu cuenta, pero no deja hacerlo desde aquí. Si te da una clave, úsala.', $data),
            'login_denied' => __('No diste el permiso en :app. Inténtalo otra vez y acéptalo.', $data),
            'login_failed' => __('No pudimos terminar de entrar a :app. Inténtalo otra vez.', $data),
            default => __('Ese enlace contesta, pero no es de los que le abren una app a un asistente de IA. Revisa que sea el que :app llama «MCP».', $data),
        };
    }
}
