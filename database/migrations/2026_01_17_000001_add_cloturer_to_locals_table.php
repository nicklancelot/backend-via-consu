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
        if (!Schema::hasTable('locals')) {
            return;
        }

        Schema::table('locals', function (Blueprint $table) {
            if (!Schema::hasColumn('locals', 'cloturer')) {
                $table->boolean('cloturer')->default(false)->after('rendement')->index();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('locals')) {
            return;
        }

        Schema::table('locals', function (Blueprint $table) {
            if (Schema::hasColumn('locals', 'cloturer')) {
                $table->dropColumn('cloturer');
            }
        });
    }
};
