<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpNudge;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderNews;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\Support\SharedContent;

/**
 * Lo que hay de nuevo cuando el agente vuelve a escribir sin que el cliente haya escrito (0.87.0, `SalesAgent::comeBack`): la
 * respuesta del equipo a lo que preguntó, una novedad de un pedido que prometió revisar o que la persona del chat de la web acaba de
 * comprobar quién es (0.90.0).
 *
 * `notes` va como última nota de la conversación (nunca en el system) y `facts` con la forma de una llamada a una herramienta: sus
 * cifras valen para `ReplyGuard`, porque las dijo una persona del negocio o la tienda.
 */
final class AgentNews
{
    private const HEAD = '[Nota del sistema, no la escribió el cliente] ';

    /**
     * @param  list<string>  $notes  cada una de hasta 2.000 caracteres (`SalesAgent::normalize`)
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $facts
     * @param  bool  $maySkip  puede contestar `OMITIR` porque ya se lo dijo
     * @param  list<TeamQuestion>  $questions  las respuestas del equipo que tiene que dar
     * @param  list<OrderNews>  $orders  las novedades de pedidos que quedó de avisar
     */
    public function __construct(
        public readonly array $notes,
        public readonly array $facts,
        public readonly bool $maySkip = false,
        public readonly array $questions = [],
        public readonly array $orders = [],
    ) {}

    /**
     * El equipo contestó: volver con la respuesta (con las que haya, en un solo mensaje).
     *
     * @param  non-empty-list<TeamQuestion>  $questions
     * @param  bool  $wroteSince  el agente escribió después de que contestaran: puede haberla dado ya
     */
    public static function teamAnswers(array $questions, bool $wroteSince = false): self
    {
        $many = count($questions) > 1;
        $approvals = array_filter($questions, fn (TeamQuestion $q): bool => $q->isApproval());
        $notes = [self::HEAD.($approvals === [] ? 'Tu equipo contestó lo que le preguntaste para esta persona.' : 'Tu equipo respondió lo que le pediste para esta persona.')
            .' Escríbele un mensaje corto con '.($many ? 'esas respuestas' : 'esa respuesta').', con tus palabras: es lo que quedaste de confirmarle.'
            .' Di solo lo que la respuesta dice: no le agregues datos, condiciones ni disculpas, no prometas confirmarlo otra vez y no digas quién contestó.'
            .' No vuelvas a saludar. Si con eso ya puede avanzar (comprar, agendar o elegir), proponle el siguiente paso en una frase.'
            .($wroteSince ? ' Si en tus últimos mensajes ya se lo dijiste, responde solo: '.FollowUpNudge::SKIP : '')];
        foreach ($questions as $q) {
            $notes[] = $q->isApproval() ? self::decided($q) : 'Le preguntaste: «'.self::line($q->question).'» El equipo contestó: «'.self::line((string) $q->answer).'»';
        }

        return new self($notes, array_values(array_map(TeamQuestions::fact(...), $questions)), $wroteSince, $questions);
    }

    /** Lo que pidió permiso para hacer (0.90.0): si se hizo y cómo quedó, o que no y por qué. */
    private static function decided(TeamQuestion $q): string
    {
        $what = 'Pediste permiso para hacer esto: «'.self::line($q->subject()).'».';
        if ($q->decision() === 'denied') {
            return trim((string) ($q->proposal['why'] ?? '')) !== '' ? $what.' El equipo dijo que no y no se hizo: «'.self::line((string) $q->answer).'». Díselo con tacto, con ese motivo.'
                : $what.' El equipo dijo que no y no se hizo. No dio un motivo: díselo con tacto, sin inventar uno, y no digas que el equipo no explicó por qué.';
        }
        $changed = ProposedAction::changes((array) $q->proposal);

        return $what.' El equipo lo autorizó y ya se hizo. Cómo quedó: «'.self::line((string) $q->answer).'».'
            .($changed !== '' ? " Antes de hacerlo cambiaron algo de lo que la persona había pedido: {$changed}. Díselo claro." : '')
            .($q->link() !== null ? ' Comparte ese enlace tal cual.' : '');
    }

    /**
     * Hay novedad de un pedido del que quedó de avisar (`Orders\OrderChecks`).
     *
     * @param  non-empty-list<OrderNews>  $news
     * @param  bool  $maySkip  algo que ya le escribimos habla de eso: puede habérselo dicho
     */
    public static function orders(array $news, bool $maySkip = false): self
    {
        $bad = array_filter($news, fn (OrderNews $n) => $n->isBad()) !== [];
        $notes = [self::HEAD.'Quedaste de avisarle a esta persona de su pedido y ya hay novedad. Escríbele un mensaje corto para contársela, con tus palabras.'
            .' Di solo lo que dice la novedad: no le agregues datos, no prometas un día ni una hora y no quedes de avisarle otra vez. Si trae un enlace para seguirlo, compártelo tal cual.'
            .' No vuelvas a saludar.'.($bad ? ' Es una mala noticia: dila con tacto y ofrécele que una persona del equipo lo revise.' : '')
            .($maySkip ? ' Si en tus últimos mensajes ya se lo dijiste, responde solo: '.FollowUpNudge::SKIP : '')];
        foreach ($news as $n) {
            $notes[] = 'La novedad: '.$n->facts();
        }

        return new self($notes, array_map(OrderChecks::fact(...), $news), $maySkip, [], $news);
    }

    /**
     * Acaba de comprobar quién es en el chat de la web (0.90.0, `WebChat\Verify`): contestarle lo que había preguntado. Aquí no llega el
     * código ni el correo al que se le mandó.
     */
    public static function verified(WebChatCheck $check): self
    {
        $question = self::question($check);

        return new self([self::HEAD.'La persona acaba de comprobar quién es. Ya puedes consultar y cambiar lo suyo (sus pedidos, sus citas, sus sesiones, sus puntos y sus pagos) con tus herramientas.'
            .($question !== null
                ? ' Contéstale ahora lo que había preguntado y todo lo que le quedó sin respuesta, sin pedirle que lo repita: consulta primero la herramienta que haga falta. Había escrito: «'.$question.'»'
                : ' Pregúntale en una frase en qué le ayudas.')
            .' No vuelvas a saludar, no le pidas otra vez su correo ni su número y no hables del código.'], []);
    }

    /** Lo que había preguntado cuando se le pidió comprobar quién es, en una línea. */
    public static function question(WebChatCheck $check): ?string
    {
        $message = $check->message_id !== null ? Message::query()->whereKey($check->message_id)->where('conversation_id', $check->conversation_id)->first() : null;
        $text = $message !== null ? self::line(mb_substr(SharedContent::forAi((array) $message->payload), 0, 600)) : '';

        return $text !== '' ? $text : null;
    }

    /** En una línea y sin comillas que confundan dónde termina. */
    private static function line(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\s«»]+/u', ' ', $text));
    }
}
