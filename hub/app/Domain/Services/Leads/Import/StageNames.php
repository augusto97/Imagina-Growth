<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/**
 * En qué momento de la venta va una etapa por su nombre (0.92.0): «Cotizado», «Propuesta enviada» y «Price quote» son lo mismo. Sirve
 * para proponer con cuál de aquí se empareja y en qué orden queda una nueva. Es una propuesta: la persona la ve y la cambia.
 */
final class StageNames
{
    private const MOMENTS = [
        1 => '/\b(nuev[oa]s?|new|nov[oa]s?|entrantes?|incoming|sin (contactar|atender|gestionar|asignar)|por contactar|prospectos?|prospect(ing|ion)?|inicial|initial|recibid[oa]s?|primer contacto|unsorted|lead in|interesad[oa]s?|entrada|pregunto|consulto|(pidio|pide|solicito) (info|informacion|precios?))\b/',
        2 => '/\b(contactad[oa]s?|contacted|contact made|contacto (hecho|realizado|establecido)|en contacto|em contato|llamad[oa]s?|hablad[oa]s?|en conversacion|respondio|intento de contacto)\b/',
        3 => '/\b(calificad[oa]s?|cualificad[oa]s?|qualif\w*|qualification|diagnostico|needs analysis|analisis|evaluacion|perfilad[oa]s?|value proposition|necesidad(es)?|valoracion(es)?|valorad[oa]s?)\b/',
        4 => '/\b(reunion(es)?|visitas?|citas?|agendad[oa]s?|demo(stracion)?|meeting|presentacion|presentation|appointment|scheduled|reuniao|asistio|inspeccion(es)?|levantamiento|medicion(es)?)\b/',
        5 => '/\b(propuestas?|propostas?|cotiza\w*|presupuest\w*|proposals?|quotes?|quotation|oferta|orcamento|enviad[oa] (la )?(propuesta|cotizacion))\b/',
        6 => '/\b(negociacion|negociando|negotiat\w*|negociacao|en revision|review|decision(es)?|seguimiento|follow ?up|objeciones)\b/',
        7 => '/\b(contratos?|contract|firma|por firmar|pago|por pagar|payment|por cerrar|cierre|closing|aprobad[oa]s?|verbal|commit|separad[oa]s?|reservad[oa]s?)\b/',
    ];

    /** Las que nadie ha atendido todavía. */
    private const UNTOUCHED = '/\b(incoming|entrantes?|unsorted|sin (contactar|atender|gestionar|asignar)|por contactar|recibid[oa]s?|lead in)\b/';

    /**
     * Las etapas con las que nace un embudo en otros programas y que allá no van donde dice su nombre, y las que solo dicen que sigue en
     * marcha. En la escala de `turn`: dos por momento, para que quepa una entre dos.
     */
    private const PLACED = [
        'appointment scheduled' => 5, 'contact made' => 7, 'needs analysis' => 7, 'value proposition' => 8, 'identify decision makers' => 9, 'id decision makers' => 9,
        'discussions' => 8, 'discusiones' => 8, 'discussoes' => 8, 'en proceso' => 7, 'en gestion' => 7, 'en curso' => 7, 'in progress' => 7, 'em andamento' => 7,
    ];

    /** En qué orden queda: por su momento y, al comienzo, «Leads entrantes» antes que «Contacto inicial». Null si el nombre no lo dice. */
    public static function turn(string $name): ?int
    {
        $key = Words::key($name);
        $moment = self::moment($name);

        return self::PLACED[$key] ?? ($moment === null ? null : 2 * $moment - ($moment === 1 && preg_match(self::UNTOUCHED, $key) === 1 ? 1 : 0));
    }

    /** Del 1 (acaba de llegar) al 7 (por cerrar); null si el nombre no lo dice. */
    public static function moment(string $name): ?int
    {
        $key = Words::key($name);
        // De atrás para adelante: «Seguimiento a propuesta» va después de la propuesta, y «Contacto inicial» es el comienzo.
        foreach (array_reverse(self::MOMENTS, true) as $moment => $pattern) {
            if (preg_match($pattern, $key) === 1) {
                return $moment;
            }
        }

        return null;
    }
}
