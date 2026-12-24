<?php

use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Intelligence\Ai\Agent\Actions\AnswerAgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Onboarding\Kits\KitAnswers;
use App\Domain\Workspaces\Support\BusinessHours;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Kits\Support\KitWorld;

uses(KitWorld::class);

/*
 * «Completa estos 7 datos» (0.89.0, docs/diseno/se-mantiene-solo.md §5.1): lo que ya se sabe no se vuelve a preguntar, lo que se
 * escribe llena todos los textos y lo que cambia se pone al día solo donde nadie lo tocó.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    $this->kitWorld();
});

/** @return array<string, array{value: string, source: string|null, note: string|null}> */
function kitBlanks($test): array
{
    return array_map(fn (array $b): array => ['value' => $b['value'], 'source' => $b['source'], 'note' => $b['note']], array_column($test->previewKit()['blanks'], null, 'key'));
}

it('no vuelve a preguntar lo que ya dice la ficha, el horario o los datos del negocio', function () {
    $this->ws->forceFill(['settings' => ['business_hours' => BusinessHours::DEFAULT, 'business_profile' => ['address' => 'Carrera 7 # 12-30']] + (array) $this->ws->settings])->save();
    $this->inWs(fn () => AgentSettings::current($this->ws->id)->fill(['workspace_id' => $this->ws->id, 'profile' => [
        'payment_methods' => 'Efectivo y tarjeta', 'offer' => "Hacemos de todo.\nPrecios desde: limpieza desde 80 mil", 'returns' => 'Avisa [cuántas horas] antes',
    ]])->save());
    $blanks = kitBlanks($this);

    expect($blanks['pagos'])->toBe(['value' => 'Efectivo y tarjeta', 'source' => 'profile', 'note' => null])
        // De una parte con varios datos sirve el renglón que lo dice; si no, se muestra lo que ya hay.
        ->and($blanks['precios'])->toBe(['value' => 'limpieza desde 80 mil', 'source' => 'profile', 'note' => null])
        ->and($blanks['primera_cita'])->toMatchArray(['value' => '', 'source' => null])->and($blanks['primera_cita']['note'])->toContain('Hacemos de todo.')
        // Un texto con un espacio sin llenar no es una respuesta.
        ->and($blanks['cancelaciones'])->toMatchArray(['value' => '', 'source' => null])
        ->and($blanks['direccion']['value'])->toContain('Carrera 7')->and($blanks['direccion']['source'])->toBe('business')
        ->and($blanks['horario'])->toMatchArray(['source' => 'hours'])->and($blanks['horario']['value'])->toStartWith('Lunes a viernes de 8:00 a 18:00');

    // El horario de «Tu negocio» manda: ya lo usa el agente, así que no se copia en la ficha.
    $this->applyKit(['horario' => 'Otro']);
    expect($this->agentDraft()->profileTexts())->not->toHaveKey('hours')->toMatchArray(['payment_methods' => 'Efectivo y tarjeta'])
        ->and($this->inWs(fn () => QuickReply::query()->where('shortcut', 'llegar')->value('body')))->toContain('Lunes a viernes de 8:00 a 18:00')->toContain('Carrera 7');
});

it('al completar un dato después, entra lo que lo esperaba y la pregunta queda respondida', function () {
    $this->applyKit();
    $hash = AgentLessons::hash('¿Cómo se puede pagar? ¿Das facilidades en tratamientos largos?');
    expect($this->inWs(fn () => AgentQuestion::query()->where('question_hash', $hash)->value('status')))->toBe('pending')->and($this->states('quick_replies')['Formas de pago'])->toBe('waiting');

    $result = $this->applyKit(['pagos' => 'Efectivo y transferencia']);
    expect($result['done']['quick_replies'])->toMatchArray(['added' => 1])->and($result['done']['faqs']['added'])->toBe(1);
    $this->inWs(function () use ($hash) {
        $question = AgentQuestion::query()->where('question_hash', $hash)->sole();
        expect($question->status)->toBe('answered')->and($question->answer)->toBe('Efectivo y transferencia')
            ->and(QuickReply::query()->where('shortcut', 'pagos')->value('body'))->toBe('Puedes pagar así: Efectivo y transferencia. ¿Te ayudo a separar tu cita?');
    });
});

