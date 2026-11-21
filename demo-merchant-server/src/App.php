<?php

declare(strict_types=1);

namespace QasimhaDemo;

use InvalidArgumentException;
use JsonException;
use Qasimha\Client;
use Qasimha\Exception\QasimhaException;
use Qasimha\Exception\ValidationException;
use Qasimha\Exception\WebhookSignatureException;
use Qasimha\Model\Enum\OrderStatus;
use Qasimha\Model\FieldError;
use Throwable;

/**
 *   GET  /api/qasimha/config    → what the web SDK needs (publishable key, language, return URLs)
 *   GET  /api/demo/info         → { mode, backend }
 *   GET  /api/products          → the store catalogue
 *   POST /api/checkout          → prices the basket and creates the Qasimha session (secret key)
 *   GET  /api/orders/{id}       → confirms an outcome with orders->get before the store shows "paid"
 *   POST /api/webhooks/qasimha  → verifies and logs Qasimha webhooks
 *   GET  /api/qasimha/widget.js → the on-site messaging widget bundle (a CDN in production)
 */
final class App
{
    private const BODY_LIMIT = 65536;
    private const REASONS = [
        200 => 'OK', 201 => 'Created', 400 => 'Bad Request', 404 => 'Not Found', 413 => 'Content Too Large',
        422 => 'Unprocessable Content', 500 => 'Internal Server Error', 502 => 'Bad Gateway',
    ];
    private const PAID = [OrderStatus::CONFIRMED, OrderStatus::FULLY_FULFILLED, OrderStatus::PARTIALLY_FULFILLED];

    /** @var array<string, Client> */
    private array $clients = [];

    public function __construct(private readonly Settings $settings)
    {
    }

    public function handle(string $method, string $path): void
    {
        try {
            $this->route($method, $path);
        } catch (Throwable $error) {
            Log::write('error', 'REQUEST_FAILED', ['path' => $path, 'message' => $error->getMessage()]);
            $this->json(500, ['error' => 'INTERNAL_ERROR']);
        }
    }

    private function route(string $method, string $path): void
    {
        if ($method === 'GET' && $path === '/api/qasimha/config') {
            $this->config();
        } elseif ($method === 'GET' && preg_match('#^/api/qasimha/fonts/([A-Za-z-]+\.woff2)$#', $path, $font) === 1) {
            $this->file($this->settings->fontsDir() . '/' . $font[1], 'font/woff2', 'max-age=86400', 'NOT_FOUND');
        } elseif ($method === 'GET' && $path === '/api/qasimha/widget.js') {
            $this->file(
                $this->settings->widgetBundle(),
                'text/javascript; charset=utf-8',
                'no-cache',
                'WIDGET_NOT_BUILT'
            );
        } elseif ($method === 'GET' && $path === '/api/demo/info') {
            $this->json(200, ['mode' => $this->settings->mode, 'backend' => 'php']);
        } elseif ($method === 'GET' && $path === '/api/products') {
            $this->json(200, ['products' => Catalogue::load($this->settings->catalogueFile())->products]);
        } elseif ($method === 'POST' && $path === '/api/checkout') {
            $this->checkout();
        } elseif ($method === 'GET' && preg_match('#^/api/orders/([0-9a-fA-F-]{36})$#', $path, $order) === 1) {
            $this->order($order[1]);
        } elseif ($method === 'POST' && $path === '/api/webhooks/qasimha') {
            $this->webhook();
        } else {
            $this->json(404, ['error' => 'NOT_FOUND']);
        }
    }

    private function config(): void
    {
        $body = [
            'publicKey' => $this->settings->publicKey,
            'language' => 'ar',
            'presentation' => 'redirect',
            'merchantUrl' => $this->settings->merchantUrl,
            'widget' => ['scriptUrl' => '/api/qasimha/widget.js'],
        ];
        if ($this->settings->plansBaseUrl !== null) {
            $body['apiBaseUrl'] = $this->settings->plansBaseUrl;
        }
        $this->json(200, $body);
    }

