<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use Illuminate\Support\Str;

/**
 * A qué motivo de la lista se parece un texto escrito a mano (0.92.0): «muy caro» y «precio alto» son el mismo. Lo dicen palabras, no la IA: es una
 * propuesta que alguien acepta (`LostGroups`). Si el texto habla de dos motivos, o de ninguno, queda sin proponer.
 */
final class LostWords
{
    /** En este orden: lo que ya se reconoció se quita del texto antes de seguir («no hacemos envíos» no es «no tenemos lo que busca»). */
    private const PATTERNS = [
        ['price', 'no (?:tiene|tienen|tenia|tenemos|hay|habia|cuenta con|le alcanza|alcanza)(?: el| la)? (?:presupuesto|plata|dinero|recursos|fondos)'],
        ['too_far', 'lejos|lejan\w+|distancia|otra (?:ciudad|zona)|otro (?:pais|municipio|departamento|estado)|fuera de (?:la |nuestra |su )?(?:zona|cobertura|ciudad|pais|area)|cobertura|no (?:enviamos|llegamos|cubrimos|despachamos|hacemos (?:envios?|domicilios?))|muy retirad[oa]'],
        ['competitor', 'competencia|competidor(?:es)?|otro lado|otra (?:parte|empresa|tienda|clinica|agencia|marca|persona)|otro (?:proveedor|sitio|lugar|vendedor|negocio|profesional)|ya (?:lo |la |los |las )?(?:compr|consigu|contrat|adquiri|encontr|resolv|soluciono)\w*|compro (?:en|con)|se fue con|eligio (?:a )?otr[oa]|contrato (?:a|con)'],
        ['no_answer', 'no (?:me |nos |se |lo |la )*(?:volvio a |volvio |vuelve a |ha |han |quiso )?(?:contest|respond|escrib|atiend|atendi|da respuesta|dio respuesta)\w*|sin (?:respuesta|contestar|responder|contacto)|dej(?:o|aron) de (?:contestar|responder|escribir)|desaparec\w+|en visto|buzon|ilocalizable|no contacto|perdimos contacto'],
        ['timing', 'mas adelante|no (?:es|era|fue) (?:el |buen |su |un buen )?momento|mal momento|otro (?:mes|ano|momento)|(?:proximo|siguiente) (?:mes|ano|semestre)|aplaz\w+|pospu\w+|posterg\w+|todavia no|aun no|por ahora no|ahora no|no por ahora|lo (?:va a |quiere |quieren )?pensar\w*|pensandolo|indecis[oa]|sin (?:afan|prisa)|en pausa|no es urgente'],
        ['not_offered', 'no (?:lo |la |los |las )?(?:tenemos|tenia|teniamos|manejamos|vendemos|ofrecemos|hacemos|trabajamos|prestamos|fabricamos)|no hay (?:stock|existencias?|inventario|cupos?|disponibilidad)|agotad[oa]s?|sin (?:stock|existencias?|inventario|cupos?|disponibilidad)|no disponible|(?:busca|buscaba|buscaban|queria|querian|necesitaba) otr[oa]|otro (?:producto|servicio|modelo|tipo)|otra (?:talla|cosa|referencia|medida)|no (?:es|era) lo que|no cumpl\w+|no aplica|no encaja'],
        ['price', 'car[oa]s?|carisim[oa]s?|costos[oa]s?|costos?|cuesta|precios?|valor(?:es)?|tarifas?|presupuestos?|plata|dinero|descuentos?|rebajas?|barat[oa]s?|econom(?:ic[oa]s?|ia)|financia\w*|cuotas|no (?:le |les )?alcanza\w*'],
    ];

    /** El texto sin mayúsculas, tildes ni signos, para comparar. */
    public static function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($text))));
    }

    /** La clave del motivo al que se parece, o null. */
    public static function guess(string $text, LostReasons $reasons): ?string
    {
        $plain = self::plain($text);
        if ($plain === '') {
            return null;
        }
        $live = $reasons->live();
        $own = [];
        foreach ($live as $key => $label) {
            if (self::plain($label) === $plain) {
                return $key;
            }
            // Un motivo propio: si el texto trae todas las palabras de su nombre.
            $words = array_filter(explode(' ', self::plain($label)), fn (string $w) => strlen($w) >= 4);
            if (! isset(LostReasons::BUILT_IN[$key]) && $words !== [] && array_diff($words, explode(' ', $plain)) === []) {
                $own[] = $key;
            }
        }
        if ($own !== []) {
            return count($own) === 1 ? $own[0] : null;
        }
        $left = ' '.(string) preg_replace('/\bno (?:es|era|le parecio|esta|estaba) (?:tan |muy )?(?:car|costos)[oa]s?\b/', ' ', $plain).' ';
        $found = [];
        foreach (self::PATTERNS as [$key, $pattern]) {
            $left = (string) preg_replace('/\b(?:'.$pattern.')\b/', ' ', $left, -1, $times);
            if ($times > 0) {
                $found[$key] = true;
            }
        }
        $key = count($found) === 1 ? (string) array_key_first($found) : null;

        return $key !== null && isset($live[$key]) ? $key : null;
    }
}
