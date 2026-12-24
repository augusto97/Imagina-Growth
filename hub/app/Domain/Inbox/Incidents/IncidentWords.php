<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

use App\Domain\Inbox\Says\Phrase;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionWords;

/**
 * De qué habla un mensaje, en palabras que se comparan (0.93.0, «Muchos escriben por lo mismo»): las de `FrictionWords`, que ya junta lo mismo
 * dicho de otra forma, y una marca más, `FAILS`, cuando algo no funciona, no llega o salió mal. Sin IA: es lo que permite contar lo de ahora
 * igual que lo de hace un mes. No se usa la intención del chat porque solo se guarda la del último mensaje y no se podría comparar con otras semanas.
 */
final class IncidentWords
{
    public const FAILS = '$falla';

    /** Comienzo de la «palabra» que es una campaña (`Writer::about`). */
    public const CAMPAIGN = '#';

    /** Un mensaje larguísimo no se parece a todo. */
    private const MAX = 40;

    /** «No me deja», «nadie contesta», «no ha llegado», «no puedo entrar». */
    private const NOT = '/\b(?:no|ni|nunca|nadie|tampoco|jamas)\s+(?:(?:me|nos|le|les|se|te|lo|la|los|las|ha|han|he|hemos|esta|estan|estaba|ya|mas|todavia|aun|bien|quiere|quiso|logro|logre|logramos)\s+){0,4}'
        .'(?:funcion|sirv|sirvi|dej[ao]|permit|carg|abr[ei]|entra|aplic|acept|reconoc|pasa\b|paso\b|lleg|sale|salio|aparec|registr|proces|coge|agarr|toma\b|valid|conect|respond|contest|atiend|encuentr|encontr|recib|actualiz|descarg|inici|termina|puedo|pude|podemos|pudimos|podido|prend|encien|suena|despach|entreg)/';

    private const BROKEN = '/\b(?:error|errores|falla|fallas|fallo|fallan|fallando|problema|problemas|inconveniente|inconvenientes|caido|caida|cayo|danad[oa]s?|dano|rot[oa]s?|bloquead[oa]s?|bloquea|rechaz\w+|vencid[oa]s?|invalid[oa]s?|'
        .'incorrect[oa]s?|equivocad[oa]s?|incomplet[oa]s?|retrasad[oa]s?|demorad[oa]s?|perdid[oa]s?|queja|reclamo|estafa|cobraron (?:doble|dos veces|de mas|mal)|(?:salio|llego|quedo|esta|estan|cobraron) mal)\b/';

    /** «No hay problema» y «ya funcionó» dicen lo contrario. */
    private const FINE = '/\b(?:(?:no hay|sin|ningun|no tengo|no es|no fue|cero)\s+(?:ningun\s+)?(?:problema|inconveniente)s?|ya\s+(?:me\s+|nos\s+)?(?:funciono|sirvio|llego|pude|quedo|entro|cargo)|no\s+se\s+(?:preocupe|preocupes))\b/';

    /** Cuando algo falla, lo que dice cómo falla no dice qué: «funciona», «deja», «sale». */
    private const HOW = ['funci', 'sirve', 'sirv', 'sirvi', 'deja', 'dejan', 'dejo', 'permi', 'carga', 'abre', 'abr', 'abrir', 'entra', 'entro', 'aplic', 'acept', 'recon', 'pasa', 'paso', 'llega', 'llego', 'sale', 'sal', 'salio',
        'apare', 'proce', 'coge', 'agarr', 'toma', 'valid', 'conec', 'respo', 'conte', 'encue', 'encon', 'recib', 'actua', 'error', 'falla', 'fallo', 'falan', 'probl', 'incon', 'caido', 'caida', 'cayo', 'danad', 'dano',
        'roto', 'rota', 'bloqu', 'recha', 'venci', 'inval', 'incor', 'equiv', 'incom', 'retra', 'demor', '$tiempo', 'perdi', 'queja', 'recla', 'mal', 'malo', 'mala', 'nadie', 'nunca', 'puedo', 'pude', 'podem', 'poner',
        'puse', 'usar', 'uso', 'dice', 'inten', 'trato', 'pone', 'meter', 'quier'];

    /** Lo mismo con otro nombre. */
    private const SAME = ['cupon' => '$cupon', '$descuento' => '$cupon', 'codig' => '$cupon', 'pagin' => '$web', 'web' => '$web', 'sitio' => '$web', 'app' => '$web', 'link' => '$web', 'enlac' => '$web', 'porta' => '$web'];

    /** Y cuando algo falla, además. */
    private const SAME_FAILING = ['pedid' => '$pedido', 'paque' => '$pedido', 'encom' => '$pedido', 'envio' => '$pedido', 'guia' => '$pedido', 'tarje' => '$pago', 'pse' => '$pago', 'nequi' => '$pago', 'davip' => '$pago',
        'pasar' => '$pago', 'trans' => '$pago', 'linea' => '$telefono', 'telef' => '$telefono', 'numer' => '$telefono', 'llama' => '$telefono', 'whats' => '$telefono'];

    /** Un código que no es de descuento. */
    private const OTHER_CODE = '/\bcodigo\s+(?:de\s+|para\s+(?:el\s+)?)?(?:segui|rastr|guia|verif|acces|barra|confirm|entrega|producto|qr|postal)/';

    /** Palabras de cualquier chat: no dicen por qué escribe. */
    private const FILLER = ['soy', 'nombr', 'llamo', 'hice', 'hago', 'hecho', 'estab', 'tenia', 'voy', 'vengo', 'veo', 'ver', 'verda', 'cosa', 'enten', 'dijer', 'dijo', 'escri', 'mensa', 'chat', 'seno', 'senor', 'amig', 'amigo', 'compr',
        'buen', 'tarde', 'dia', 'noche', 'pues', 'enton', 'porqu', 'aun', 'solo', 'siemp', 'momen', 'rato', 'minut', 'seman', 'pasad', 'intent', 'desde', 'mism', 'igual', 'tengo', 'estam', 'queri', 'uste'];

    /**
     * @param  bool|null  $failing  null: lo dice el texto. Una palabra suelta de un mensaje se lee como se leyó el mensaje
     * @return list<string> sin repetir; `FAILS` de última
     */
    public static function of(string $text, ?bool $failing = null): array
    {
        $fold = (string) preg_replace(self::FINE, ' ', Phrase::fold($text));
        $failing ??= preg_match(self::NOT, $fold) === 1 || preg_match(self::BROKEN, $fold) === 1;
        $code = preg_match(self::OTHER_CODE, $fold) === 1;
        $out = [];
        // Por partes: `terms` corta a las doce palabras y un mensaje largo dice lo suyo al final.
        foreach (preg_split('/[.,;:!?¿¡\n\/]+/u', $text) ?: [] as $part) {
            foreach (FrictionWords::stems($part) as $stem) {
                if (in_array($stem, self::FILLER, true) || ($failing && in_array($stem, self::HOW, true)) || count($out) >= self::MAX) {
                    continue;
                }
                $stem = $code && $stem === 'codig' ? $stem : self::SAME[$stem] ?? $stem;
                $out[$failing ? self::SAME_FAILING[$stem] ?? $stem : $stem] = true;
            }
        }
        if ($failing) {
            $out[self::FAILS] = true;
        }

        return array_map(strval(...), array_keys($out));
    }
}
