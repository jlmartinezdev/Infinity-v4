<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hotspot_ventas', function (Blueprint $table) {
            $table->string('whatsapp', 20)->nullable()->after('mac');
            $table->timestamp('whatsapp_link_at')->nullable()->after('checkout_url');
            $table->timestamp('whatsapp_acceso_at')->nullable()->after('whatsapp_link_at');
            $table->timestamp('whatsapp_acceso_intento_at')->nullable()->after('whatsapp_acceso_at');
        });
    }

    public function down(): void
    {
        Schema::table('hotspot_ventas', function (Blueprint $table) {
            $table->dropColumn([
                'whatsapp',
                'whatsapp_link_at',
                'whatsapp_acceso_at',
                'whatsapp_acceso_intento_at',
            ]);
        });
    }
};
