<?php

namespace App\Support\Directory;

use RuntimeException;

/** Identifiants refusés ou compte sans groupe autorisé. Le message ne dit jamais lequel des deux. */
class DirectoryRefused extends RuntimeException
{
}
