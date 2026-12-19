<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [AVIS GOOGLE · 50 POINTS 2026-12-02 · propriétaire] Une ligne PAR CLIENT : où il en est de la récompense « avis »
 * (lien ouvert, points crédités) et des e-mails d'invitation déjà envoyés.
 *
 * `user_id` UNIQUE = la récompense ne se gagne QU'UNE FOIS par compte, garantie par la base (pas seulement par le code).
 * Aucune colonne `branch_id` : la ligne appartient à un compte client, qui n'est pas isolé par branche (comme
 * `web_push_subscriptions`) ; chaque requête est bornée par l'utilisateur authentifié.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_review_rewards')) {
            return;
        }

        Schema::create('customer_review_rewards', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            // Posé PAR LE SERVEUR à l'ouverture du lien d'avis : le compteur de 10 s ne se triche pas depuis le navigateur.
            $table->timestamp('opened_at')->nullable();
            $table->unsignedSmallInteger('open_count')->default(0);
            $table->timestamp('credited_at')->nullable();
            $table->unsignedInteger('points')->default(0);
            // E-mails d'invitation : un à la 1re commande terminée, puis un de plus toutes les N commandes tant que l'avis n'est pas fait.
            $table->unsignedSmallInteger('invites_sent')->default(0);
            $table->timestamp('last_invited_at')->nullable();
            $table->unsignedInteger('last_invited_orders')->default(0);
            $table->unsignedBigInteger('last_invited_order_id')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_review_rewards');
    }
};
