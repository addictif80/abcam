<?php

namespace App\Support\Mail;

use RuntimeException;

/** SMTP non configuré ou envoi impossible. Le message est lisible par l'administrateur et ne contient jamais de secret. */
class MailUnavailable extends RuntimeException
{
}
