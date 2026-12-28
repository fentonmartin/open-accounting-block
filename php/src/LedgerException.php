<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/** A refused operation. `$code` is a stable machine-readable string shared with the conformance cases. */
final class LedgerException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
