<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('distillations', function (Blueprint $table) {
            $table->id();
            
            // Références
            $table->foreignId('stock_a_distiller_id')->nullable()->constrained('stock_a_distillers')->onDelete('cascade');
            
            // Statut du processus
            $table->enum('statut', ['en_attente', 'en_cours', 'termine', 'paye'])->default('en_attente');
            
            // Données provenant du StockADistiller (copiées)
            $table->string('numero_pv'); 
            $table->string('type_matiere_premiere'); // FG, CG, GG
            $table->decimal('quantite_recue', 10, 2); 
            $table->decimal('taux_humidite', 5, 2)->nullable();
            $table->decimal('taux_dessiccation', 5, 2)->nullable();
            
            // Données de démarrage de distillation (remplies par l'utilisateur)
            $table->string('id_ambalic')->nullable();
            $table->timestamp('date_debut')->nullable();
            $table->decimal('poids_distiller', 10, 2)->nullable();
            $table->decimal('prix_unitaire', 10, 2)->nullable();
            $table->decimal('prix_total', 10, 2)->nullable();
            $table->string('usine')->nullable();
            $table->integer('duree_distillation')->nullable();

            // Bois de chauffage
            $table->decimal('quantite_bois_chauffage', 10, 2)->nullable();
            $table->decimal('prix_bois_chauffage', 10, 2)->nullable();

            // Carburant
            $table->decimal('quantite_carburant', 10, 2)->nullable();
            $table->decimal('prix_carburant', 10, 2)->nullable();

            // Main d'œuvre
            $table->decimal('nombre_ouvriers', 10, 2)->nullable();
            
            $table->decimal('prix_main_oeuvre', 10, 2)->nullable(); // prix total main d'œuvre
            
            // Données de fin de distillation
            $table->string('reference')->nullable();
            $table->string('matiere')->nullable();
            $table->string('site')->nullable();
            $table->decimal('quantite_traitee', 10, 2)->nullable();
            $table->timestamp('date_fin')->nullable();
            $table->string('type_he')->nullable();
            $table->decimal('quantite_resultat', 10, 2)->nullable();
            $table->text('observations')->nullable();
            
            // Durée calculée automatiquement
            $table->decimal('duree_calculee_heures', 10, 2)->nullable();
            $table->decimal('duree_calculee_jours', 10, 2)->nullable();
            $table->string('nom_distillateur')->nullable();
            
            // Audit
            $table->foreignId('created_by')->nullable()->constrained('utilisateurs')->onDelete('set null');
            
            $table->timestamps();
            
            // Index pour optimiser les recherches
            $table->index(['statut', 'date_debut']);
            $table->index(['stock_a_distiller_id', 'statut']);
            $table->index(['type_matiere_premiere', 'statut']);
            $table->index(['type_he', 'date_fin']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distillations');
    }
};