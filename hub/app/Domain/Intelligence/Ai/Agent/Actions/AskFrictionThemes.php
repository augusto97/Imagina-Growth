<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Intelligence\Ai\Agent\Data\FrictionSignal;
use App\Domain\Intelligence\Ai\Agent\Data\FrictionTheme;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\FrictionWords;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Le pide a la IA que junte por asunto los chats en los que se quedó sin respuesta (0.89.0, función `agent_frictions`, económica): qué va con qué
 * y un nombre corto. **No cuenta nada** (eso lo hace `AgentFrictions`), y lo que escribe solo entra si no trae datos de nadie ni cifras que no
 * estén en esos chats. Comparte el tope de llamadas al día con lo demás que aprende el agente.
 */
final class AskFrictionThemes
{
    public const FEATURE = 'agent_frictions';

    private const NAME_CHARS = 60;

    /** Un nombre hecho solo de estas palabras no dice nada. */
    private const EMPTY_NAMES = ['otra', 'otro', 'vario', 'varia', 'gener', 'tema', 'asunt', 'divers', 'diver', 'comun', 'detal', 'cosa', 'conte', 'respo', 'ayuda', 'servi', 'produ', 'client'];

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers) {}

    public function available(string $workspaceId): bool
    {
        return AgentSettings::current($workspaceId)->enabled && $this->ai->available($workspaceId);
    }

    /**
     * Los asuntos con sus chats y en cuáles el equipo ya respondió, los turnos que no son de algo que le falte saber y los que no encajaron; null si no
     * pudo (apagada, sin saldo, por el tope del día o respondió algo que no sirve).
     *
     * @param  array<string, FrictionTheme>  $themes  los asuntos que ya hay, por código
     * @param  list<FrictionSignal>  $signals
     * @return array{found: list<array{code: string, theme: FrictionTheme, answered: list<string>}>, nothing: list<string>, left: list<string>}|null
     */
    public function handle(Workspace $workspace, array $themes, array $signals): ?array
    {
        $json = $this->ask($workspace, $themes, $signals);
        if ($json === null) {
            return null;
        }
        $left = [];
        foreach ($signals as $i => $signal) {
            $left['s'.($i + 1)] = $signal;
        }
        $found = [];
        foreach ($json['asuntos'] as $row) {
            if (! is_array($row)) {
                continue;
            }
            // Un chat va en un solo asunto: el primero que lo nombra.
            $own = array_intersect_key($left, array_flip(self::codes($row['senales'] ?? null)));
            $left = array_diff_key($left, $own);
            if ($own === []) {
                continue;
            }
            $facts = array_values(array_map(fn (FrictionSignal $s): string => $s->line(''), $own));
            $theme = new FrictionTheme(null, $this->name((string) ($row['nombre'] ?? ''), $facts), $this->text((string) ($row['pregunta'] ?? ''), $facts, AgentQuestion::MAX_CHARS),
                $this->text((string) ($row['situacion'] ?? ''), $facts, 300), self::target($row));
            $theme->add(array_values($own));
            $answered = array_intersect_key($own, array_flip(self::codes($row['respondidas'] ?? null)));
            $found[] = ['code' => self::codes([$row['codigo'] ?? ''])[0], 'theme' => $theme, 'answered' => array_values(array_map(fn (FrictionSignal $s): string => $s->turn, $answered))];
        }
        $nothing = array_intersect_key($left, array_flip(self::codes($json['ajenas'] ?? null)));
        $turns = fn (array $list): array => array_values(array_map(fn (FrictionSignal $s): string => $s->turn, $list));

        return ['found' => $found, 'nothing' => $turns($nothing), 'left' => $turns(array_diff_key($left, $nothing))];
    }

    /**
     * @param  array<string, FrictionTheme>  $themes
     * @param  list<FrictionSignal>  $signals
     * @return array{asuntos: array<mixed>, ajenas?: mixed}|null
     */
    private function ask(Workspace $workspace, array $themes, array $signals): ?array
    {
        $key = 'igr-agent:learning:'.$workspace->id.':'.now()->format('Ymd');
        Cache::add($key, 0, 90000);
        if ((int) Cache::increment($key) > (int) config('igr-ai.learning.daily_calls', 60)) {
            return null;
        }
        $known = [];
        foreach ($themes as $code => $theme) {
            $about = mb_substr($theme->situation !== '' ? $theme->situation : $theme->text, 0, 160);
            $known[] = '['.$code.'] '.($theme->name !== '' ? $theme->name : '(sin nombre)').($about !== '' ? ' — '.$about : '');
        }
        $prompt = 'Negocio: '.PiiScrubber::scrub($workspace->name).($workspace->vertical ? ' ('.$workspace->vertical.')' : '')
            ."\n\nAsuntos que ya tienes:\n".($known !== [] ? implode("\n", $known) : '(ninguno)')
            ."\n\nChats en los que te quedaste sin respuesta:\n".implode("\n", array_map(fn (FrictionSignal $s, int $i): string => $s->line('s'.($i + 1)), $signals, array_keys($signals)));
        try {
            $result = $this->ai->generate(AiRequest::ask($workspace->id, self::FEATURE, self::system(), $prompt, self::schema()));
        } catch (AiUnavailable) {
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return ! $result->refused() && is_array($result->json) && is_array($result->json['asuntos'] ?? null) ? $result->json : null;
    }

    public static function system(): string
    {
        return <<<'TXT'
Eres el asistente con IA que atiende por chat a los clientes de un negocio de Latinoamérica. Te muestro chats en los que no supiste qué responder. Júntalos por asunto: los que se resuelven con la misma respuesta del negocio. No los cuentes: eso lo hace el sistema.

Reglas:
- Dos asuntos distintos van separados aunque compartan palabras: cuánto cuesta el envío y cuánto se demora son dos. Ante la duda, sepáralos.
- Si un chat es de un asunto que ya tienes, usa su código ([t1], [n1]…) en codigo y no lo repitas como nuevo. Si es nuevo, deja codigo vacío.
- Cada chat va en un solo asunto. Lo que no encaja en nada, no lo pongas en ninguna lista.

Cada asunto tiene:
- nombre: de 2 a 7 palabras, en minúscula y sin punto, que completan la frase «la IA no sabe…» hablándole de tú al dueño: «tus tiempos de entrega», «si envías a otras ciudades», «qué garantía das». Concreto: nunca «otras preguntas» ni «información general». Sin cifras, nombres, correos ni teléfonos.
- pregunta: lo que le preguntarías al dueño, corta, clara y en primera persona («Varios clientes preguntan cuánto se demora la entrega. ¿Qué les digo?»), hasta 250 caracteres y sin decir cuántas veces te lo preguntaron.
- situacion: la pregunta como la haría un cliente («¿Cuánto se demora el envío?»).
- guardar_en: «faq» si es un dato que responde una pregunta; «ficha» si va en la ficha del negocio, con campo_ficha: about, offer, shipping, hours, contact, payment_methods o returns. Si no, campo_ficha vacío.
- senales: los códigos de sus chats (s1, s2…).
- respondidas: de esos, los que el equipo respondió con algo que le sirve a cualquier cliente que pregunte lo mismo, no algo de un pedido, una cita o una persona.

ajenas: los códigos de los chats que no son de algo que te falte saber: un asunto de una sola persona (su pedido, su cita, su queja), un saludo, algo que sí respondiste bien o que no se entiende.
TXT;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $codes = ['type' => 'array', 'items' => ['type' => 'string']];

        return [
            'type' => 'object',
            'properties' => [
                'asuntos' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'codigo' => ['type' => 'string'], 'nombre' => ['type' => 'string'], 'pregunta' => ['type' => 'string'], 'situacion' => ['type' => 'string'],
                        'guardar_en' => ['type' => 'string', 'enum' => ['faq', 'ficha']], 'campo_ficha' => ['type' => 'string'], 'senales' => $codes, 'respondidas' => $codes,
                    ],
                    'required' => ['codigo', 'nombre', 'pregunta', 'situacion', 'guardar_en', 'campo_ficha', 'senales', 'respondidas'],
                    'additionalProperties' => false,
                ]],
                'ajenas' => $codes,
            ],
            'required' => ['asuntos', 'ajenas'],
            'additionalProperties' => false,
        ];
    }

    /**
     * El nombre del asunto, si se puede mostrar: corto, que diga algo, sin datos de nadie y sin cifras que no estén en los chats.
     *
     * @param  list<string>  $facts
     */
    private function name(string $name, array $facts): string
    {
        $name = rtrim($this->text($name, $facts, self::NAME_CHARS), " .:;,¿?¡!»\"'");
        $name = trim((string) preg_replace('/^(?:la\s+ia\s+)?no\s+sab\w+\s+|^[«"\'¿¡\s]+/iu', '', $name));
        $says = array_filter(FrictionWords::stems($name), fn (string $stem): bool => ! in_array($stem, self::EMPTY_NAMES, true));
        if ($says === [] || str_contains($name, '[')) {
            return '';
        }
        $second = mb_substr($name, 1, 1);

        // «Tus tiempos» va dentro de una frase; una sigla («IVA») se queda como está.
        return preg_match('/\p{Lu}/u', $second) === 1 ? $name : mb_strtolower(mb_substr($name, 0, 1)).mb_substr($name, 1);
    }

    /**
     * Un texto de la IA, o vacío si trae datos de alguien, una cifra que nadie dijo o es más largo de lo que cabe.
     *
     * @param  list<string>  $facts
     */
    private function text(string $text, array $facts, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' || mb_strlen($text) > $max || PiiScrubber::scrub($text) !== $text || str_contains($text, '[nombre]') || ! $this->numbers->exact($text, $facts)->ok() ? '' : $text;
    }

    /** @param array<string, mixed> $row */
    private static function target(array $row): string
    {
        $field = (string) ($row['campo_ficha'] ?? '');

        return ($row['guardar_en'] ?? '') === 'ficha' && in_array($field, AgentSettings::PROFILE_KEYS, true) ? 'profile:'.$field : 'faq';
    }

    /** @return list<string> */
    private static function codes(mixed $codes): array
    {
        return array_values(array_map(fn (mixed $c): string => strtolower(trim(is_scalar($c) ? (string) $c : '', " []\t\n")), is_array($codes) ? $codes : []));
    }
}
