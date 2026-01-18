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
        if (!Schema::hasTable('exportations')) {
            return;
        }

        Schema::table('exportations', function (Blueprint $table) {
            if (!Schema::hasColumn('exportations', 'rendement_applique')) {
                $table->boolean('rendement_applique')->default(false)->after('id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('exportations')) {
            return;
        }

        Schema::table('exportations', function (Blueprint $table) {
            if (Schema::hasColumn('exportations', 'rendement_applique')) {
                $table->dropColumn('rendement_applique');
            }
        });
    }
};
