<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hotspot_planes', function (Blueprint $table) {
            $table->boolean('mejor_gb')->default(false)->after('orden');
        });
    }

    public function down(): void
    {
        Schema::table('hotspot_planes', function (Blueprint $table) {
            $table->dropColumn('mejor_gb');
        });
    }
};
