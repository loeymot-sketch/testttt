<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * [SUIVI COMMANDES 2026-12-18] Journal de sécurité des commandes — AJOUT SEUL, rempli par la BASE.
 *
 * DEMANDE PROPRIÉTAIRE
 * --------------------
 * « Même annulée, même supprimée, une commande reste enregistrée — le patron doit toujours pouvoir la voir,
 * avec ce qu'il y avait dedans et sa valeur. »
 *
 * POURQUOI DES DÉCLENCHEURS (et pas du code applicatif)
 * ----------------------------------------------------
 * Écrire le journal depuis PHP obligerait à modifier la création et l'annulation des commandes
 * (`OrderService`, `OrderStateMachine`) — zones partagées/gelées — et laisserait passer tout ce qui n'y passe
 * pas (une requête SQL directe, un autre script). Un déclencheur AFTER INSERT/UPDATE/DELETE voit TOUT, sans
 * toucher une ligne de code métier : aucun chemin ne peut le contourner.
 *
 * CE QUI EST ÉCRIT
 * ----------------
 *  • `orders`      : une photo (JSON) à la création, à chaque changement qui compte (statut, montants, paiement,
 *                    suppression) et à l'effacement réel.
 *  • `order_items` : idem pour chaque ligne (quantité, prix, composition scellée = taille, suppléments…).
 *  • Les mises à jour sans effet visible (compteur d'impressions, pastille cuisine…) ne produisent AUCUNE ligne.
 *
 * LE JOURNAL LUI-MÊME EST INVIOLABLE
 * ----------------------------------
 * `BEFORE UPDATE` et `BEFORE DELETE` sur `order_journal` → SQLSTATE 45000, même modèle que `audit_logs` /
 * `stock_outflows`. TRUNCATE contourne les déclencheurs MySQL : mitigé côté droits du compte de base (REVOKE),
 * comme pour les autres tables immuables.
 *
 * LA VENTE NE DOIT JAMAIS ÊTRE BLOQUÉE PAR LE JOURNAL
 * ---------------------------------------------------
 * Chaque déclencheur porte un `CONTINUE HANDLER FOR SQLEXCEPTION` : si l'écriture du journal échouait (disque
 * plein…), la commande, elle, passe. Ce n'est PAS silencieux : l'écran du patron compare les commandes aux
 * entrées du journal et signale toute commande sans entrée.
 *
 * Les colonnes photographiées sont l'INTERSECTION de la liste voulue et des colonnes réellement présentes :
 * une base en retard de migration n'empêche pas de poser les déclencheurs.
 *
 * MySQL / MariaDB seulement (SQLite des tests : pas de déclencheur ; la table existe pour lire/tester).
 * down() refuse en production.
 */
