<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [SUIVI COMMANDES 2026-12-18] Code PIN de l'espace « Suivi des commandes » (demande du propriétaire).
 *
 * Le code n'est JAMAIS dans le dépôt : un code à 4 chiffres n'a que 10 000 possibilités, son empreinte publiée
 * se retrouverait en une seconde. Cette migration ne crée QUE la table ; le code se pose sur chaque serveur avec
 * `php artisan suivi-commandes:code` (saisie masquée, ou `--stdin`). Tant qu'aucun code n'est posé, l'espace reste
 * FERMÉ à tous (l'API répond 409 « aucun code défini »).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suivi_commandes_pin')) {
            Schema::create('suivi_commandes_pin', function (Blueprint $table) {
                $table->id();
                $table->string('pin_hash', 100);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('suivi_commandes_pin');
    }
};
