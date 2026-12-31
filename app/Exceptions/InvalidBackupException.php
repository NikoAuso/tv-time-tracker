<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Il backup JSON ha un campo obbligatorio mancante o di tipo sbagliato. */
class InvalidBackupException extends RuntimeException {}
