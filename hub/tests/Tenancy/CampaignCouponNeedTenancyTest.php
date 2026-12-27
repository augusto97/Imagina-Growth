<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Contacts\Models\Contact;
use App\Support\Tenancy\CurrentWorkspace;

/* El cupón solo para quien lo necesita (0.94.0) entre espacios de trabajo: A no lo ve, no lo prende ni lo apaga y no decide por los que esperan en B. */

it('quién lleva el cupón de una campaña es de su espacio de trabajo', function () {
    $ownerA = $this->userWith2fa();
    $a = $this->workspaceFor($ownerA);
    $b = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $theirs = app(CurrentWorkspace::class)->run($b, function () use ($b) {
        $contact = Contact::query()->create(['workspace_id' => $b->id, 'first_name' => 'Sol', 'country' => 'CO']);
        $draft = new Campaign;
        $draft->forceFill(['workspace_id' => $b->id, 'name' => 'De B', 'channel' => 'email', 'status' => 'draft', 'coupon' => ['kind' => 'percent', 'amount' => '10', 'expires_in_days' => 7],
            'coupon_need' => ['share' => 80, 'min_orders' => 3, 'days' => 90]])->save();
        $sending = new Campaign;
        $sending->forceFill(['workspace_id' => $b->id, 'name' => 'Sale de B', 'channel' => 'whatsapp', 'status' => 'sending', 'started_at' => now(), 'coupon' => $draft->coupon,
            'coupon_need' => ['share' => 80, 'min_orders' => 3, 'days' => 90, 'wait' => ['since' => now()->toIso8601String(), 'code' => 'rejected', 'message' => null, 'told' => true]]])->save();
        CampaignRecipient::query()->create(['workspace_id' => $b->id, 'campaign_id' => $sending->id, 'contact_id' => $contact->id, 'status' => 'held', 'reason' => 'plain_waiting', 'coupon_group' => 'plain']);

        return [$draft, $sending];
    });
    $rule = ['share' => 50, 'min_orders' => 1, 'days' => 30];
    foreach ($theirs as $campaign) {
        $url = "/api/w/{$a->publicId()}/campaigns/{$campaign->publicId()}/coupon-need";
        $this->actingAs($ownerA)->putJson($url, $rule)->assertNotFound();
        $this->postJson("{$url}/preview", $rule)->assertNotFound();
        $this->postJson("{$url}/waiting", ['do' => 'coupon'])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        expect(Campaign::withoutWorkspaceScope()->findOrFail($campaign->id)->coupon_need['share'])->toBe(80);
    }
    $waiting = CampaignRecipient::withoutWorkspaceScope()->where('campaign_id', $theirs[1]->id)->sole();
    expect($waiting->status)->toBe('held')->and($waiting->coupon_group)->toBe('plain');
});
