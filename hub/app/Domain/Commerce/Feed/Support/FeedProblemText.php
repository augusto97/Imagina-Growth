<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Support;

use App\Domain\Commerce\Feed\Reader\FeedItems;

/** Por qué no se pudo usar un archivo de productos y qué hacer, en palabras (0.95.0). Las mismas en la pantalla y en el aviso al equipo. */
final class FeedProblemText
{
    /**
     * @param  array<string, mixed>  $params
     * @return array{title: string, help: string}
     */
    public static function of(string $reason, array $params = [], ?string $platform = null): array
    {
        [$title, $help] = match ($reason) {
            'invalid_url' => [__('Ese enlace no es válido'), __('Cópialo completo: empieza por https://.')],
            'unsafe_url' => [__('Ese enlace lleva a una dirección privada'), __('Pega el que da tu tienda, el que cualquiera puede abrir desde internet.')],
            'unreachable' => [__('No encontramos esa dirección'), __('Revisa que el enlace esté bien escrito y que se abra en tu navegador.')],
            'timeout' => [__('Tu tienda tardó demasiado en mandar el archivo'), __('Inténtalo otra vez en unos minutos. Si sigue igual, descárgalo y súbelo aquí.')],
            'blocked' => [__('Tu tienda no nos dejó abrir el archivo'), self::blocked($params, $platform)],
            'login' => [__('Ese enlace pide usuario y contraseña'), __('Busca el que se abre sin entrar a tu cuenta.')],
            'not_found' => [__('En ese enlace no hay ningún archivo'), __('Revisa que esté completo o cópialo otra vez de tu tienda.')],
            'http_error' => [isset($params['status']) ? __('Tu tienda respondió con un error (:status)', ['status' => (string) $params['status']]) : __('Tu tienda respondió con un error'), __('Suele pasar solo. Inténtalo otra vez en unos minutos.')],
            'too_big' => [__('El archivo pesa más de 100 MB'), __('Es el límite, ya descomprimido. Crea uno con menos productos o con descripciones más cortas.')],
            'too_many' => [__('El archivo trae más de :max productos', ['max' => number_format(FeedItems::MAX_ITEMS, 0, ',', '.')]), __('Es el límite, contando cada talla y cada color. Crea uno con los que quieres ofrecer.')],
            'page' => [__('Ese enlace abre una página, no el archivo'), __('Copia el del archivo de productos: suele terminar en .xml, .csv, .txt o .atom.')],
            'excel' => [__('Es un archivo de Excel'), __('Ábrelo, guárdalo como CSV y súbelo otra vez.')],
            'unsafe_file' => [__('No abrimos ese archivo por seguridad'), __('Trae instrucciones que un archivo de productos no necesita. Pídele a quien lo creó uno sin «DOCTYPE».')],
            'broken' => [__('El archivo llegó incompleto o dañado'), isset($params['line']) ? __('Se corta en el renglón :line. Vuelve a crearlo en tu tienda e inténtalo otra vez.', ['line' => (string) $params['line']]) : __('Vuelve a crearlo en tu tienda e inténtalo otra vez.')],
            'empty' => [__('El archivo no trae productos'), __('Revisa que tengas productos publicados y que el archivo los incluya.')],
            'unknown_format' => [__('No reconocemos ese archivo'), __('Sirven el XML y el de texto que piden Google, Meta y TikTok, y la lista de productos de Shopify.')],
            'no_columns' => ($params['column'] ?? '') === 'id'
                ? [__('Al archivo le falta el código o el enlace de cada producto'), __('La primera fila dice qué va en cada columna. Agrega una que se llame «id» o «link».')]
                : [__('Al archivo le falta el nombre de cada producto'), __('La primera fila dice qué va en cada columna. Agrega una que se llame «title».')],
            default => [__('No pudimos leer el archivo'), __('Inténtalo otra vez. Si sigue igual, descárgalo y súbelo aquí.')],
        };

        return ['title' => (string) $title, 'help' => (string) $help];
    }

    /** @param  array<string, mixed>  $params */
    private static function blocked(array $params, ?string $platform): string
    {
        if ($platform === 'shopify') {
            return (string) __('Hay tiendas de Shopify que no dejan abrir esa lista. Usa una app que cree el archivo para Google y pega aquí su enlace.');
        }
        $who = ['cloudflare' => 'Cloudflare', 'wordfence' => 'Wordfence'][$params['firewall'] ?? ''] ?? null;
        $ip = is_string($params['ip'] ?? null) ? $params['ip'] : null;

        return (string) match (true) {
            $ip !== null && $who !== null => __('Lo frenó :who, la seguridad de tu web. Pídele a quien la maneja que permita la dirección :ip.', ['who' => $who, 'ip' => $ip]),
            $ip !== null => __('Lo frenó la seguridad de tu web. Pídele a quien la maneja que permita la dirección :ip.', ['ip' => $ip]),
            default => __('Lo frenó la seguridad de tu web. Descarga el archivo y súbelo aquí.'),
        };
    }
}
