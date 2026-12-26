<?php

namespace App\Support\Directory;

use RuntimeException;

/** L'annuaire est injoignable ou mal configuré (ce n'est PAS un refus d'identifiants). Le message est destiné à l'administrateur, jamais à un visiteur. */
class DirectoryUnavailable extends RuntimeException
{
}
