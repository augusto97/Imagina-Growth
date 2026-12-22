<?php

declare(strict_types=1);

use App\Domain\Messaging\Support\WaMessageId;

/** Los IDs de ejemplo de la documentación de Meta y los mismos mensajes con otra marca, otro teléfono o el BSUID. */
function waId(string $who, string $core, string $mark = "\x11"): string
{
    return 'wamid.'.base64_encode("\x1c\x18".chr(strlen($who)).$who."\x15\x02\x00".$mark."\x18".chr(strlen($core)).$core."\x00");
}

it('lee el número interno de un ID de WhatsApp', function () {
    expect(WaMessageId::core('wamid.HBgLMTY0NjcwNDM1OTUVAgARGBIyNDlBOEI5QUQ4NDc0N0FCNjMA'))->toBe('249A8B9AD84747AB63')
        ->and(WaMessageId::core('wamid.HBgLMTY1MDM4Nzk0MzkVAgASGBQzQUFERjg0NDEzNDdFODU3MUMxMAA='))->toBe('3AADF8441347E8571C10')
        ->and(WaMessageId::core(waId('16503879439', '3AADF8441347E8571C10', "\x12")))->toBe('3AADF8441347E8571C10')
        ->and(WaMessageId::core(waId('US.13491208655302741918', '3AADF8441347E8571C10')))->toBe('3AADF8441347E8571C10');
});

it('un ID que no se entiende no tiene número interno', function (?string $id) {
    expect(WaMessageId::core($id))->toBeNull();
})->with([null, '', '12345', 'wamid.', 'wamid.Q1', 'wamid.ESTADO', 'wamid.no-es-base64!', 'M0', fn () => waId('16503879439', 'ABC')]);

it('reconoce el toque en un producto, que no cita ningún mensaje', function () {
    expect(WaMessageId::isProduct('wamid.HBgLMTY1MDM4Nzk0MzkVAgARGA9wcm9kdWN0X2lucXVpcnkA'))->toBeTrue()
        ->and(WaMessageId::core('wamid.HBgLMTY1MDM4Nzk0MzkVAgARGA9wcm9kdWN0X2lucXVpcnkA'))->toBeNull()
        ->and(WaMessageId::isProduct('wamid.HBgLMTY1MDM4Nzk0MzkVAgASGBQzQUFERjg0NDEzNDdFODU3MUMxMAA='))->toBeFalse();
});
