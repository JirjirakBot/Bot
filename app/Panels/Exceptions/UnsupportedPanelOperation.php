<?php

namespace App\Panels\Exceptions;

use RuntimeException;

/**
 * The panel — as far as this bot can drive it — has no way to do what was asked.
 *
 * Distinct from PanelRequestFailed (the panel answered an error) and from «not implemented yet»: the
 * adapter knows the operation is out of reach and says so, instead of pretending it worked. The type is
 * kept off the sale paths that need the operation (PanelType::FIXED_PLAN), so reaching this is a bug in the
 * caller's gating or a manual admin action, and the message says what to do instead.
 */
class UnsupportedPanelOperation extends RuntimeException
{
    public static function for(string $panel, string $operation, string $hint = ''): self
    {
        return new self(trim("{$panel} cannot {$operation} through the bot. {$hint}"));
    }
}
