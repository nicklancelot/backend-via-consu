<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('locals', function (Blueprint $table) {
            // prix unitaire et frais de livraison
            $table->decimal('prix_unitaire', 15, 2)->nullable()->after('destinataires');
            $table->decimal('frais_livraison', 15, 2)->nullable()->after('prix_unitaire');

            // champs calculés
            $table->decimal('prix_total', 15, 2)->nullable()->after('frais_livraison');
            $table->decimal('rendement', 15, 2)->nullable()->after('prix_total');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('locals', function (Blueprint $table) {
            $table->dropColumn(['prix_unitaire', 'frais_livraison', 'prix_total', 'rendement']);
        });
    }
};
