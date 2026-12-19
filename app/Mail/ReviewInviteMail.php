<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * [AVIS GOOGLE 2026-12-02 · propriétaire] « Après le retrait de sa commande, on lui envoie un mail, une seule fois par
 * client, pour mettre l'avis » — puis un rappel seulement toutes les 5 commandes tant qu'il ne l'a pas fait.
 *
 * Envoi synchrone dans un `try/catch` côté appelant (comme `CustomerWelcomeMail`) : un e-mail raté ne doit jamais
 * gêner une commande. Le texte ne demande aucune note précise, seulement un avis honnête.
 */
class ReviewInviteMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public int $points,
        public string $siteUrl,
    ) {
    }

    public function build(): self
    {
        $nom = e(trim($this->name) !== '' ? $this->name : 'bonjour');
        $lien = e(rtrim($this->siteUrl, '/') . '/#orders');
        $pts = (int) $this->points;

        $html =
            '<div style="font-family:Arial,Helvetica,sans-serif;max-width:480px;margin:0 auto;color:#1A1A1A">'
            . '<div style="background:#1A1A1A;padding:20px;text-align:center;border-radius:12px 12px 0 0">'
            . '<span style="font-size:22px;font-weight:800;letter-spacing:1px;color:#fff">LE </span>'
            . '<span style="font-size:22px;font-weight:800;letter-spacing:1px;color:#F4501E">CAYENNE</span></div>'
            . '<div style="border:1px solid #eee;border-top:0;padding:28px 24px;border-radius:0 0 12px 12px">'
            . '<p style="font-size:15px;margin:0 0 8px">Bonjour ' . $nom . ',</p>'
            . '<p style="font-size:15px;margin:0 0 18px">Merci d’avoir retiré votre commande au Cayenne. '
            . 'Votre avis nous aide beaucoup : cela ne prend que quelques secondes, et <b>' . $pts . ' points</b> '
            . 'sont ajoutés à votre compte fidélité (une seule fois).</p>'
            . '<div style="text-align:center;margin:0 0 18px">'
            . '<a href="' . $lien . '" style="display:inline-block;background:#F4501E;color:#fff;text-decoration:none;'
            . 'font-weight:800;font-size:16px;padding:14px 26px;border-radius:10px">Donner mon avis</a></div>'
            . '<p style="font-size:13px;color:#555;margin:0 0 18px">Connectez-vous à votre compte : le lien « avis » vous attend dans « Mes commandes ». '
            . 'Après avoir laissé votre avis, revenez sur le site.</p>'
            . '<hr style="border:0;border-top:1px solid #eee;margin:18px 0">'
            . '<p style="font-size:11px;color:#999;margin:0;line-height:1.5">Le Cayenne — 437 rue Élie Gruyelle, 62110 Hénin-Beaumont'
            . '<br>Message automatique · nous ne vous le renverrons qu’occasionnellement.</p>'
            . '</div></div>';

        $text = "LE CAYENNE\n\nBonjour {$this->name},\n\nMerci d'avoir retiré votre commande au Cayenne.\n"
            . "Donnez votre avis (quelques secondes) et gagnez {$pts} points sur votre compte fidélité (une seule fois) :\n"
            . rtrim($this->siteUrl, '/') . "/#orders\n\nLe Cayenne — 437 rue Élie Gruyelle, 62110 Hénin-Beaumont";

        return $this->subject('Votre avis sur Le Cayenne — ' . $pts . ' points offerts')
            ->html($html)
            ->text('emails.raw-text', ['content' => $text]);
    }
}
