<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A wallet movement refused by a business rule — never a fault.
 *
 * The message is Persian and safe to show a customer as-is. Anything else escaping WalletService (a
 * QueryException is also a RuntimeException) is a fault: report it and show a generic line instead,
 * because its message is SQL.
 */
class WalletException extends RuntimeException {}
