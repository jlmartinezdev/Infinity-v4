<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servicios', function (Blueprint $table) {
            if (! Schema::hasColumn('servicios', 'moneda_facturacion')) {
                $table->string('moneda_facturacion', 3)->default('PYG')->after('plan_id');
            }
            if (! Schema::hasColumn('servicios', 'precio_usd')) {
                $table->decimal('precio_usd', 12, 2)->nullable()->after('moneda_facturacion');
            }
        });

        Schema::table('factura_internas', function (Blueprint $table) {
            if (! Schema::hasColumn('factura_internas', 'tipo_cambio')) {
                $table->decimal('tipo_cambio', 12, 2)->nullable()->after('moneda');
            }
        });
    }

    public function down(): void
    {
        Schema::table('factura_internas', function (Blueprint $table) {
            if (Schema::hasColumn('factura_internas', 'tipo_cambio')) {
                $table->dropColumn('tipo_cambio');
            }
        });

        Schema::table('servicios', function (Blueprint $table) {
            if (Schema::hasColumn('servicios', 'precio_usd')) {
                $table->dropColumn('precio_usd');
            }
            if (Schema::hasColumn('servicios', 'moneda_facturacion')) {
                $table->dropColumn('moneda_facturacion');
            }
        });
    }
};
