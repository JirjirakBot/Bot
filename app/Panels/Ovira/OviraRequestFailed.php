<?php

namespace App\Panels\Ovira;

use App\Panels\Exceptions\PanelRequestFailed;

/**
 * An Ovira refusal, with the panel's own `code` / `field` kept as data.
 *
 * Ovira answers every failure as `{"error": "…", "code": "…", "field": "…", "params": {…}}`: `error` is
 * a sentence for the operator (and may be reworded), `code` is the machine-readable reason (only on some
 * failures), `field` names the bad request field. Everything that DECIDES — adopting a client whose
 * name is taken, retrying with a device cap inside the account's limit, the Persian sentence a seller is
 * shown — reads these two, never the English words. The message keeps `[key]` for the log and for
 * ProvisionErrorText, which cannot hold the exception object.
 */
class OviraRequestFailed extends PanelRequestFailed
{
    /**
     * @param  array<string,mixed>  $params  Ovira's `params` (token_ip: ip; account_blocked: reason)
     */
    public function __construct(
        string $message,
        int $status = 0,
        public readonly ?string $errorCode = null,
        public readonly ?string $field = null,
        public readonly array $params = [],
        bool $login = false,
    ) {
        // `login`: the refusal is about the TOKEN or the caller's address (a dead token, a closed Allowed-IPs
        // list, the lockout that follows them), not about the one client asked for — PanelRequestFailed reads it
        // as «host-wide», so a bulk read stops at the first one instead of asking again for every account.
        parent::__construct($message, $status, $login);
    }

    /** The seller-facing sentence for this refusal, or null when there is none. */
    public function persian(): ?string
    {
        return OviraErrors::persian(OviraErrors::keyFor($this->errorCode, $this->field, $this->status), $this->getMessage());
    }
}
