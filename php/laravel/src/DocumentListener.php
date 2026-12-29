<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Laravel;

use OpenAccountingBlock\Ledger;

/**
 * Forwards a document event to Documents::sync(), or to Documents::delete() when the document is gone.
 * Register it as a listener for each event class; handle() is the method Laravel calls.
 *
 * Handling the same event twice changes nothing: Documents::sync() makes the entries exactly what the event says.
 * A refusal from the ledger (LedgerException) is not swallowed, so the host sees it and can queue a retry.
 */
final class DocumentListener
{
    public function __construct(private Ledger $ledger, private ?string $defaultCompany = null)
    {
    }

    /** @return array<string,int> the report of the sync or delete */
    public function handle(DocumentEvent $event): array
    {
        $company = $event->company() ?? $this->defaultCompany;
        $books = $company === null ? $this->ledger : $this->ledger->company($company);
        $documents = $books->documents();
        if ($event->deleted()) {
            return $documents->delete($event->kind(), $event->id());
        }
        return $documents->sync($event->kind(), $event->id(), $event->revision(), $event->entries());
    }
}
