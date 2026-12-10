<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hotspot_invitado_consumo', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('router_id');
            $table->string('mac', 17);
            $table->string('hostname', 80)->nullable();
            $table->string('ip', 45)->nullable();
            $table->unsignedBigInteger('bytes_bajada')->default(0);
            $table->unsignedBigInteger('bytes_subida')->default(0);
            $table->unsignedBigInteger('sesion_bajada')->default(0);
            $table->unsignedBigInteger('sesion_subida')->default(0);
            $table->timestamps();

            $table->unique(['router_id', 'mac']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotspot_invitado_consumo');
    }
};
