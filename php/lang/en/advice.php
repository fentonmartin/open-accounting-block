<?php
declare(strict_types=1);

// Plain-language advice for the ledger health checks (English). Same keys as php/lang/id/advice.php.
// :count is the number of findings of the check, :amount the money involved when it can be worked out.
// Written for an owner who does not know accounting; an accountant can review it here without touching code.
return [
    'summary' => [
        'green' => 'No problems. Your books agree with themselves on everything that was checked.',
        'yellow' => 'Some things deserve a look. Nothing is broken, but the reports may not be reliable until they are settled.',
        'red' => 'Something is wrong in the books. Reports can be off until it is fixed.',
    ],
    'generic' => [
        'title' => 'Check: :check',
        'what' => ':count thing(s) need a look.',
        'why' => 'Usual causes are imported data, a change made directly in the database, or a posting that stopped halfway.',
        'impact' => 'Reports may not match your documents until this is settled.',
        'how' => 'Open the list and compare each item with the document it came from.',
    ],
    'fixes' => [
        'reclassify' => 'Move the amount to the right account (adds a correcting entry; nothing is deleted)',
        'reverse' => 'Reverse what is left behind (adds a reversing entry; nothing is deleted)',
        'recalculate' => 'Recalculate the cost of goods on that sale',
        'review' => 'A person has to decide; share this with your accountant',
        'repost' => 'Post it again (shown first; adds an entry, deletes nothing)',
        'resave' => 'Open the document and save it again so it is posted',
    ],
    'causes' => [
        'auto_journal_off' => 'Automatic posting is switched off, so new documents are not posted.',
        'posting_failed' => 'Posting failed or was skipped. The application kept working when it failed, so look for the error in its log.',
    ],
    'checks' => [
        'unbalanced' => [
            'title' => 'Entries that do not balance',
            'what' => ':count entry(ies) have debits that differ from credits.',
            'why' => 'The engine refuses such an entry when it is made, so it usually comes from an old import, a change made directly in the database, or a process that stopped halfway. Books that do not balance cannot be trusted for profit or for the balance sheet.',
            'impact' => 'The difference is about :amount.',
            'how' => 'Open the entry and decide which side is right, usually by looking at the document it came from, then correct it with a new entry. A person has to decide the side, so share this finding with your accountant.',
        ],
        'missing_account' => [
            'title' => 'Entries pointing at an account that is not there',
            'what' => ':count entry line(s) use an account that was deleted, is unknown, or belongs to another company.',
            'why' => 'An account was deleted or replaced after transactions were posted to it, or the data came from an import.',
            'impact' => 'The amount on those lines does not show under any account in the reports.',
            'how' => 'Move the lines to the right account with a reclassification. A correcting entry is added; the old entry stays.',
        ],
        'header_posting' => [
            'title' => 'Transactions posted on a parent account',
            'what' => ':count parent account(s), which should only group their sub-accounts, received transactions directly.',
            'why' => 'A parent account should only add up its sub-accounts. Amounts posted on it can be counted twice or go missing in a report.',
            'impact' => 'Those parent accounts hold about :amount.',
            'how' => 'Move the postings to the right sub-account with a reclassification.',
        ],
        'type_mismatch' => [
            'title' => 'Sub-accounts of a different type than their parent',
            'what' => ':count sub-account(s) have a different type from their parent, for example an expense under an asset.',
            'why' => 'The wrong parent was chosen when the account was made.',
            'impact' => 'Amounts move between the balance sheet and the profit and loss report.',
            'how' => 'Change the parent or the type of the account. Check with your accountant first, because it changes the reports.',
        ],
        'orphan_posting' => [
            'title' => 'Entries left behind by deleted documents',
            'what' => ':count deleted document(s) still have entries in the books.',
            'why' => 'A document was deleted while automatic posting was off, or the deletion failed to reverse its entries.',
            'impact' => 'About :amount still counts in the reports with no document behind it.',
            'how' => 'Reverse the entries of that document. This adds a reversing entry; nothing is deleted.',
        ],
        'wrong_side' => [
            'title' => 'Balance on the unusual side',
            'what' => ':count account(s) have a negative balance, for example stock or customer debt below zero.',
            'why' => 'More went out than came in, often because a document was not posted or things were entered in the wrong order.',
            'impact' => 'The balance sheet shows a figure that cannot be right (about :amount).',
            'how' => 'Look at the latest transactions on the account. It is often fixed by posting a document that was missed.',
        ],
        'inventory_source' => [
            'title' => 'Inventory touched by the wrong kind of transaction',
            'what' => ':count kind(s) of transaction that should not touch inventory have left a balance there.',
            'why' => 'A non-stock transaction, such as an expense or a payment, was posted to the inventory account.',
            'impact' => 'The inventory value on the balance sheet is off by about :amount.',
            'how' => 'Move the amount to the account it belongs to with a reclassification, then compare inventory with the stock value.',
        ],
        'inventory_gap' => [
            'title' => 'Inventory in the books differs from the stock',
            'what' => 'The inventory account does not equal the value of the stock on hand.',
            'why' => 'Stock changed without an entry, or an entry was posted without a stock movement.',
            'impact' => 'The inventory value on the balance sheet is off by about :amount.',
            'how' => 'Find the difference by looking at the latest stock movements, then post a correction so the two agree.',
        ],
        'sale_cost_short' => [
            'title' => 'Cost of goods sold is too low',
            'what' => ':count sale(s) were posted with a cost lower than the cost they would get now.',
            'why' => 'The sale happened before the purchase, or before the cost was known, and nothing corrected it afterwards.',
            'impact' => 'Profit is too high by about :amount.',
            'how' => 'Recalculate the cost of goods on those sales. The old entry is reversed and a new one is posted on the date of the sale.',
        ],
        'missing_posting' => [
            'title' => 'Documents with no entry',
            'what' => ':count document(s) (sales, purchases, payments, expenses and the like) exist but are not in the books.',
            'why' => 'Posting happens after a document is saved and never stops the till. If it failed, or automatic posting was off at that moment, the document did not reach the books.',
            'impact' => 'About :amount of transactions are missing from the reports, so profit, cash and the balance sheet can be off by that much.',
            'how' => 'Check the cause above. For sales, purchases and expenses the host can post them again after showing what will change. For other documents, open each one and save it again.',
        ],
    ],
];
