<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una acción que corre dentro de un chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §7.3, §8.6 y §10): agendar una
 * cita (`booking`) o pedir datos (`questions`). `active_conversation_id` es el chat mientras corre y se vacía al
 * terminar; con su índice único, la base impide dos acciones vivas en el mismo chat. `prior` guarda cómo estaba la IA
 * (`ai_mode`, `ai_hold`, `ai_resume_at`) para dejarla igual al terminar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_tasks', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('conversation_id', 26);
            $table->char('contact_id', 26);
            $table->char('active_conversation_id', 26)->nullable()->unique();
            $table->string('kind', 10);
            $table->string('status', 10)->default('running');
            $table->string('end_reason', 24)->nullable();
            $table->string('step', 32);
            $table->text('data')->nullable();
            $table->text('summary')->nullable();
            $table->char('question_set_id', 26)->nullable();
            $table->char('booking_id', 26)->nullable();
            $table->string('after', 8)->default('team');
            $table->json('prior')->nullable();
            $table->unsignedSmallInteger('prompts')->default(0);
            $table->unsignedSmallInteger('misses')->default(0);
            $table->char('last_inbound_id', 26)->nullable();
            $table->char('started_by', 26)->nullable();
            $table->char('ended_by', 26)->nullable();
            $table->timestamp('last_prompt_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at'], 'chat_tasks_due');
            $table->index(['workspace_id', 'conversation_id', 'created_at'], 'chat_tasks_chat');
            $table->index(['workspace_id', 'contact_id'], 'chat_tasks_contact');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_tasks');
    }
};
