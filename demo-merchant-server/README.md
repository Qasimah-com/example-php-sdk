# Demo merchant server (PHP)

For the overall flow see [Getting started](../../../../docs/getting-started.md); for installing and
configuring the SDK in your own server see the [PHP SDK README](../../README.md).

The backend of the Angular and React demo stores, written with the Qasimha PHP SDK
(`qasimha/php-sdk`) — the part every merchant writes, and the only place the secret key lives. It
implements the same HTTP API as the Node reference
([`docs/demo-merchant-backend.md`](../../../../docs/demo-merchant-backend.md)), so the demo stores
run unchanged against it; `GET /api/demo/info` answers `{ "mode": …, "backend": "php" }`.

Plain PHP 8.1+, no framework: a single front controller (`public/index.php`) on PHP's built-in
server, Guzzle as the SDK's PSR-18 transport, and the SDK itself from `../..` through a Composer
path repository.

## Run in mock mode (no keys)

Without `QASIMHA_API_KEY` the backend talks to the mock Qasimha
(`sdks/node/examples/demo-merchant-server/mock-qasimha.mjs`): a stand-in API and hosted checkout
where the presenter picks the outcome.

Build the widget once (the backend serves its bundle at `/api/qasimha/widget.js`), from the
repository root:

```bash
npm --prefix widget ci && npm --prefix widget run build
```

### With Docker

```bash
cd sdks/php/examples/demo-merchant-server
docker compose up --build              # backend on 127.0.0.1:4300, mock Qasimha on 127.0.0.1:4301
```

The SDK accepts plain `http` only for `localhost`, so the compose file runs the mock in a
`node:22-alpine` container and gives the PHP container `network_mode: "service:mock"`: both share
one `localhost`. Both ports are published on the mock service, bound to `127.0.0.1`.
`BACKEND_PORT` and `MOCK_PORT` move them (`BACKEND_PORT=4310 MOCK_PORT=4311 docker compose up`).

### Without Docker

PHP 8.1+ with `ext-curl`, `ext-json`, `ext-mbstring`, Composer and Node 18+:

```bash
node ../../../node/examples/demo-merchant-server/mock-qasimha.mjs &   # mock Qasimha on :4301
composer install
php server.php                     # or: composer start
```

`php server.php` logs the start line and runs `php -S 127.0.0.1:4300 -t public public/index.php`;
running that command yourself works too. Any web server that sends every request to
`public/index.php` does as well.

## Run live with sandbox keys

```bash
QASIMHA_API_KEY=sk_test_… QASIMHA_PUBLISHABLE_KEY=pk_test_… QASIMHA_WEBHOOK_SECRET=whsec_… \
  docker compose up --build
# or without Docker:
QASIMHA_API_KEY=sk_test_… QASIMHA_PUBLISHABLE_KEY=pk_test_… php server.php
```

The SDK picks the sandbox host from the `sk_test_` prefix; `QASIMHA_BASE_URL` overrides it. In
compose the mock container still starts (the backend shares its network) but is not used.

| Variable | Default | |
|---|---|---|
| `QASIMHA_API_KEY` | — | `sk_test_…`. Unset → mock mode (`sk_test_mockdemo` / `pk_test_mockdemo`). |
| `QASIMHA_PUBLISHABLE_KEY` | — | `pk_test_…`, handed to the browser for plan quotes. |
| `QASIMHA_BASE_URL` | per key prefix | API host override; also returned as `apiBaseUrl` in the config. |
| `QASIMHA_WEBHOOK_SECRET` | — | `whsec_…` of your webhook endpoint. |
| `STORE_ORIGIN` | `http://localhost:4200` | Origin used to build the return URLs (`/checkout/return`, `/cart`). |
| `APP_RETURN_SCHEME` | `qasimhademo` | URL scheme of the mobile demo app, for `"client": "app"` checkouts. |
| `PORT` / `HOST` | `4300` / `127.0.0.1` | Listen address (`0.0.0.0` inside the container only). |
| `MOCK_QASIMHA_URL` | `http://localhost:4301` | The mock Qasimha, in mock mode. |
| `BACKEND_PORT` / `MOCK_PORT` | `4300` / `4301` | Compose only: the published ports. |

## Endpoints

| Endpoint | Does | PHP SDK call |
|---|---|---|
| `GET /api/qasimha/config` | Publishable key, language, presentation, return URLs, widget URL; `apiBaseUrl` when not the default host. Never the secret key. | — |
| `GET /api/demo/info` | `{ "mode": "mock" \| "live", "backend": "php" }` | — |
| `GET /api/products` | The catalogue, read from `sdks/demo-catalogue.json`. | — |
| `POST /api/checkout` | `{ items: [{ productId, quantity }], customer, language, client? }` → prices the basket from the catalogue (`400 INVALID_BASKET` otherwise) and returns `201 { orderId, orderReferenceId, paymentUrl, merchantUrl }`. `client: "app"` returns to `{APP_RETURN_SCHEME}://qasimha/return` (success, failure) and `…/cancel` instead of the web store; `merchantUrl` echoes the set used. | `checkout()->createSession()` on the client of the request language |
| `GET /api/orders/{id}` | `{ id, orderReferenceId, status, paid, totalAmount, instalments, createdAt, confirmedAt }`. The store shows "paid" only from this. | `orders()->get()` |
| `POST /api/webhooks/qasimha` | Verifies the signature on the raw body (`php://input`) → `200 { received: true }` or `400 INVALID_SIGNATURE`. | `webhooks()->constructEvent()` |
| `GET /api/qasimha/widget.js` | `widget/dist/qasimha-widget.js` (`404 WIDGET_NOT_BUILT` until built). | — |
| `GET /api/qasimha/fonts/{name}.woff2` | `widget/dist/fonts/*.woff2` when present; names `[A-Za-z-]+` only. | — |

There is one SDK client per language (`ar`, `en`): its `Accept-Language` decides the language of
the hosted checkout and of API error messages. SDK errors become `422` (API 4xx, or refused locally
by the SDK's validation) or `502` (5xx, transport) with
`{ error, message, fields: [{ field, message }], requestId }`.

Logs are one JSON line per event on stderr — `DEMO_MERCHANT_SERVER_STARTED` (mode, API host,
`maskedKey()`), `CHECKOUT_SESSION_CREATED`, `CHECKOUT_SESSION_FAILED`, `ORDER_CONFIRMATION_READ`,
`WEBHOOK_RECEIVED`, `WEBHOOK_REJECTED` — and never contain a key or customer data. In live mode the
SDK's own request log is added with an `[sdk]` prefix.

## Point a demo store at it

The demo stores (`web/angular`, and `web/react` where present) proxy `/api` to
`http://localhost:4300`. Stop any other backend on that port, start this one (mock mode needs the
mock on 4301), then start the store instead of `npm run server`:

```bash
cd web/angular && npm ci && npm run demo          # http://localhost:4200
```

`GET /api/demo/info` tells which backend answered. With this backend on :4300 and the mock on
:4301, `npm run e2e` in `web/angular` reuses it and runs the store's ten end-to-end flows.

## Verify

```bash
QASIMHA_WEBHOOK_SECRET=whsec_test_0123456789abcdef docker compose up --build -d
node ../../../../tools/demo-backend-contract-test.mjs        # 29 checks; BACKEND_URL for another port
docker compose down
```
