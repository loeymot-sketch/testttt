<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [REMARQUES CLIENTS 2026-11-22] Remarques générales laissées par les clients du site (« un problème rencontré,
 * une suggestion — nous vous écoutons »), connectés ou non. Table DÉDIÉE : la messagerie (`messages`) est un fil
 * de conversation entre un compte client et le personnel, elle ne convient pas à un visiteur sans compte.
 *
 * `ip_hash` : empreinte HMAC de l'adresse (jamais l'adresse en clair). Table AJOUTÉE seulement.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_feedbacks')) {
            return;
        }
        Schema::create('customer_feedbacks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id')->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->text('message');
            $table->string('contact', 190)->nullable();
            $table->string('page', 60)->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_feedbacks');
    }
};
