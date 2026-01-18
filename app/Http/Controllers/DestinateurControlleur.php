<?php

namespace App\Http\Controllers;

use App\Models\Destinateur;
use App\Models\Utilisateur;
use App\Models\Vente\Client;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class DestinateurControlleur extends Controller
{
    public function index(): JsonResponse
    {
        // Retourner les clients existants afin qu'ils puissent être utilisés comme destinateurs
        $clients = Client::select('id','nom_entreprise','nom_client','prenom_client','telephone')->get();

        // Mapper les clients dans un format simple attendu côté frontend
        $mapped = $clients->map(function ($c) {
            return [
                'id' => $c->id,
                'nom_entreprise' => $c->nom_entreprise,
                'nom_prenom' => trim(($c->nom_client ?? '') . ' ' . ($c->prenom_client ?? '')) ?: null,
                'contact' => $c->telephone,
                'type' => 'client'
            ];
        });

        return response()->json($mapped);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nom_entreprise' => 'required|string|max:255',
            'nom_prenom' => 'required|string|max:255',
            'contact' => 'required|string|max:255',
            'observation' => 'nullable|string',
        ]);

        // Récupérer l'utilisateur authentifié
        $user = Auth::user();
        $validated['created_by'] = $user->id;

        $destinateur = Destinateur::create($validated);

        // Charger les informations du créateur dans la réponse
        $destinateur->load('createur:id,nom,prenom,role');

        return response()->json($destinateur, 201);
    }

    public function show($id): JsonResponse
    {
        $destinateur = Destinateur::with('createur:id,nom,prenom,role')->findOrFail($id);
        return response()->json($destinateur);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $destinateur = Destinateur::findOrFail($id);

        $validated = $request->validate([
            'nom_entreprise' => 'sometimes|required|string|max:255',
            'nom_prenom' => 'sometimes|required|string|max:255',
            'contact' => 'sometimes|required|string|max:255',
            'observation' => 'nullable|string',
        ]);

        $destinateur->update($validated);

        // Recharger avec les informations du créateur
        $destinateur->load('createur:id,nom,prenom,role');

        return response()->json($destinateur);
    }

    public function destroy($id): JsonResponse
    {
        $destinateur = Destinateur::findOrFail($id);
        $destinateur->delete();

        return response()->json(['message' => 'Destinateur supprimé avec succès']);
    }

    // Méthode pour récupérer les destinateurs créés par un utilisateur spécifique
    public function getByUser($userId): JsonResponse
    {
        // Retourner les clients du vendeur/utilisateur spécifique
        $clients = Client::where('utilisateur_id', $userId)
            ->select('id','nom_entreprise','nom_client','prenom_client','telephone')
            ->get();

        $mapped = $clients->map(function ($c) {
            return [
                'id' => $c->id,
                'nom_entreprise' => $c->nom_entreprise,
                'nom_prenom' => trim(($c->nom_client ?? '') . ' ' . ($c->prenom_client ?? '')) ?: null,
                'contact' => $c->telephone,
                'type' => 'client'
            ];
        });

        return response()->json($mapped);
    }
}