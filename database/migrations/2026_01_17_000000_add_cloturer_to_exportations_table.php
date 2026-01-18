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
        if (!Schema::hasColumn('exportations', 'cloturer')) {
            Schema::table('exportations', function (Blueprint $table) {
                $table->boolean('cloturer')->default(false)->after('rendement_applique');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('exportations', 'cloturer')) {
            Schema::table('exportations', function (Blueprint $table) {
                $table->dropColumn('cloturer');
            });
        }
    }
};
