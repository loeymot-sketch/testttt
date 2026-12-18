<?php

namespace App\Console\Commands;

use App\Services\Admin\SuiviCommandesCode;
use Illuminate\Console\Command;

/**
 * [SUIVI COMMANDES 2026-12-18] Changer le code PIN de l'espace « Suivi des commandes ».
 * Saisie masquée : le code ne passe ni par la ligne de commande, ni par l'historique du terminal.
 */
class SuiviCommandesCodeCommand extends Command
{
    protected $signature = 'suivi-commandes:code {--stdin : Lit le code sur l\'entrée standard (une ligne), jamais en argument}';
    protected $description = 'Change le code PIN de l\'espace Suivi des commandes (saisie masquée)';

    public function handle(SuiviCommandesCode $service): int
    {
        $stdin = (bool) $this->option('stdin');
        $a = $stdin ? trim((string) fgets(STDIN)) : (string) $this->secret('Nouveau code (4 à 8 chiffres)');
        if (! preg_match('/^\d{4,8}$/', $a)) {
            $this->error('Le code doit contenir 4 à 8 chiffres.');

            return self::FAILURE;
        }
        if (! $stdin && $a !== (string) $this->secret('Répétez le code')) {
            $this->error('Les deux saisies diffèrent : code inchangé.');

            return self::FAILURE;
        }
        $service->changer($a);
        $this->info('Code modifié.');

        return self::SUCCESS;
    }
}
