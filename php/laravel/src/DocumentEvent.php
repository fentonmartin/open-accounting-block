<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Laravel;

/**
 * What a host's document event must tell the ledger. The host decides how its own events implement this; the adapter
 * knows nothing about the host's tables.
 *
 * Example: a sale event answers kind() = "sales", id() = "S-1001", revision() = 3, deleted() = false and entries() =
 * the entries the sale should have now (built with Sale::entries()).
 */
interface DocumentEvent
{
    /** The document kind, one of the kinds the ledger knows (sales, purchases, ...). */
    public function kind(): string;

    /** The document id, stable for the life of the document. */
    public function id(): string;

    /** Grows with every edit of the document. */
    public function revision(): int;

    /** True when the document was deleted: its entries are taken back. */
    public function deleted(): bool;

    /**
     * The entries the document should have now: date, lines[{account,debit,credit,memo?}], optional memo.
     *
     * @return array<int,array<string,mixed>>
     */
    public function entries(): array;

    /** The company that owns the document, or null for the configured default. */
    public function company(): ?string;
}
