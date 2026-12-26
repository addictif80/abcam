<?php

namespace App\Support\Mail;

use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/** Envoi de texte brut par le SMTP configuré par l'administrateur. Aucune valeur issue d'une requête n'entre dans un en-tête (destinataire validé, objet fixe). */
class MailSender
{
    public function __construct(private readonly ?SmtpConfig $cfg = null)
    {
    }

    private function cfg(): SmtpConfig
    {
        return $this->cfg ?? SmtpConfig::load();
    }

    public function configured(): bool
    {
        return $this->cfg()->configured();
    }

    /** @throws MailUnavailable */
    public function send(string $to, string $subject, string $body): void
    {
        $cfg = $this->cfg();
        if (! $cfg->configured()) {
            throw new MailUnavailable('Le SMTP n\'est pas configuré.');
        }
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n]/', $to.$subject)) {
            throw new MailUnavailable('Adresse de destination invalide.');
        }
        $security = $cfg->get('security');
        try {
            $t = new EsmtpTransport($cfg->get('host'), (int) $cfg->get('port'), $security === 'tls');
            $t->setAutoTls($security === 'starttls');
            if ($security === 'starttls') {
                $t->setRequireTls(true);                        // jamais de repli en clair : si le serveur n'offre pas STARTTLS, l'envoi échoue
            }
            if ($cfg->get('username') !== '') {
                $t->setUsername($cfg->get('username'));
                $t->setPassword($cfg->password);
            }
            $stream = $t->getStream();
            $stream->setTimeout(10);
            if ($security !== 'none') {
                $stream->setStreamOptions(['ssl' => $cfg->verify() ? ['verify_peer' => true, 'verify_peer_name' => true] : ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
            }
            $mail = (new Email())->from(new Address($cfg->get('from'), $cfg->get('from_name')))->to($to)->subject($subject)->text($body);
            $t->send($mail);
        } catch (Throwable $e) {
            throw new MailUnavailable($this->explain($e, $cfg));
        }
    }

    private function explain(Throwable $e, SmtpConfig $cfg): string
    {
        $m = $e->getMessage();
        $m = str_replace([$cfg->password], '***', $m);                // ceinture et bretelles : jamais le mot de passe dans un message
        $hint = '';
        if (stripos($m, 'ssl') !== false || stripos($m, 'certificate') !== false || stripos($m, 'STARTTLS') !== false) {
            $hint = $cfg->verify() ? ' Si le certificat est auto-signé, décochez « Vérifier le certificat » (réseau privé / Tailscale uniquement).' : '';
        } elseif (stripos($m, 'Authentication') !== false || str_contains($m, '535') || str_contains($m, '530')) {
            $hint = ' Vérifiez l\'identifiant et le mot de passe.';
        }

        return 'Envoi impossible : '.mb_substr(trim(preg_replace('/\s+/', ' ', $m)), 0, 200).'.'.$hint;
    }
}
