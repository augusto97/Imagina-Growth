<?php

declare(strict_types=1);

use App\Domain\Inbox\Understanding\Voice\VoiceRules;

/* Cómo usa la voz un agente (0.24.0, docs/diseno/voz.md §3.1): los valores por defecto y lo que no vale. */

it('sin nada guardado, la voz está apagada', function () {
    expect(VoiceRules::normalize(null))->toBe(['mode' => 'off', 'voice' => '', 'speed' => 1.0, 'also_text' => 'auto', 'web' => 'off']);
});

it('guarda lo válido y deja lo de fábrica en lo que no vale', function () {
    expect(VoiceRules::normalize(['mode' => 'mirror', 'voice' => 'elena', 'speed' => '0.9', 'also_text' => 'always', 'web' => 'button']))
        ->toBe(['mode' => 'mirror', 'voice' => 'elena', 'speed' => 0.9, 'also_text' => 'always', 'web' => 'button'])
        ->and(VoiceRules::normalize(['mode' => 'siempre', 'voice' => '../etc/passwd', 'speed' => 2, 'also_text' => 'a veces', 'web' => 'auto']))
        ->toBe(['mode' => 'off', 'voice' => '', 'speed' => 1.0, 'also_text' => 'auto', 'web' => 'off']);
});
