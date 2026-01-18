<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('stock_a_distillers', function (Blueprint $table) {
            $table->decimal('quantite_restante', 10, 2)->default(0)->after('quantite_utilisee');
        });
        DB::statement('UPDATE stock_a_distillers SET quantite_restante = quantite_initiale - quantite_utilisee');
    }
    public function down(): void
    {
        Schema::table('stock_a_distillers', function (Blueprint $table) {
            $table->dropColumn('quantite_restante');
        });
    }
};