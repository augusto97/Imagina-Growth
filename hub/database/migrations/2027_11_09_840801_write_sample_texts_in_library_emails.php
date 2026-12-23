<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nueve correos de las automatizaciones de la biblioteca traían una guía para el negocio («Escribe aquí la historia de tu marca…») que
 * salía tal cual a sus clientes si prendía la automatización sin editarla (0.84.0). La biblioteca ya trae el texto listo; esto cambia
 * los que ya están instalados, y solo los que todavía tienen la guía: el que alguien escribió queda como está.
 *
 * Con la guía cambian también el asunto, el texto de al lado, el titular y la introducción que anunciaban lo que faltaba, si nadie los
 * tocó. Un mensaje de campaña no se cambia: la campaña ya no se deja enviar con un texto de muestra (`TemplateChecks`).
 */
return new class extends Migration
{
    private const NAME = "{{ contacto.nombre | default: 'Hola' }}";

    private const LOWER_NAME = "{{ contacto.nombre | default: 'hola' }}";

    public function up(): void
    {
        foreach (self::texts() as [$guide, $body, $columns, $parts]) {
            DB::table('templates')->where('channel', 'email')->whereNull('campaign_id')
                ->where(fn ($q) => $q->where('body_html', 'like', self::like($guide))->orWhere('body_mjml', 'like', self::like($guide)))
                ->orderBy('id')->select(['id', 'name', 'subject', 'preheader', 'body_mjml', 'body_html', 'editor_state'])
                ->chunkById(100, function ($rows) use ($guide, $body, $columns, $parts): void {
                    foreach ($rows as $row) {
                        $change = ['updated_at' => now()];
                        foreach ($columns as $column => [$old, $new]) {
                            if ($row->{$column} === $old) {
                                $change[$column] = $new;
                            }
                        }
                        foreach (['body_mjml', 'body_html', 'editor_state'] as $column) {
                            if (is_string($row->{$column}) && $row->{$column} !== '') {
                                $change[$column] = self::swap($row->{$column}, [$guide => $body] + $parts, $column === 'editor_state');
                            }
                        }
                        DB::table('templates')->where('id', $row->id)->update($change);
                    }
                });
        }
    }

    public function down(): void
    {
        // La guía no vuelve: era lo que no debía salir.
    }

    /**
     * Los textos dentro del correo: van entre etiquetas, así que un titular solo se cambia si es todo su bloque. En el proyecto del
     * editor (JSON) un texto puede tener las letras con tilde escapadas.
     *
     * @param  array<string, string>  $texts
     */
    private static function swap(string $source, array $texts, bool $json): string
    {
        foreach ($texts as $old => $new) {
            $source = str_replace($old, $new, $source);
            if ($json) {
                $source = str_replace(substr((string) json_encode($old), 1, -1), substr((string) json_encode($new), 1, -1), $source);
            }
        }

        return $source;
    }

    private static function like(string $text): string
    {
        return '%'.addcslashes($text, '%_\\').'%';
    }

    /**
     * [la guía, el texto listo, [columna => [antes, ahora]], [titular o introducción => ahora]].
     *
     * @return list<array{0: string, 1: string, 2: array<string, array{0: string, 1: string}>, 3: array<string, string>}>
     */
    private static function texts(): array
    {
        $name = self::NAME;
        $hello = self::LOWER_NAME;
        $service = "{{ lead.servicio | default: 'nuestros cursos' }}";

        return [
            [
                'Escribe aquí la historia de tu marca: cómo empezaron, qué los hace diferentes y por qué la gente vuelve. Las historias reales venden más que cualquier descuento.',
                'Elegimos con cuidado lo que vendemos, preparamos cada pedido y respondemos cuando nos escribes. Si tienes una pregunta sobre un producto, un envío o un cambio, responde este correo y te ayudamos.',
                [
                    'name' => ['Bienvenida · nuestra historia', 'Bienvenida · quiénes somos'],
                    'subject' => ['Así nació {{ tienda.nombre }}', 'Quiénes somos en {{ tienda.nombre }}'],
                    'preheader' => ['Te contamos quiénes somos y qué nos hace diferentes.', 'Cómo trabajamos y cómo escribirnos cuando nos necesites.'],
                ],
                ['Te contamos quiénes somos y qué nos hace diferentes.' => 'Cómo trabajamos y cómo escribirnos cuando nos necesites.'],
            ],
            [
                'Escribe aquí consejos de uso o cuidado de tus productos. Un buen consejo reduce las devoluciones y genera confianza.',
                'Revisa que todo haya llegado bien. Si algo no salió como esperabas o tienes una pregunta, responde este correo y lo solucionamos juntos.',
                ['preheader' => ['Algunos consejos para que lo disfrutes al máximo.', 'Estamos pendientes por si necesitas algo.']],
                ['Algunos consejos para que lo disfrutes al máximo.' => 'Estamos pendientes por si necesitas algo.'],
            ],
            [
                'Escribe aquí uno o dos casos de éxito: qué necesitaba el cliente, qué hicieron y el resultado. Las historias concretas convencen más que cualquier promesa.',
                'Responde este correo con lo que necesitas, o agenda una cita, y te contamos cómo lo resolvimos con otro cliente: qué hicimos, cuánto tomó y cómo quedó.',
                [
                    'name' => ['Nutrición · casos reales', 'Nutrición · cuéntanos tu caso'],
                    'subject' => ['Lo que lograron personas como tú', $name.', ¿nos cuentas tu caso?'],
                    'preheader' => ['Casos reales de clientes que estaban donde estás hoy.', 'Te mostramos uno parecido al tuyo, sin compromiso.'],
                ],
                [
                    'Casos reales de clientes que estaban donde estás hoy.' => 'Te mostramos uno parecido al tuyo, sin compromiso.',
                    'Casos reales, resultados reales' => 'Cuéntanos tu caso',
                    'te compartimos lo que logramos con clientes que tenían una necesidad parecida a la tuya.' => 'lo que más ayuda a decidir es ver cómo le fue a alguien con una necesidad parecida.',
                ],
            ],
            [
                'Escribe aquí los horarios, la duración, el valor y lo que incluye. Cuéntale también cómo es la clase de prueba: es la mejor forma de decidir.',
                'En la clase de prueba conoces al equipo, ves cómo trabajamos y resuelves tus dudas antes de inscribirte. Si prefieres, responde este correo y te enviamos los horarios, la duración y el valor.',
                [
                    'subject' => ['La información de '.$service, 'Sobre '.$service],
                    'preheader' => ['Horarios, metodología y cómo inscribirte.', 'La mejor forma de decidir es probar una clase.'],
                ],
                [
                    'Horarios, metodología y cómo inscribirte.' => 'La mejor forma de decidir es probar una clase.',
                    'Hola '.$hello.', esto es lo que necesitas saber' => 'Hola '.$hello.', conócenos en una clase de prueba',
                ],
            ],
            [
                'Escribe aquí dos o tres testimonios cortos con el nombre y lo que lograron.',
                'Ven a una clase, conoce a otros estudiantes y pregúntales lo que quieras. Si prefieres, responde este correo y te contamos cómo les ha ido.',
                [
                    'name' => ['Inscripciones · testimonios', 'Inscripciones · conoce a otros estudiantes'],
                    'subject' => ['Lo que dicen nuestros estudiantes', '¿Qué dicen quienes ya estudian con nosotros?'],
                    'preheader' => ['Historias de quienes ya dieron el paso.', 'Ven a una clase y pregúntales lo que quieras.'],
                ],
                [
                    'Historias de quienes ya dieron el paso.' => 'Ven a una clase y pregúntales lo que quieras.',
                    'Ellos ya dieron el paso' => 'Conoce a quienes ya dieron el paso',
                    'te compartimos lo que dicen quienes estudian con nosotros.' => 'la mejor forma de decidir es hablar con quien ya está adentro.',
                ],
            ],
            [
                'Describe aquí dos o tres propiedades similares (zona, área, precio) o enlaza tu catálogo.',
                'Cuéntanos qué es lo más importante para ti (la zona, el tamaño, el precio o la fecha para mudarte) y te enviamos las que mejor encajan. O míralas todas en nuestra página.',
                [
                    'subject' => ['Otras opciones parecidas a la que viste', '¿Buscamos otras opciones para ti?'],
                    'preheader' => ['Por si quieres comparar antes de decidir.', 'Dinos qué buscas y te enviamos las que mejor encajan.'],
                ],
                [
                    'Por si quieres comparar antes de decidir.' => 'Dinos qué buscas y te enviamos las que mejor encajan.',
                    'Opciones parecidas para comparar' => '¿Quieres comparar antes de decidir?',
                    'si estás comparando, estas opciones tienen características parecidas.' => 'además de la que viste, tenemos otras propiedades que te pueden gustar.',
                ],
            ],
            [
                'Escribe aquí la novedad: un servicio nuevo, otra forma de pago o un precio especial. Una razón concreta para volver a hablar.',
                'Si en ese momento no era lo indicado, puede que ahora sí. Cuéntanos qué cambió o qué te frenó (el precio, el tiempo, otra opción) y miramos juntos cómo ayudarte.',
                [
                    'name' => ['Lead perdido · novedad (correo)', 'Lead perdido · ¿retomamos? (correo)'],
                    'subject' => [$name.', tenemos novedades para ti', $name.', ¿todavía lo estás pensando?'],
                    'preheader' => ['Han cambiado cosas desde la última vez que hablamos.', 'Si quieres retomarlo, te ayudamos sin compromiso.'],
                ],
                [
                    'Han cambiado cosas desde la última vez que hablamos.' => 'Si quieres retomarlo, te ayudamos sin compromiso.',
                    'Han cambiado cosas desde la última vez' => '¿Retomamos la conversación?',
                ],
            ],
            [' Escribe aquí los próximos pasos concretos de tu servicio.', '', [], []],
            [
                'Escribe aquí la razón para volver: un servicio nuevo, una revisión de cortesía o un beneficio para clientes que ya nos conocen.',
                'Si tienes algo pendiente, o simplemente quieres retomar, elige el día y la hora que mejor te queden. Si prefieres que te recomendemos por dónde empezar, responde este correo.',
                [
                    'name' => ['Reactivación · una razón para volver (correo)', 'Reactivación · te esperamos (correo)'],
                    'preheader' => ['Tenemos algo pensado para ti.', 'Cuando quieras volver, te esperamos.'],
                ],
                ['Tenemos algo pensado para ti.' => 'Cuando quieras volver, te esperamos.'],
            ],
        ];
    }
};