return new class extends Migration
{
    private const COLS_COMMANDE = [
        'id', 'order_serial_no', 'queue_number', 'business_date', 'branch_id', 'user_id', 'subtotal', 'discount',
        'delivery_charge', 'total_tax', 'total', 'order_type', 'payment_method', 'payment_status', 'status',
        'source', 'source_surface', 'pos_customer_name', 'pos_payment_method', 'fiscal_sequence_no', 'reason',
        'creator_id', 'deleted_at', 'created_at',
    ];

    private const COLS_LIGNE = [
        'id', 'order_id', 'branch_id', 'item_id', 'quantity', 'price', 'discount', 'total_price',
        'item_variation_total', 'item_extra_total', 'tax_amount', 'instruction', 'manual_label', 'line_type',
        'composition_snapshot', 'item_extras', 'item_variations', 'deleted_at',
    ];

    /** Colonnes dont le changement mérite une nouvelle photo. */
    private const CHANGE_COMMANDE = ['status', 'total', 'subtotal', 'discount', 'payment_status', 'payment_method', 'deleted_at', 'fiscal_sequence_no', 'delivery_charge'];
    private const CHANGE_LIGNE = ['quantity', 'price', 'discount', 'total_price', 'item_variation_total', 'item_extra_total', 'composition_snapshot', 'item_extras', 'item_variations', 'instruction', 'deleted_at'];

    public function up(): void
    {
        if (! Schema::hasTable('order_journal')) {
            Schema::create('order_journal', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('entity', 10);          // order | line
                $table->unsignedBigInteger('row_id');   // id de la commande ou de la ligne
                $table->string('event', 10);            // insert | update | delete
                $table->longText('snapshot');           // photo JSON de la ligne de base
                $table->timestamp('recorded_at', 6)->useCurrent();
                $table->index(['entity', 'recorded_at']);
            });
        }

        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $this->poser('orders', 'order', self::COLS_COMMANDE, self::CHANGE_COMMANDE, 'NEW.id', 'NEW.branch_id', 'OLD.id', 'OLD.branch_id');
        $this->poser('order_items', 'line', self::COLS_LIGNE, self::CHANGE_LIGNE, 'NEW.order_id', 'NEW.branch_id', 'OLD.order_id', 'OLD.branch_id');

        DB::unprepared('DROP TRIGGER IF EXISTS order_journal_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS order_journal_no_delete');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER order_journal_no_update BEFORE UPDATE ON order_journal FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_journal is append-only: UPDATE forbidden';
            END
        SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER order_journal_no_delete BEFORE DELETE ON order_journal FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'order_journal is append-only: DELETE forbidden';
            END
        SQL);
    }

    private function poser(string $table, string $entity, array $voulues, array $suivies, string $orderNew, string $branchNew, string $orderOld, string $branchOld): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        $presentes = Schema::getColumnListing($table);
        $cols = array_values(array_intersect($voulues, $presentes));
        $chg = array_values(array_intersect($suivies, $presentes));

        $photo = static function (string $ref) use ($cols): string {
            $paires = array_map(static fn (string $c): string => "'{$c}', {$ref}.`{$c}`", $cols);

            return 'JSON_OBJECT(' . implode(', ', $paires) . ')';
        };

        $changed = implode(' OR ', array_map(static fn (string $c): string => "NOT (OLD.`{$c}` <=> NEW.`{$c}`)", $chg));

        $ecrire = static fn (string $event, string $ref, string $orderRef, string $branchRef): string =>
            "INSERT INTO order_journal (order_id, branch_id, entity, row_id, event, snapshot) "
            . "VALUES ({$orderRef}, {$branchRef}, '{$entity}', {$ref}.id, '{$event}', " . $photo($ref) . ');';

        $corps = [
            'ai' => $ecrire('insert', 'NEW', $orderNew, $branchNew),
            'au' => "IF {$changed} THEN " . $ecrire('update', 'NEW', $orderNew, $branchNew) . ' END IF;',
            'ad' => $ecrire('delete', 'OLD', $orderOld, $branchOld),
        ];
        $quand = ['ai' => 'AFTER INSERT', 'au' => 'AFTER UPDATE', 'ad' => 'AFTER DELETE'];

        foreach ($corps as $k => $sql) {
            $nom = "{$table}_journal_{$k}";
            DB::unprepared("DROP TRIGGER IF EXISTS {$nom}");
            DB::unprepared(
                "CREATE TRIGGER {$nom} {$quand[$k]} ON {$table} FOR EACH ROW BEGIN "
                . 'DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END; '
                . $sql . ' END'
            );
        }
    }

    public function down(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('Le journal des commandes est inviolable : on ne le retire pas en production.');
        }
        foreach (['orders_journal_ai', 'orders_journal_au', 'orders_journal_ad', 'order_items_journal_ai', 'order_items_journal_au', 'order_items_journal_ad', 'order_journal_no_update', 'order_journal_no_delete'] as $t) {
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$t}");
            }
        }
        Schema::dropIfExists('order_journal');
    }
};
