<?php

use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Messaging\Comments\Models\CommentAiStyle;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/*
 * 0.86.0 «La IA en los comentarios, con su propia configuración» (docs/diseno/comentarios-ia.md): `CommentStyle` es la única
 * forma de cómo habla en redes, qué contesta en público según el comentario, lo que evita y los ejemplos.
 */

it('sin guardar nada, habla como hoy: cercano, corto, un emoji como mucho, invita en el precio y da el dato en lo demás', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    $style = app(CurrentWorkspace::class)->run($ws, fn () => CommentStyle::of($ws->id));

    expect($style)->toBe(CommentStyle::normalize([]))->toBe([
        'tone' => 'warm', 'linkedin_formal' => true, 'address' => 'auto', 'length' => 'short', 'emojis' => 'few', 'signature' => '',
        'actions' => ['price' => 'invite', 'buy' => 'invite', 'info' => 'answer', 'availability' => 'answer', 'praise' => 'answer', 'other' => 'answer'],
        'topics' => [], 'topic_action' => 'team', 'banned' => [], 'examples' => [], 'use_knowledge' => true,
    ]);
});

it('limpia lo que llega: solo lo que existe, sin repetir y con topes', function () {
    $style = CommentStyle::normalize([
        'tone' => 'sarcástico', 'linkedin_formal' => false, 'address' => 'usted', 'length' => 'eterno', 'emojis' => 'some',
        'signature' => "  — Equipo\n de  soporte y ventas nacionales  ",
        'actions' => ['price' => 'answer', 'buy' => 'gritar', 'info' => 'none', 'praise' => 'invite', 'other' => 'team', 'complaint' => 'answer', 'spam' => 'answer'],
        'topics' => [' Política  o religión ', 'politica o RELIGION', '', 7, str_repeat('t', 61), 'La competencia'],
        'topic_action' => 'invite',
        'banned' => ['barato', 'BARATO', ' Tranqui ', '', '🙏', '🙏', str_repeat('b', 31)],
        'examples' => [
            ['id' => 'ej1a', 'comment' => ' ¿Tienen sede? ', 'reply' => '¡Claro! Te esperamos.'],
            ['comment' => 'Sin respuesta', 'reply' => '  '], 'nada',
            ['id' => 'ej1a', 'comment' => str_repeat('c', 400), 'reply' => str_repeat('r', 600)],
        ],
        'use_knowledge' => false, 'otra' => 'cosa',
    ]);

    expect($style['tone'])->toBe('warm')->and($style['length'])->toBe('short')->and($style['address'])->toBe('usted')->and($style['emojis'])->toBe('some')
        ->and($style['linkedin_formal'])->toBeFalse()->and($style['use_knowledge'])->toBeFalse()->and($style)->not->toHaveKey('otra')
        ->and($style['signature'])->toBe('— Equipo de soporte y ventas n')
        // A un elogio no se le «invita» y una queja o el spam no se eligen.
        ->and($style['actions'])->toBe(['price' => 'answer', 'buy' => 'invite', 'info' => 'none', 'availability' => 'answer', 'praise' => 'answer', 'other' => 'team'])
        ->and($style['topics'])->toBe(['Política o religión', 'La competencia'])->and($style['topic_action'])->toBe('invite')
        ->and($style['banned'])->toBe(['barato', 'Tranqui', '🙏'])
        ->and($style['examples'])->toHaveCount(2)
        ->and($style['examples'][0])->toBe(['id' => 'ej1a', 'comment' => '¿Tienen sede?', 'reply' => '¡Claro! Te esperamos.'])
        ->and(mb_strlen($style['examples'][1]['comment']))->toBe(CommentStyle::EXAMPLE_COMMENT_MAX)->and(mb_strlen($style['examples'][1]['reply']))->toBe(CommentStyle::EXAMPLE_REPLY_MAX)
        // Cada ejemplo con su propia clave: la pantalla los edita y los quita por ella.
        ->and($style['examples'][1]['id'])->toMatch('/^[a-z0-9]{8}$/');

    $many = CommentStyle::normalize([
        'topics' => array_map(fn (int $n) => "Tema {$n}", range(1, 15)), 'banned' => array_map(fn (int $n) => "palabra{$n}", range(1, 30)),
        'examples' => array_map(fn (int $n) => ['comment' => "Pregunta {$n}", 'reply' => 'Respuesta'], range(1, 20)),
    ]);
    expect($many['topics'])->toHaveCount(CommentStyle::TOPICS_MAX)->and($many['banned'])->toHaveCount(CommentStyle::BANNED_MAX)
        ->and($many['examples'])->toHaveCount(CommentStyle::EXAMPLES_MAX)
        // Normalizar dos veces da lo mismo (también las claves de los ejemplos).
        ->and(CommentStyle::normalize($many))->toBe($many);
});

it('no guarda el correo ni el teléfono de quien comentó en un ejemplo; lo que responde el negocio queda como lo escribió', function () {
    $examples = CommentStyle::normalize(['examples' => [
        ['id' => 'ej1a', 'comment' => 'Me interesa, mi número es 300 765 4321 o ana@ejemplo.com', 'reply' => '¡Hola! Escríbenos al 300 123 4567.'],
    ]])['examples'];

    expect($examples)->toBe([['id' => 'ej1a', 'comment' => 'Me interesa, mi número es [teléfono] o [correo]', 'reply' => '¡Hola! Escríbenos al 300 123 4567.']]);
});

it('dice qué hacer en público con cada clase; una queja siempre es del equipo y el spam no se contesta', function () {
    $style = CommentStyle::normalize(['actions' => ['price' => 'answer', 'praise' => 'none', 'other' => 'team']]);

    expect(array_map(fn (string $intent) => CommentStyle::actionFor($style, $intent), ['price', 'buy', 'availability', 'praise', 'other', 'complaint', 'spam', 'rara']))
        ->toBe(['answer', 'invite', 'answer', 'none', 'team', 'team', 'none', 'team']);
});

it('se guarda una por negocio y cifrada: los ejemplos los escribe la gente', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    $save = fn () => app(CurrentWorkspace::class)->run($ws, fn () => CommentAiStyle::query()->create([
        'workspace_id' => $ws->id, 'settings' => CommentStyle::normalize(['tone' => 'direct', 'examples' => [['comment' => '¿Abren los domingos?', 'reply' => 'Sí, te esperamos.']]]),
    ]));
    $row = $save();

    expect($row->publicId())->toStartWith('cas_')
        ->and(app(CurrentWorkspace::class)->run($ws, fn () => CommentStyle::of($ws->id)['tone']))->toBe('direct')
        ->and((string) DB::table('comment_ai_styles')->where('id', $row->id)->value('settings'))->not->toContain('domingos')
        ->and($save)->toThrow(UniqueConstraintViolationException::class);
});
