<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ticket_asuntos', 'notificar_cliente')) {
            return;
        }

        Schema::table('ticket_asuntos', function (Blueprint $table) {
            $table->boolean('notificar_cliente')->default(true)->after('color');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('ticket_asuntos', 'notificar_cliente')) {
            return;
        }

        Schema::table('ticket_asuntos', function (Blueprint $table) {
            $table->dropColumn('notificar_cliente');
        });
    }
};
