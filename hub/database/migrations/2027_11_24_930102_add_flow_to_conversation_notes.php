<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** La automatización que dejó la nota (0.93.0): sin esto, una nota sin persona se lee como si la hubiera escrito la IA. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_notes', fn (Blueprint $table) => $table->char('flow_id', 26)->nullable()->after('user_id'));
    }

    public function down(): void
    {
        Schema::table('conversation_notes', fn (Blueprint $table) => $table->dropColumn('flow_id'));
    }
};
