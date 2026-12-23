<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un mensaje programado puede salir en 5 (0.85.0, modulos.md M11): con muchas tildes o emojis, el texto cifrado ya no cabe en los
 * 64 KB de `payload`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_scheduled_messages', function (Blueprint $table) {
            $table->mediumText('payload')->change();
        });
    }

    public function down(): void
    {
        Schema::table('inbox_scheduled_messages', function (Blueprint $table) {
            $table->text('payload')->change();
        });
    }
};
