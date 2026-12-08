<?php

namespace App\Panels\Exceptions;

use RuntimeException;

/**
 * A panel refused a request, carrying the status it refused with.
 *
 * Every adapter already threw a RuntimeException whose MESSAGE embedded the status («Marzban
 * getAccount failed (HTTP 404): …»), which is fine for a log and useless for a decision — and there
 * is one decision in this codebase that turns entirely on it.
 *
 * `getAccounts()` reads a page of accounts and reports which ones the panel does not have. A 404 on
 * a user read is a definitive answer: that account is not there, and the vanished-service detector
 * should count it. Every OTHER failure — a 5xx, a dead token answering 401, a permission answering
 * 403, a proxy timing out, a fork returning something unparseable — is NO answer, and counting it as
 * an absence is how a shop gets told a customer's service has vanished while the seller is looking
 * straight at it in the panel.
 *
 * Distinguishing those by regexing the message is the stringly-typed version of this class, and it
 * would break the first time somebody reworded a `sprintf`. So the status travels as data.
 */
class PanelRequestFailed extends RuntimeException
{
    /**
     * @param  bool  $login  the request that failed was the adapter signing in, not a read or a write
     */
    public function __construct(string $message, public readonly int $status = 0, public readonly bool $login = false)
    {
        parent::__construct($message);
    }

    /** The statuses a gateway or CDN answers with when the panel behind it does not. */
    private const GATEWAY = [502, 503, 504, 520, 521, 522, 523, 524, 525, 526];

    /** Is this a gateway answering for a panel that did not? */
    public function isGatewayFailure(): bool
    {
        return in_array($this->status, self::GATEWAY, true);
    }

    /**
     * Is this failure about the panel as a whole rather than the one thing that was asked for?
     *
     * A gateway error and a refused login both hold for the next request too. A bulk read that asks
     * account by account stops at the first of these instead of collecting one per account — three
     * panels behind one CDN answering 502 for fifteen seconds were
     * hundreds of errors, most of them the same page for different accounts.
     */
    public function isHostWide(): bool
    {
        return $this->login || $this->isGatewayFailure();
    }

    /**
     * Does this refusal actually tell us the thing is not there?
     *
     * 404 only. 410 Gone is not included because no panel in this fleet emits it, and a status
     * nobody sends is a branch nobody tests.
     */
    public function isNotFound(): bool
    {
        // Never a login: a 404 there is a wrong panel address, and says nothing about any account.
        return ! $this->login && $this->status === 404;
    }

    /**
     * Did the panel reject the REQUEST itself — an answer a retry of the same request will get again?
     *
     * The client-error statuses that describe the request: 400, 409 and 422 (a validation or policy
     * refusal — PasarGuard's «Expire cannot exceed 1.17 months from now») plus a not-found. NOT 401
     * or 403 (a credential the seller can fix, after which the same request succeeds), 408 or 429
     * (timing), and never 0 (no status at all, so no answer).
     */
    public function isRejection(): bool
    {
        return ! $this->login && ($this->isNotFound() || in_array($this->status, [400, 409, 410, 422], true));
    }
}
