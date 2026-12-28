<?php

namespace App\Support\Directory;

use RuntimeException;

/** Plusieurs comptes de l'annuaire ont cette adresse : on ne choisit jamais au hasard. */
class DirectoryAmbiguous extends RuntimeException
{
}