    private function checkout(): void
    {
        $raw = $this->rawBody();
        if ($raw === null) {
            return;
        }
        try {
            $body = $raw === '' ? [] : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->json(400, ['error' => 'INVALID_JSON', 'message' => 'The body is not JSON']);
            return;
        }
        $body = is_array($body) ? $body : [];
        $lang = ($body['language'] ?? null) === 'en' ? 'en' : 'ar';
        $returnTo = ($body['client'] ?? null) === 'app'
            ? $this->settings->appMerchantUrl
            : $this->settings->merchantUrl;
        try {
            $basket = Catalogue::load($this->settings->catalogueFile())->priceBasket($body['items'] ?? null);
        } catch (InvalidArgumentException $error) {
            $this->json(400, ['error' => 'INVALID_BASKET', 'message' => $error->getMessage()]);
            return;
        }

        $c = is_array($body['customer'] ?? null) ? $body['customer'] : [];
        $orderReferenceId = sprintf(
            'DEMO-%s-%s',
            strtoupper(base_convert((string) self::nowMs(), 10, 36)),
            strtoupper(bin2hex(random_bytes(2)))
        );
        $address = [
            'firstName' => $c['firstName'] ?? null,
            'lastName' => $c['lastName'] ?? null,
            'line1' => self::filled($c['line1'] ?? null) ?? 'King Fahd Road',
            'city' => self::filled($c['city'] ?? null) ?? 'Riyadh',
            'countryCode' => 'SA',
            'phoneNumber' => $c['phoneNumber'] ?? null,
        ];
        $consumer = [
            'firstName' => $c['firstName'] ?? null,
            'lastName' => $c['lastName'] ?? null,
            'phoneNumber' => $c['phoneNumber'] ?? null,
        ];
        $email = self::filled($c['email'] ?? null);
        if ($email !== null) {
            $consumer['email'] = $email;
        }
        $items = [];
        foreach ($basket['items'] as $line) {
            $product = $line['product'];
            $items[] = [
                'referenceId' => $product['id'],
                'name' => $product['name'][$lang] ?? $product['id'],
                'type' => 'physical',
                'sku' => $product['sku'],
                'quantity' => $line['quantity'],
                'unitPrice' => (float) $product['price'],
                'totalAmount' => $line['totalAmount'],
            ];
        }

        try {
            $session = $this->client($lang)->checkout()->createSession([
                'orderReferenceId' => $orderReferenceId,
                'totalAmount' => $basket['total'],
                'shippingAmount' => $basket['shipping'],
                'description' => 'Web SDK demo order',
                'items' => $items,
                'consumer' => $consumer,
                'shippingAddress' => $address,
                'billingAddress' => $address,
                'merchantUrl' => $returnTo,
            ]);
        } catch (QasimhaException $error) {
            $this->sdkError($error, 'CHECKOUT_SESSION');
            return;
        }
        Log::write('info', 'CHECKOUT_SESSION_CREATED', [
            'orderId' => $session->orderId,
            'orderReferenceId' => $orderReferenceId,
            'total' => $basket['total'],
            'mode' => $this->settings->mode,
        ]);
        $this->json(201, [
            'orderId' => $session->orderId,
            'orderReferenceId' => $orderReferenceId,
            'paymentUrl' => $session->paymentUrl,
            'merchantUrl' => $returnTo,
        ]);
    }

    private function order(string $id): void
    {
        try {
            $order = $this->client('ar')->orders()->get($id);
        } catch (QasimhaException $error) {
            $this->sdkError($error, 'ORDER_READ');
            return;
        }
        Log::write('info', 'ORDER_CONFIRMATION_READ', ['orderId' => $id, 'status' => $order->status]);
        $this->json(200, [
            'id' => $order->id,
            'orderReferenceId' => $order->orderReferenceId,
            'status' => $order->status,
            'paid' => in_array($order->status, self::PAID, true),
            'totalAmount' => $order->totalAmount,
            'instalments' => $order->instalments,
            'createdAt' => $order->createdAt,
            'confirmedAt' => $order->confirmedAt,
        ]);
    }

    private function webhook(): void
    {
        $raw = $this->rawBody();
        if ($raw === null) {
            return;
        }
        try {
            $event = $this->client('ar')->webhooks()->constructEvent($raw, self::requestHeaders());
        } catch (Throwable $error) {
            $reason = $error instanceof WebhookSignatureException ? $error->reason : $error->getMessage();
            Log::write('warn', 'WEBHOOK_REJECTED', ['reason' => $reason]);
            $this->json(400, ['error' => 'INVALID_SIGNATURE']);
            return;
        }
        Log::write('info', 'WEBHOOK_RECEIVED', [
            'eventId' => $event->id,
            'type' => $event->type,
            'orderId' => $event->orderId,
        ]);
        $this->json(200, ['received' => true]);
    }

    private function sdkError(QasimhaException $error, string $action): void
    {
        Log::write('warn', $action . '_FAILED', [
            'code' => $error->errorCode,
            'httpStatus' => $error->httpStatus,
            'requestId' => $error->requestId,
        ]);
        $refused = $error instanceof ValidationException
            || ($error->httpStatus !== null && $error->httpStatus < 500);
        $this->json($refused ? 422 : 502, [
            'error' => $error->errorCode ?? 'QASIMHA_ERROR',
            'message' => $error->getMessage(),
            'fields' => array_map(
                static fn (FieldError $field): array => ['field' => $field->field, 'message' => $field->message],
                $error->errors
            ),
            'requestId' => $error->requestId,
        ]);
    }

    private function client(string $language): Client
    {
        return $this->clients[$language] ??= $this->settings->client($language);
    }

    private function rawBody(): ?string
    {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::BODY_LIMIT) {
            $this->json(413, ['error' => 'BODY_TOO_LARGE']);
            return null;
        }
        $raw = file_get_contents('php://input', false, null, 0, self::BODY_LIMIT + 1);
        if ($raw === false || strlen($raw) > self::BODY_LIMIT) {
            $this->json(413, ['error' => 'BODY_TOO_LARGE']);
            return null;
        }

        return $raw;
    }

    private function file(string $path, string $contentType, string $cacheControl, string $missing): void
    {
        if (!is_file($path)) {
            $body = ['error' => $missing];
            if ($missing === 'WIDGET_NOT_BUILT') {
                $body['message'] = 'Run npm --prefix widget ci && npm --prefix widget run build';
            }
            $this->json(404, $body);
            return;
        }
        self::status(200);
        header('Content-Type: ' . $contentType);
        header('Cache-Control: ' . $cacheControl);
        header('Content-Length: ' . filesize($path));
        readfile($path);
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body): void
    {
        self::status($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function status(int $status): void
    {
        $protocol = $_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1';
        header(sprintf('%s %d %s', $protocol, $status, self::REASONS[$status] ?? ''), true, $status);
    }

    /** @return array<string, string> */
    private static function requestHeaders(): array
    {
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                return $headers;
            }
        }
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (is_string($value) && str_starts_with((string) $name, 'HTTP_')) {
                $headers[(string) $name] = $value;
            }
        }

        return $headers;
    }

    private static function filled(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
