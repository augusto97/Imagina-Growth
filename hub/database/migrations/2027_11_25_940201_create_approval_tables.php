<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Que el cliente apruebe una campaña con un enlace (0.94.0, docs/diseno/para-la-agencia.md §3).
 *
 * `approval_requests` es lo que se le pide a una persona, con un solo enlace para una o varias campañas:
 * - `channel`: por dónde le llega. `app` (alguien del equipo), `email` o `whatsapp` (alguien sin cuenta) y `panel` (la aprobó en la app quien
 *   puede hacerlo, sin que nadie se la pidiera).
 * - `approver_name` y `approver_contact` van cifrados. `approver_id`, si es del equipo.
 * - `on_approve`: `send` (sale sola en su fecha) o `notify` (le avisa a quien la pidió para que la programe).
 * - `link_hash`: la huella de la clave del enlace; la clave no se guarda.
 *
 * `approval_items` es cada campaña de ese enlace:
 * - `status`: waiting, approved, changes (pidió un cambio), outdated (cambió después), expired (llegó la hora sin respuesta) o cancelled.
 * - `live`: la que manda en esa campaña. Al pedirla otra vez, al anularla o al quitarla deja de mandar, y queda para la historia.
 * - `seen`: la copia de lo que vio, y `fingerprint`, su huella. No lleva a ninguna persona de la lista.
 * - `answered_name` y `comment` van cifrados; `answered_from` dice el aparato y la red recortada, nunca la IP completa.
 * - `outcome` y `outcome_note`: qué pasó con la campaña al aprobarla, o por qué no quedó programada.
 * - `changed`: qué cambió, si dejó de valer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_requests', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('requested_by', 26)->nullable();
            $table->string('channel', 10);
            $table->char('approver_id', 26)->nullable();
            $table->text('approver_name')->nullable();
            $table->text('approver_contact')->nullable();
            $table->string('on_approve', 8)->default('send');
            $table->char('link_hash', 64)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'created_at'], 'approval_requests_list');
        });

        Schema::create('approval_items', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('request_id', 26);
            $table->char('campaign_id', 26);
            $table->unsignedTinyInteger('position')->default(0);
            $table->string('status', 10)->default('waiting');
            $table->boolean('live')->default(true);
            $table->char('fingerprint', 64);
            $table->longText('seen');
            $table->timestamp('due_at')->nullable();
            $table->timestamp('remind_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->char('answered_by', 26)->nullable();
            $table->text('answered_name')->nullable();
            $table->string('answered_from', 160)->nullable();
            $table->text('comment')->nullable();
            $table->string('outcome', 12)->nullable();
            $table->text('outcome_note')->nullable();
            $table->json('changed')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->char('previous_id', 26)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'campaign_id', 'live'], 'approval_items_campaign');
            $table->index(['request_id', 'position'], 'approval_items_request');
            $table->index(['status', 'due_at'], 'approval_items_due');
            $table->index(['status', 'remind_at'], 'approval_items_remind');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_items');
        Schema::dropIfExists('approval_requests');
    }
};
