#!/bin/bash
# Banc LOCAL uniquement : passe en « livrée » les commandes créées par ce banc (captures #E2E…).
cd /Users/1millnonstop/Downloads/projet/foodking-web/web/testttt
grep -q "^APP_ENV=local" .env || { echo "pas local : refus"; exit 1; }
php artisan tinker --execute='$ids = App\Models\UberTicketCapture::withoutGlobalScopes()->where("display_id","like","#E2E%")->whereNotNull("order_id")->pluck("order_id"); echo "nettoyées: ", Illuminate\Support\Facades\DB::table("orders")->whereIn("id",$ids)->where("status","<",13)->update(["status"=>13]), PHP_EOL;' 2>&1 | tail -1
