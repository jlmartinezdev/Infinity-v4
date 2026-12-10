<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('planes', function (Blueprint $table) {
            if (! Schema::hasColumn('planes', 'moneda')) {
                $table->string('moneda', 3)->default('PYG')->after('precio');
            }
        });
    }

    public function down(): void
    {
        Schema::table('planes', function (Blueprint $table) {
            if (Schema::hasColumn('planes', 'moneda')) {
                $table->dropColumn('moneda');
            }
        });
    }
};
