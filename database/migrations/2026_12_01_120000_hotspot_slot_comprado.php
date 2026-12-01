<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hotspot_ventas', function (Blueprint $table) {
            $table->unsignedInteger('cliente_id')->nullable()->after('hotspot_plan_id')->index();
            $table->unsignedTinyInteger('slot_numero')->nullable()->after('cliente_id');
            $table->foreign('cliente_id')->references('cliente_id')->on('clientes')->nullOnDelete();
        });

        Schema::table('servicio_hotspot', function (Blueprint $table) {
            $table->unsignedBigInteger('hotspot_venta_id')->nullable()->unique()->after('slot_numero');
            $table->unsignedInteger('gigas')->nullable()->after('hotspot_venta_id');
            $table->timestamp('vence_at')->nullable()->after('gigas');
            $table->foreign('hotspot_venta_id')->references('id')->on('hotspot_ventas')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('servicio_hotspot', function (Blueprint $table) {
            $table->dropForeign(['hotspot_venta_id']);
            $table->dropColumn(['hotspot_venta_id', 'gigas', 'vence_at']);
        });

        Schema::table('hotspot_ventas', function (Blueprint $table) {
            $table->dropForeign(['cliente_id']);
            $table->dropColumn(['cliente_id', 'slot_numero']);
        });
    }
};
