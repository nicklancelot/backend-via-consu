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
        Schema::create('autre_soldes', function (Blueprint $table) {
            $table->id();
            // utilisateur dont on retire le solde
            $table->unsignedBigInteger('utilisateur_id');

            // montant retiré
            $table->decimal('montant', 15, 2);

            // type de transaction (ex: retrait, ajustement, remboursement...)
            $table->string('type_transaction', 255);

            // référence optionnelle
            $table->string('reference', 255)->nullable();

            // raison / commentaire optionnel
            $table->text('raison')->nullable();

            // qui a créé cette opération
            $table->unsignedBigInteger('created_by')->nullable();

            $table->timestamps();

            // indexes & foreign keys
            $table->index('utilisateur_id');
            $table->index('created_by');

            // FK constraints (assuming utilisateurs table exists)
            $table->foreign('utilisateur_id')->references('id')->on('utilisateurs')->onDelete('cascade');
            $table->foreign('created_by')->references('id')->on('utilisateurs')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('autre_soldes');
    }
};