it('lo que se responde con toques queda bien escrito en la ficha y en las respuestas', function () {
    $this->applyKit(['pagos' => 'efectivo, tarjeta débito y transferencia']);
    expect($this->agentDraft()->profileTexts()['payment_methods'])->toBe('Efectivo, tarjeta débito y transferencia')
        ->and($this->inWs(fn () => QuickReply::query()->where('shortcut', 'pagos')->value('body')))->toStartWith('Puedes pagar así: efectivo, tarjeta débito y transferencia.')
        // Al volver se ve como se dejó: los toques siguen marcados.
        ->and(kitBlanks($this)['pagos'])->toMatchArray(['value' => 'efectivo, tarjeta débito y transferencia', 'source' => 'typed']);
});

it('lo que respondió en «Por revisar» también cuenta', function () {
    $this->applyKit();
    $this->inWs(function () {
        $question = AgentQuestion::query()->where('question_hash', AgentLessons::hash($this->kit()->blank('seguros')['question']))->sole();
        app(AnswerAgentQuestion::class)->answer($this->ws, $question, 'Solo particular', 'profile', null, 'other', $this->owner->id);
    });
    expect(kitBlanks($this)['seguros']['value'])->toBe('Solo particular');
    $this->applyKit();
    $asked = collect($this->kit()->faqs)->first(fn (array $f): bool => str_contains((string) $f['answer'], '[seguros]'))['question'];
    expect($this->inWs(fn () => KnowledgeSource::query()->where('question', $asked)->value('body')))->toStartWith('Así trabajamos: Solo particular.');
});

it('responder en «Por revisar» no borra del borrador lo que ya había escrito', function () {
    $this->applyKit(['primera_cita' => self::DENTAL['primera_cita']]);
    $this->inWs(function () {
        $question = AgentQuestion::query()->where('question_hash', AgentLessons::hash('¿Qué tratamientos haces y desde qué precio?'))->sole();
        app(AnswerAgentQuestion::class)->answer($this->ws, $question, 'Limpieza desde 90 mil', 'profile', null, 'offer', $this->owner->id);
    });
    // La respuesta se publica en el momento; en el borrador se suma a lo del oficio, que todavía espera.
    expect($this->agentLive()->profileTexts()['offer'])->toBe('Limpieza desde 90 mil')
        ->and($this->agentDraft()->profileTexts()['offer'])->toBe('Cómo es la primera cita: '.self::DENTAL['primera_cita']."\nLimpieza desde 90 mil")
        ->and(kitBlanks($this)['precios'])->toMatchArray(['value' => 'Limpieza desde 90 mil', 'source' => 'question']);
});

it('un dato que cambia pone al día lo que nadie tocó, y respeta lo que el negocio editó', function () {
    $this->applyKit(self::DENTAL);
    $this->inWs(fn () => QuickReply::query()->where('shortcut', 'llegar')->sole()->forceFill(['body' => 'Estamos en la plaza, te esperamos'])->save());
    expect($this->states('quick_replies')['Dirección y horario'])->toBe('have');

    $shown = ['direccion' => self::DENTAL['direccion'], 'precios' => 'Limpieza desde 90 mil; Blanqueamiento desde 400 mil.'];
    $this->applyKit(['direccion' => 'Avenida 5 número 8', 'precios' => 'Limpieza desde 100 mil'], null, 'clinica_dental', $shown);
    $this->inWs(function () {
        expect(QuickReply::query()->where('shortcut', 'llegar')->value('body'))->toBe('Estamos en la plaza, te esperamos')
            ->and(KnowledgeSource::query()->where('question', '¿Cuánto cuesta una limpieza?')->value('body'))->toStartWith('Estos son nuestros precios: Limpieza desde 100 mil.');
    });
    $profile = $this->agentDraft()->profileTexts();
    expect($profile['contact'])->toBe('Avenida 5 número 8')->and($profile['offer'])->toBe("Cómo es la primera cita: Es una valoración, dura media hora y entregan el plan\nPrecios desde: Limpieza desde 100 mil");
});

