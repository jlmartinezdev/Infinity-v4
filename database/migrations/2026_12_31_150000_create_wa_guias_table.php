<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_guias', function (Blueprint $table) {
            $table->id();
            $table->string('titulo', 120);
            $table->string('tema', 40)->default('otro');
            $table->string('situacion', 300);
            $table->text('guia');
            $table->string('nota', 400)->nullable(); // para quien revisa; Claude no la recibe
            $table->unsignedInteger('veces')->default(0);
            $table->string('estado', 20)->default('propuesta'); // propuesta|aprobada|descartada
            $table->unsignedInteger('revisada_por')->nullable();
            $table->timestamp('revisada_at')->nullable();
            $table->timestamps();

            $table->index('estado');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_guias');
    }
};
