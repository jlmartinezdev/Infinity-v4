<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_recursos', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 120);
            $table->string('tipo', 16);
            $table->string('mime', 80);
            $table->string('path', 255);
            $table->unsignedInteger('tamanio')->default(0);
            $table->unsignedBigInteger('usuario_id')->nullable();
            $table->timestamps();

            $table->index('tipo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_recursos');
    }
};