it('un dato que se borra se lleva lo que lo decía', function () {
    $this->applyKit(self::DENTAL);
    $this->applyKit(['cancelaciones' => '']);
    expect($this->agentDraft()->profileTexts())->not->toHaveKey('returns')->and($this->states('quick_replies')['Cambiar la cita'])->toBe('waiting')
        ->and($this->inWs(fn () => QuickReply::query()->where('shortcut', 'cambiar-cita')->exists()))->toBeFalse()
        ->and($this->inWs(fn () => AgentQuestion::query()->where('question_hash', AgentLessons::hash('¿Con cuánta anticipación se cambia o se cancela una cita?'))->value('status')))->toBe('pending');
});

it('nunca reemplaza un texto de la ficha que la persona no vio completo', function () {
    $this->inWs(fn () => AgentSettings::current($this->ws->id)->fill(['workspace_id' => $this->ws->id, 'profile' => ['payment_methods' => 'Efectivo y tarjeta']])->save());
    // Otra persona lo cambió en el estudio mientras esta pantalla seguía abierta: lo suyo se queda y lo nuevo se suma.
    $this->applyKit(['pagos' => 'Solo transferencia'], null, 'clinica_dental', ['pagos' => 'Efectivo']);
    expect($this->agentDraft()->profileTexts()['payment_methods'])->toBe("Efectivo y tarjeta\nSolo transferencia");
    $this->undoKit();
    expect($this->agentDraft()->profileTexts()['payment_methods'])->toBe('Efectivo y tarjeta');

    // Si la vio completa y la reescribió aquí, manda lo que escribió; deshacer le devuelve la de antes.
    $this->applyKit(['pagos' => 'Solo transferencia'], null, 'clinica_dental', ['pagos' => 'Efectivo y tarjeta']);
    expect($this->agentDraft()->profileTexts()['payment_methods'])->toBe('Solo transferencia');
    $this->undoKit();
    expect($this->agentDraft()->profileTexts()['payment_methods'])->toBe('Efectivo y tarjeta');
});

it('un contacto que no es una dirección no se usa como dirección, y lo del oficio se distingue de lo que ya había', function (string $contact, bool $address) {
    $this->inWs(fn () => AgentSettings::current($this->ws->id)->fill(['workspace_id' => $this->ws->id, 'profile' => ['contact' => $contact]])->save());
    expect(kitBlanks($this)['direccion'])->toBe($address ? ['value' => $contact, 'source' => 'profile', 'note' => null] : ['value' => '', 'source' => null, 'note' => $contact]);
    if ($address) {
        return;
    }

    $this->applyKit(['direccion' => 'Calle 10 número 20', 'horario' => 'Lunes a viernes']);
    // Lo suyo se queda en la ficha, pero a quien pregunta dónde quedan se le dice la dirección y nada más.
    expect($this->agentDraft()->profileTexts()['contact'])->toBe($contact."\nCalle 10 número 20")
        ->and(kitBlanks($this)['direccion'])->toBe(['value' => 'Calle 10 número 20', 'source' => 'typed', 'note' => null])
        ->and($this->states('quick_replies')['Dirección y horario'])->toBe('have');
    $this->applyKit(['direccion' => 'Avenida 5 número 8'], null, 'clinica_dental', ['direccion' => 'Calle 10 número 20']);
    expect($this->agentDraft()->profileTexts()['contact'])->toBe($contact."\nAvenida 5 número 8")
        ->and($this->inWs(fn () => QuickReply::query()->where('shortcut', 'llegar')->value('body')))->not->toContain('300 123')->toContain('Avenida 5 número 8');
})->with([
    'solo un teléfono' => ['WhatsApp +57 300 123 4567.', false], 'un correo y las redes' => ['Escríbenos a hola@clinica.co o en Instagram, estamos en línea', false],
    'una calle' => ['Calle 45 # 12-30, segundo piso', true], 'una referencia' => ['Frente al parque principal. WhatsApp 300 123 4567', true],
]);

it('limpia lo que escribe la persona para que no parezca un espacio ni una variable', function () {
    expect(KitAnswers::clean("  Calle [5]  \r\n\r\n  {{ contacto.nombre }} {% if %}  "))->toBe("Calle (5)\n( contacto.nombre ) ( if )")
        ->and(mb_strlen(KitAnswers::clean(str_repeat('a ', 900))))->toBeLessThanOrEqual(KitAnswers::MAX);
});
