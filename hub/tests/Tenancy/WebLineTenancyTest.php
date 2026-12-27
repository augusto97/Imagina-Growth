<?php

use App\Domain\Measurement\Enums\Platform;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Tests\Support\MeasurementFixtures;

/*
 * La línea de código (0.95.0): cada web recibe solo lo de su negocio, aunque dos negocios se atiendan a la vez y la configuración quede guardada
 * unos segundos en el hub.
 */

uses(MeasurementFixtures::class);

it('cada web recibe sus números, sus píxeles y sus ajustes, nunca los de otro negocio', function () {
    $this->useIngestInfrastructure();
    foreach (['a' => '+573001111111', 'b' => '+573002222222'] as $k => $number) {
        $ws = $this->workspaceFor($this->userWith2fa(), "Negocio {$k}");
        $ws->forceFill(['privacy_policy_url' => "https://negocio-{$k}.com/privacidad", 'settings' => ['consent_mode' => 'strict']])->save();
        $this->{$k} = $this->scriptSite($ws, "negocio-{$k}.com", 'wix');
        app(CurrentWorkspace::class)->run($ws, fn () => ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'identity' => $number, 'status' => 'active']));
        $this->destination($ws, Platform::Meta, ['pixel_id' => str_repeat($k === 'a' ? '1' : '2', 15)]);
    }

    foreach (['a' => 'b', 'b' => 'a', 'a ' => 'b'] as $mine => $other) {
        $site = $this->{trim($mine)};
        $js = (string) $this->get('/p/'.$site->public_key.'/web.js')->assertOk()->getContent();
        $n = trim($mine) === 'a' ? '1' : '2';
        $o = $n === '1' ? '2' : '1';

        expect($js)->toContain($site->publicId())->toContain('57300'.str_repeat($n, 7))->toContain(str_repeat($n, 15))->toContain('negocio-'.trim($mine).'.com/privacidad')
            ->not->toContain($this->{$other}->public_key)->not->toContain('57300'.str_repeat($o, 7))->not->toContain('negocio-'.$other.'.com');
    }
});
