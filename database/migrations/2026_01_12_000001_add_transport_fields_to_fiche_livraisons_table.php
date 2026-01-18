<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiche_livraisons', function (Blueprint $table) {
            // Ajout des champs transport
            $table->string('type_transport')->nullable()->after('quantite_a_livrer');
            $table->decimal('frais_transport', 15, 2)->default(0)->after('type_transport');
        });
    }

    public function down(): void
    {
        Schema::table('fiche_livraisons', function (Blueprint $table) {
            $table->dropColumn(['type_transport', 'frais_transport']);
        });
    }
};
