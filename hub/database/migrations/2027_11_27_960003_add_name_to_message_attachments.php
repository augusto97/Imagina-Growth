<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un correo trae varios archivos (0.96.0): cada uno guarda su nombre (`name`, cifrado; en los demás canales el único archivo lo lleva
 * `payload.media.filename`). `content_id` es como lo llama el texto del correo («cid:foto1»), para verlo en su sitio en el original, e
 * `inline` dice que solo adorna ese texto (el logo de una firma): no sale como archivo del chat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_attachments', function (Blueprint $table) {
            $table->text('name')->nullable()->after('caption');
            $table->string('content_id', 190)->nullable()->after('name');
            $table->boolean('inline')->default(false)->after('content_id');
        });
    }

    public function down(): void
    {
        Schema::table('message_attachments', fn (Blueprint $table) => $table->dropColumn(['name', 'content_id', 'inline']));
    }
};
