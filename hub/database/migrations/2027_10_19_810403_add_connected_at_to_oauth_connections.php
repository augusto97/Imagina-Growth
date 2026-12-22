<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Cuándo se conectó (o se volvió a conectar) cada cuenta (0.81.0): antes se mostraba la última modificación, que la revisión de cada noche mueve. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oauth_connections', function (Blueprint $table) {
            $table->timestamp('connected_at')->nullable()->after('connected_by');
        });
        // Las que ya existen: la fecha en que se creó la conexión, la única que nadie movió.
        DB::table('oauth_connections')->whereNull('connected_at')->update(['connected_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('oauth_connections', function (Blueprint $table) {
            $table->dropColumn('connected_at');
        });
    }
};
