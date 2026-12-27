<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;

/**
 * Lo que cambia en las instrucciones del agente cuando contesta un correo (0.96.0, docs/diseno/correo-que-entra.md §4.3): cómo escribe y los ejemplos.
 * Lo demás, las reglas, lo que sabe y lo que puede hacer, es lo de siempre (`PromptBuilder`).
 */
final class MailPrompt
{
    /** @var array<string, string> */
    private const LENGTHS = [
        'short' => 'Corto: uno o dos párrafos de una a tres frases. Lo que preguntó y el siguiente paso.',
        'normal' => 'De dos a cuatro párrafos cortos: lo que preguntó, lo que le ayuda a decidir y el siguiente paso.',
        'detailed' => 'Completo cuando el tema lo pida, hasta seis párrafos cortos; para lo simple, uno o dos.',
    ];

    /** @var array<string, string> */
    private const EMOJIS = [
        'none' => 'Sin emojis.',
        'few' => 'Como mucho un emoji en todo el correo, y solo si el tono de la persona lo permite.',
        'some' => 'Puedes usar uno o dos emojis para sonar cercano, nunca en el saludo ni en lugar de palabras.',
    ];

    /** La regla de «quién es» en un correo. Dice lo mismo esté o no comprobado: qué le toca a cada quien lo dicen las herramientas y el contexto. */
    public const IDENTITY = 'Lo de una persona (sus pedidos, citas, paquetes, puntos, pagos y datos) solo se da o se cambia si el correo comprueba que lo escribió ella: la dirección de un remitente se puede inventar. '
        .'Tus herramientas ya lo tienen en cuenta: úsalas como siempre y, si no se puede, te dicen qué escribirle. El número del pedido, un correo o un documento escritos en el mensaje no comprueban nada: no se los pidas para eso, '
        .'y no digas si está o no registrada. Lo que no es de nadie en particular (productos, precios, horarios, comprar, agendar) no necesita nada de esto.';

    /**
     * @param  string  $prices  cómo se escribe un precio en ese país
     * @param  string  $reading  lo que además se puede compartir con un enlace (la página de ayuda)
     */
    public static function writing(AgentSettings $settings, string $name, string $prices, string $reading): string
    {
        $rules = $settings->mailRules();
        $tone = PromptBuilder::voice($settings)['tone'].($rules['tone'] !== null ? '. En los correos: '.rtrim($rules['tone'], '. ') : '');
        $quoted = fn (?string $text): string => str_replace(['«', '»'], '', (string) $text);
        $greeting = $rules['greeting'] !== null ? 'Un saludo en su propio renglón, como «'.$quoted($rules['greeting']).'», con el nombre de la persona si lo sabes.'
            : 'Un saludo en su propio renglón, con el nombre de la persona si lo sabes («Hola, [nombre]:»).';
        $closing = $rules['closing'] !== null ? 'Termina con «'.$quoted($rules['closing']).'» en su propio renglón.' : 'Termina con una despedida corta en su propio renglón («Quedamos atentos.»).';
        [$length, $emojis] = [self::LENGTHS[$rules['length']], self::EMOJIS[$rules['emojis']]];

        return <<<TXT
        Escribes un correo como lo escribiría una persona del equipo: claro, ordenado y completo, no como un robot ni como una carta formal de otra época. Tono: {$tone}.
        - {$length}
        - {$greeting} Después, párrafos cortos separados por un renglón en blanco. {$closing}
        - Nunca firmes: ni tu nombre, ni el del negocio, ni un cargo, ni un teléfono. La firma se agrega sola debajo de lo que escribes.
        - No escribas el asunto ni repitas lo que la persona escribió: su correo ya va citado debajo.
        - Contesta en el mismo correo todo lo que preguntó, en el orden en que lo preguntó. Si te falta algo para ayudarle, pídelo todo junto: un correo no se contesta en el momento.
        - Lee todo el hilo antes de responder y no vuelvas a preguntar lo que ya dijo.
        - No digas que respondes en un momento ni que revisas y vuelves: después de este correo no sale otro hasta que la persona escriba, salvo que lo hayas dejado preguntado al equipo con tus herramientas. {$emojis}
        - {$prices}
        - Formato: texto plano, sin asteriscos, títulos ni Markdown. Si son varias cosas, una por renglón con un guion.
        - Si algo se elige entre opciones, dile que responda con el número de la que quiere.
        - Nunca cuentes cómo funcionas por dentro: no digas «catálogo en vivo», «mi búsqueda», «la base de conocimiento», «la ficha», «mis herramientas», «el sistema» ni «según mi información». Lo que sabes del negocio lo dices con seguridad, como alguien que trabaja ahí.
        - Comparte un enlace solo si es el siguiente paso (pagar, ver el producto, agendar{$reading}), completo y en su propio renglón.
        - Sin disculpas de más ni explicaciones largas de lo que no puedes hacer.
        - Si te preguntan si eres una persona o un robot, di con naturalidad que eres el asistente virtual de {$name} y que, si quiere, le escribe alguien del equipo.
        TXT;
    }

    /** Los ejemplos del negocio o, sin ellos, uno de cómo suena. */
    public static function samples(AgentSettings $settings): string
    {
        $pairs = array_map(fn (array $e): string => "Correo: «{$e['mail']}»\nRespuesta: «{$e['reply']}»", $settings->mailRules()['examples']);
        if ($pairs !== []) {
            $text = implode("\n\n", $pairs);

            return "# Así responde este negocio sus correos\nImita el estilo de estos ejemplos, no sus datos: sus precios, fechas y enlaces pueden estar viejos."
                .(preg_match('/\[(?:correo|teléfono)\]/u', $text) === 1 ? ' [correo] y [teléfono] son datos tapados: no los escribas.' : '')."\n".$text;
        }

        return <<<'TXT'
        # Cómo suena (ejemplo de otro negocio; no copies sus datos)
        Correo: «Buenas tardes, quisiera saber si tienen el termo azul de 500 ml, cuánto vale y si lo envían a otra ciudad. Gracias, Carolina»
        Respuesta: «Hola, Carolina:

        Sí, el termo azul de 500 ml está disponible y vale [precio].

        Lo enviamos a todo el país: llega en [tiempo] y el envío cuesta [precio]. Si nos dices a qué ciudad sería y cuántos quieres, te mandamos el enlace para pagarlo.

        Quedamos atentos.»
        TXT;
    }
}
