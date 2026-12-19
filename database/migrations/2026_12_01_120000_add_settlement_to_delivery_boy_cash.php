<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [CAISSE LIVREUR 2026-12-01 · propriétaire] « Le livreur a été payé X € ; il rend les billets et garde la monnaie : il faut
 * garder ça en compte pour que ce soit gérable. »
 *
 * ADDITIVE : deux colonnes nullables, aucune donnée touchée.
 *  - `delivery_boy_cash_sessions.kept_amount` : la monnaie que le livreur GARDE à la clôture (reportée comme fond du service
 *    suivant). NULL = il a tout rendu (comportement d'avant).
 *  - `delivery_boy_cash_movements.confirmed_at / confirmed_by_user_id` : un argent « rendu au restaurant » DÉCLARÉ par le
 *    livreur reste à confirmer par la caisse. NULL = pas confirmé (les autres types de mouvement ne s'en servent pas).
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('delivery_boy_cash_sessions', 'kept_amount')) {
            Schema::table('delivery_boy_cash_sessions', function (Blueprint $table) {
                $table->decimal('kept_amount', 10, 2)->nullable()->after('closing_amount');
            });
        }
        if (! Schema::hasColumn('delivery_boy_cash_movements', 'confirmed_at')) {
            Schema::table('delivery_boy_cash_movements', function (Blueprint $table) {
                $table->timestamp('confirmed_at')->nullable()->after('notes');
                $table->unsignedBigInteger('confirmed_by_user_id')->nullable()->after('confirmed_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('delivery_boy_cash_movements', 'confirmed_at')) {
            Schema::table('delivery_boy_cash_movements', function (Blueprint $table) {
                $table->dropColumn(['confirmed_at', 'confirmed_by_user_id']);
            });
        }
        if (Schema::hasColumn('delivery_boy_cash_sessions', 'kept_amount')) {
            Schema::table('delivery_boy_cash_sessions', function (Blueprint $table) {
                $table->dropColumn('kept_amount');
            });
        }
    }
};
