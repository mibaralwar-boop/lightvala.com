# Financial and stock reconciliation

No journal, payroll, stock or financial schema code is changed. The full existing real-DB regression suite is the baseline.

## Example in integer paise

| Event | Debit | Credit | Amount |
|---|---|---|---:|
| Verified earned wage | WAGE_EXP | WAGES_PAYABLE (worker) | 80000 |
| Cash advance issued | WORKER_ADV (worker) | CASH | 30000 |
| Advance applied at settlement | WAGES_PAYABLE | WORKER_ADV | 30000 |
| Remaining cash wage paid | WAGES_PAYABLE | CASH | 50000 |

Every entry balances. End state: wages payable 0, advance outstanding 0, cash down 80000, wage expense 80000. Applying an advance is not a second expense or cash payout. This table is an explanatory worked example, not a new production posting.

Executed regression WorkflowTest::testAdvancePaymentLedgerAndCashbookOnce uses actual fixture values: earned 400000 paise, cash advance 50000, UPI advance 100000, advance offsets and cash settlement; duplicate key does not create a third cash movement; trial balance remains balanced and earned wages alone enter P&L. DatabaseEngineTest asserts append-only journal application code. Tenant tests prevent foreign worker/site/party references.

Stock regression starts with 100, dispatches 50, receives 48 (2 remain on vehicle), transfers 10 between sites, returns 35 good and 3 damaged, then returns vehicle's 2. Final warehouse 87 + damaged 3 + second site 10 = 100. First site/vehicle 0; excess return rejected. No serialized-asset or costing subledger is invented here.

Existing OpsTest/ReleaseRunnerTest cover encrypted backups, verification, separate-database restore, migration failures and rollback/recovery. Test failures intentionally induced inside these tests are not production failures. Bank reconciliation, quotes/invoices/refunds UI, fiscal/tax rules and configurable overtime still require separate completed workflows and accountant/owner acceptance.
