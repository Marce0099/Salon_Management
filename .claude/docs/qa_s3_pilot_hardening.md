# S3 — Pilot hardening (2026-12-06)

New harness: `tools/lib/http.php` + `router.php` start real `php -S` servers on the scratch DB (`restaurant_test`), so the REAL app code is exercised over HTTP
(login, form tokens, sessions, JSON, redirects). Windows PHP has no worker pool: 1 server = 1 request at a time, so N servers = N truly parallel requests.
Never leave the server's stdout/stderr as undrained pipes (php -S logs every request to stderr; the pipe fills up and the server wedges): `NUL` is used.
Note: requests of the SAME session are serialised by CI's database session driver (GET_LOCK), so races between different "phones" need different sessions.

| Script | Covers |
|---|---|
| `test_http_flow.php` (36) | wrong/empty/foreign tokens, malformed JSON, negative/huge quantities, SQL-ish ids, hostile request id, 12 rounds x 4 simultaneous `open_tab` on one table (2 phones), idempotent "Enviar a cocina" (retry, different cart, stock-emptying retry, no-id fallback, 4 parallel identical), PHP warnings must not corrupt AJAX JSON |
| `test_http_pay.php` (34) | checkout permissions, underpay/negative/tip/method/unknown-bill abuse, browser-tampered prices ignored, tip/IVA/stock figures, replay + back button, 4 parallel taps from one phone, 8 rounds x 4 cashier sessions on one bill, pay vs move/merge/split (24 trials: charged = held), deterministic lock-order check, 12 h idle session -> 401 JSON / page redirect |
| `test_perf.php` (27) | 533 products, 2,000 sales, 400 closed tabs, 30,000 audit rows: 20 screens/endpoints < 1.5 s (all about 60-150 ms; dashboard about 100 ms), kitchen send, index use on 6 hot queries |
| `mutation_check.php` | +8 mutations for the above (all killed); one documented equivalent mutant (in-transaction duplicate check) |

## Bugs found and fixed
1. **Duplicate kitchen order on a retried send** (flaky Wi-Fi: answer lost, request repeated): the second request created a second order, took stock again and printed a second comanda. Fix: migration `restaurant_035_order_request_key.sql` (`orders_kitchen.request_key`, UNIQUE); the order screen sends a per-page random id (`rid`), the server derives `md5(rid|tab|bill|payload)`, answers "Este pedido ya estaba enviado" (same `id_order`, `duplicate: true`, no print, no stock) and checks BEFORE the stock pre-checks. Without `rid` (old cached page) nothing changes.
2. **Checkout with a stale form token** (double tap, retry, back button, second window) returned the whole HTML page; the screen showed "Ha ocurrido un error guardando los datos" and the cashier could not tell whether the bill was charged. Now background POSTs get JSON `{type:error, reload:true}` ("Esta pantalla ya no está vigente...") and the screen reloads itself.
3. **Deadlock checkout <-> merge/split/move of the same tab** (found by the parallel trials: raw `PDOException` dump in the answer): checkout locked one bill then the tab; Bills locked the tab's bills. All writers now lock the TAB ROW first, then its bills (`Bills_mdl::lockTab`, public; `Sales::register` calls it). `Bills` actions also retry twice and otherwise answer "Hay mucha actividad..." as JSON.
4. **PHP notices printed into JSON**: `index.php` runs in `development` mode (display_errors on), so any deprecation inside an AJAX handler broke the screen's JSON parser. display_errors is now off for `X-Requested-With: XMLHttpRequest` requests (errors still go to `application/logs`); `Sales::register` also casts the optional change fields to string (PHP 8.1 `str_replace(null)` deprecation).

## Scaling note (not a bug at pilot size)
The dashboard counts the sales of the OPEN cash session with per-sale queries: about 0.4 ms per sale (130-day session with 2,000 sales = 860 ms; a normal 1-3 day session is about 100 ms). Close the till daily.

## Browser pass (live app, 2026-12-06, desktop)
Waiter: opened table M8, took an order through the real screen (sent OK), replayed the identical request through the page (answered "ya estaba enviado", no second order), a new id created a new order; stock 24 -> 21 -> restored to 24 after voiding the 3 test lines and releasing the table. Admin: checkout page JS still parses, a stale token answers the reload JSON. 390px phone layout not re-checked (no layout changes).

## Not covered / still open
- UX pass from real pilot feedback (Spanish copy, touch sizes): needs the pilot.
- Phone IP change / idle session over Apache: `tools/test_sessions.php` (needs a login; run separately).
- Idempotency covers "Enviar a cocina"; floor `open_tab`, bills actions and checkout were already safe (row locks / single-use token / status checks).
