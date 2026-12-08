<?php

namespace App\Panels\WgPanel;

use App\Panels\Exceptions\PanelRequestFailed;

/**
 * A WGPanel refusal, with the panel's own `error.code` kept as data.
 *
 * The panel promises its codes are stable and its messages are not, so everything that decides —
 * adopting a retried create on `external_ref_taken`, the Persian sentence a seller is shown — reads
 * the code. The message (`[code]` included) is only for the log.
 */
class WgPanelRequestFailed extends PanelRequestFailed
{
    public function __construct(string $message, int $status = 0, public readonly ?string $errorCode = null)
    {
        parent::__construct($message, $status);
    }

    /** The seller-facing sentence for this code, or null when there is none. */
    public function persian(): ?string
    {
        return WgPanelErrors::persian($this->errorCode, $this->getMessage());
    }
}
