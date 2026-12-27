<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Desde cuándo se cuentan los pagos de un banco que alguien confirmó bien (0.96.0): cada equivocación empieza la cuenta otra vez. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_notice_senders', function (Blueprint $table) {
            $table->timestamp('streak_from')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bank_notice_senders', function (Blueprint $table) {
            $table->dropColumn('streak_from');
        });
    }
};
