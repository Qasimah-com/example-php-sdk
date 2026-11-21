<?php

declare(strict_types=1);

namespace QasimhaDemo;

use InvalidArgumentException;
use RuntimeException;

/**
 * The store's own price list, shared by every demo backend. The browser sends product ids and
 * quantities only; prices and totals are always computed here.
 */
final class Catalogue
{
    /**
     * @param list<array<string, mixed>> $products
     */
    private function __construct(public readonly array $products, public readonly float $shipping)
    {
    }

    public static function load(string $path): self
    {
        $json = @file_get_contents($path);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || !is_array($data['products'] ?? null)) {
            throw new RuntimeException("Cannot read the catalogue at $path");
        }

        return new self(array_values($data['products']), (float) ($data['shipping'] ?? 0));
    }

    /**
     * @return array{
     *     items: list<array{product: array<string, mixed>, quantity: int, totalAmount: float}>,
     *     subtotal: float, shipping: float, total: float
     * }
     * @throws InvalidArgumentException on an unknown product or a bad quantity
     */
    public function priceBasket(mixed $lines): array
    {
        if (!is_array($lines) || $lines === [] || !array_is_list($lines)) {
            throw new InvalidArgumentException('basket is empty');
        }
        $items = [];
        $subtotal = 0;
        foreach ($lines as $line) {
            $productId = is_array($line) ? ($line['productId'] ?? null) : null;
            $product = $this->find($productId);
            if ($product === null) {
                $shown = is_scalar($productId) ? (string) $productId : 'undefined';
                throw new InvalidArgumentException("unknown product $shown");
            }
            $quantity = self::quantity(is_array($line) ? ($line['quantity'] ?? null) : null);
            if ($quantity === null || $quantity < 1 || $quantity > 10) {
                throw new InvalidArgumentException('quantity must be 1–10');
            }
            $total = self::halalas((float) $product['price']) * $quantity;
            $subtotal += $total;
            $items[] = ['product' => $product, 'quantity' => $quantity, 'totalAmount' => (float) ($total / 100)];
        }
        $shipping = self::halalas($this->shipping);

        return [
            'items' => $items,
            'subtotal' => (float) ($subtotal / 100),
            'shipping' => (float) ($shipping / 100),
            'total' => (float) (($subtotal + $shipping) / 100),
        ];
    }

    /** @return array<string, mixed>|null */
    private function find(mixed $id): ?array
    {
        foreach ($this->products as $product) {
            if (is_string($id) && ($product['id'] ?? null) === $id) {
                return $product;
            }
        }

        return null;
    }

    private static function quantity(mixed $value): ?int
    {
        if (is_string($value) && is_numeric($value)) {
            $value += 0;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return $value >= 1 && $value <= 10 ? (int) $value : 0;
        }

        return null;
    }

    private static function halalas(float $riyals): int
    {
        return (int) round($riyals * 100);
    }
}
