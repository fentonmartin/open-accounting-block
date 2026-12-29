<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * The books of one company: the same methods as Ledger, scoped to that company.
 *
 * Obtained with Ledger::company($id). Every call is forwarded to a ledger bound to the company, so accounts, roles,
 * keys, entries, reports and posting modes it touches are that company's alone.
 */
final class CompanyBooks
{
    public function __construct(private Ledger $scoped, private string $companyId)
    {
    }

    public function companyId(): string
    {
        return $this->companyId;
    }

    /** The ledger bound to this company, for classes that take a Ledger (Repair, HealthFix). */
    public function ledger(): Ledger
    {
        return $this->scoped;
    }

    /** @param array<int,mixed> $args */
    public function __call(string $method, array $args): mixed
    {
        if (!method_exists($this->scoped, $method)) {
            throw new \BadMethodCallException("no such method: $method");
        }
        return $this->scoped->$method(...$args);
    }
}
