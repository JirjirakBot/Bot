<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A draw RaffleService::drawRefusal() turned down; the message is its Persian sentence, for the admin.
 *
 * Its own type so a caller can show that sentence and nothing else: a QueryException is a
 * RuntimeException as well, and catching the broad type put SQL in front of the admin, unreported.
 */
class RaffleDrawRefused extends RuntimeException {}
