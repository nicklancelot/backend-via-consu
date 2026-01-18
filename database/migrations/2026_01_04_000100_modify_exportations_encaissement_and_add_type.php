<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exportations', function (Blueprint $table) {
            // Supprimer montant_encaisse s'il existe
            if (Schema::hasColumn('exportations', 'montant_encaisse')) {
                $table->dropColumn('montant_encaisse');
            }

            // Ajouter le champ reference (string) et type_d_encaissement
            if (!Schema::hasColumn('exportations', 'reference')) {
                $table->string('reference')->nullable()->after('piece_justificative_path');
            }
            if (!Schema::hasColumn('exportations', 'type_d_encaissement')) {
                $table->string('type_d_encaissement')->nullable()->after('reference');
            }
        });
    }

    public function down(): void
    {
        Schema::table('exportations', function (Blueprint $table) {
            if (Schema::hasColumn('exportations', 'reference')) {
                $table->dropColumn('reference');
            }
            if (Schema::hasColumn('exportations', 'type_d_encaissement')) {
                $table->dropColumn('type_d_encaissement');
            }
        });
    }
};
