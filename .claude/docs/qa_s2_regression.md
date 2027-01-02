# S2 — Repeatable regression net (2026-12-06)

Run: `C:\xampp\php\php.exe tools\test_all.php` (all, ~2.5 min) or `--fast` (without the role matrix). Needs only MySQL. Everything runs against the scratch DB `restaurant_test`
(rebuilt from the live schema by `tools/lib/scratch_db.php`; `TEST_REBUILD=1` forces it; the harness refuses any DB not ending in `_test`). Live data is never touched.
Harness: `tools/lib/boot.php` boots the real CodeIgniter from the CLI (models, libraries, helpers, `Audit`) with a stand-in session (`tools/lib/Harness_session.php`); fixtures in `tools/lib/fixtures.php` (`ZZTEST` prefix, `fx_reset()` truncates the scratch tables).

| Script | Covers | Rows |
|---|---|---|
| `test_money.php` | tip/IVA rounding, USD derivation, equal split (floor + remainder; ~800 random/boundary splits: parts sum to the parent to the cent), split/undo guards | 28 |
| `test_stock.php` | send/void/swap stock, exact-restock snapshot, ingredient short/boundary, paid/split bills, PARALLEL sends (12 procs) and voids (8 procs) with a start barrier | 64 |
| `test_cash.php` | one open session, window boundaries (start inclusive, closed end exclusive), midnight, 2 sessions/day, 10 parallel opens, open tab blocks closing | 24 |
| `test_roles.php` | every controller method x {none, deactivated, trabajador, administrador, super} (constructor gate observed in a child process + inline gates scanned + method run with empty input) vs `tools/lib/roles_expected.php`; a NEW public method fails until someone decides its role | 3 (201 methods) |
| `mutation_check.php` | re-injects 23 known bugs (`tools/lib/mutations.php`), each must make its script FAIL; always restores the file. **Never kill it mid-run** (a killed run leaves the mutation in the file: `git diff` and `grep "if( FALSE )" application` before committing) | 23 killed / 0 alive |

## Bugs the net found (all fixed in this stage)
- **Authorization holes (server did not enforce what the menu hides)**: a waiter (`trabajador`) could change the exchange rate (`Dollar_exchange::save`, proven by a valid POST in the scratch DB), edit bank accounts, read purchase invoices (costs) and the dish list, open/save monthly goals, read pack costs (`Products::packs`) and four dashboard graph endpoints (sales trend, top sold, payment methods, new clients). Now admin-only (`No se encontro resultado para esta pagina`). The waiter's read-only recipe page no longer links to the admin-only dish list.
- Test-harness findings (not app bugs): the first parallel tests could not oversell because workers did not start together; fixed with a start barrier, after which the "rows not locked" mutation is killed.

## Known limits
- `test_roles` classifies gates, it does not exercise write paths with valid data; method bodies are run with empty input. Browser pass (admin + waiter, desktop + 390px) is still manual.
- Pure helpers `Products::importYesNo/importNumber` are public routes without data access (left open on purpose).
- Printing, sessions over HTTP and web access keep their own scripts (`test_sessions.php`, `test_web_access.php`, `fake_printer.php`).
