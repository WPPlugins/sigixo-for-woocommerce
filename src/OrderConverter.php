<?php

declare(strict_types=1);

namespace Sigixo\WooCommerce;

/**
 * Converts a WooCommerce order, in the shape of its `wc/v3` REST resource, to the common order format
 * (`docs/pedido-tienda.md`): a root `order` object in camelCase, without the data the store does not report.
 *
 * It is the same computation the service performs for native webhooks; both are tested against the same fixtures.
 * It does not depend on WordPress: the store data and the region names, which native webhooks do not carry, are given
 * by the caller ({@see StoreDetails}).
 */
final class OrderConverter
{
    private const TAX_ID_KEYS = ['_billing_tax_id', 'billing_tax_id', '_billing_vat_number', '_billing_rut'];
    private const SCALE = 1000000;

    /**
     * Converts the order.
     *
     * @param array<string, mixed>  $rest       The order as returned by `GET /wc/v3/orders/{id}`, decoded as an array.
     * @param string|null           $store      The store URL, without a trailing slash; `null` if not reported.
     * @param array<string, string> $merchant   The store that sells, already in the common format; empty if not reported.
     * @param callable|null         $regionName Gives the name of a region from the country and the region code
     *                                          (`fn(string $country, string $code): string`); without it, the code is kept.
     *
     * @return array{order: array<string, mixed>} The document, ready for `json_encode`.
     *
     * @throws \InvalidArgumentException If the order has no `id`.
     */
    public static function convert(array $rest, ?string $store, array $merchant = [], ?callable $regionName = null): array
    {
        $id = self::str($rest, 'id') ?? throw new \InvalidArgumentException('The order has no id ($.id).');
        $billing = self::obj($rest, 'billing');
        $status = self::str($rest, 'status');
        $paidAt = self::date($rest, 'date_paid_gmt');
        $lines = self::items($rest, 'line_items');
        $shippingMethod = null;
        foreach (self::items($rest, 'shipping_lines') as $line) {
            $shippingMethod ??= self::str($line, 'method_title');
        }

        $order = self::compact([
            'platform' => 'woocommerce',
            'store' => $store === null || trim($store) === '' ? null : rtrim($store, '/'),
            'id' => $id,
            'number' => self::str($rest, 'number'),
            'status' => $status,
            'paid' => $paidAt !== null || $status === 'processing' || $status === 'completed',
            'createdAt' => self::date($rest, 'date_created_gmt'),
            'paidAt' => $paidAt,
            'currency' => self::str($rest, 'currency'),
            'merchant' => $merchant === [] ? null : $merchant,
            'customer' => self::object(self::compact([
                'name' => self::fullName($billing),
                'email' => self::str($billing, 'email'),
                'phone' => self::str($billing, 'phone'),
                'taxId' => self::taxId($rest),
            ])),
            'billingAddress' => self::address($billing, $regionName),
            'shippingAddress' => self::address(self::obj($rest, 'shipping'), $regionName),
            'items' => [...array_map(self::item(...), $lines), ...array_map(self::fee(...), self::items($rest, 'fee_lines'))],
            'shippingMethod' => $shippingMethod,
            'subtotal' => self::number(self::sum(array_map(static fn (array $line): ?int => self::units($line, 'subtotal'), $lines))),
            'discountTotal' => self::number(self::units($rest, 'discount_total')),
            'shippingTotal' => self::number(self::units($rest, 'shipping_total')),
            'taxTotal' => self::number(self::units($rest, 'total_tax')),
            'taxesIncluded' => false,
            'total' => self::number(self::units($rest, 'total')),
            'note' => self::str($rest, 'customer_note'),
        ]);

        return ['order' => $order];
    }

    /**
     * @param array<string, mixed> $line
     *
     * @return array<string, mixed>|\stdClass
     */
    private static function item(array $line): array|\stdClass
    {
        $subtotal = self::units($line, 'subtotal');
        $total = self::units($line, 'total');
        $quantity = self::units($line, 'quantity') ?? 0;
        $unit = $subtotal !== null && $quantity > 0 ? self::unitPrice($subtotal, $quantity) : self::units($line, 'price');

        return self::object(self::compact([
            'sku' => self::str($line, 'sku'),
            'name' => self::str($line, 'name'),
            'quantity' => self::number($quantity),
            'unitPrice' => self::number($unit),
            'discount' => self::number($subtotal === null || $total === null ? null : $subtotal - $total),
            'tax' => self::number(self::units($line, 'total_tax')),
            'total' => self::number($total),
        ]));
    }

    /**
     * Divides the line subtotal by its quantity, both in millionths, without multiplying the amount to avoid overflow.
     */
    private static function unitPrice(int $subtotal, int $quantity): int
    {
        return $quantity % self::SCALE === 0
            ? intdiv($subtotal, intdiv($quantity, self::SCALE))
            : (int) round($subtotal / ($quantity / self::SCALE));
    }

    /**
     * An additional order charge (`fee_lines`) as a line with quantity 1.
     *
     * @param array<string, mixed> $fee
     *
     * @return array<string, mixed>|\stdClass
     */
    private static function fee(array $fee): array|\stdClass
    {
        $total = self::units($fee, 'total');

        return self::object(self::compact([
            'name' => self::str($fee, 'name'),
            'quantity' => 1,
            'unitPrice' => self::number($total),
            'discount' => 0,
            'tax' => self::number(self::units($fee, 'total_tax')),
            'total' => self::number($total),
        ]));
    }

    /**
     * @param array<string, mixed>|null $a
     *
     * @return array<string, mixed>|\stdClass|null
     */
    private static function address(?array $a, ?callable $regionName): array|\stdClass|null
    {
        if ($a === null) {
            return null;
        }

        $region = self::str($a, 'state');
        $country = self::str($a, 'country');

        return self::object(self::compact([
            'name' => self::fullName($a),
            'company' => self::str($a, 'company'),
            'line1' => self::str($a, 'address_1'),
            'line2' => self::str($a, 'address_2'),
            'city' => self::str($a, 'city'),
            'region' => $region === null || $country === null || $regionName === null ? $region : $regionName($country, $region),
            'postalCode' => self::str($a, 'postcode'),
            'country' => self::str($a, 'country'),
            'phone' => self::str($a, 'phone'),
        ]));
    }

    /** @param array<string, mixed> $order */
    private static function taxId(array $order): ?string
    {
        foreach (self::items($order, 'meta_data') as $meta) {
            $key = self::str($meta, 'key');
            if ($key !== null && in_array(strtolower($key), self::TAX_ID_KEYS, true) && ($value = self::str($meta, 'value')) !== null) {
                return $value;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $person */
    private static function fullName(?array $person): ?string
    {
        $name = trim((self::str($person, 'first_name') ?? '') . ' ' . (self::str($person, 'last_name') ?? ''));

        return $name === '' ? null : $name;
    }

    /**
     * Reads a text value; numbers are written as they are. An empty or whitespace-only text counts as missing data.
     *
     * @param array<string, mixed>|null $data
     */
    private static function str(?array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        $text = match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            default => null,
        };

        return $text === null || trim($text) === '' ? null : $text;
    }

    /**
     * Reads an ISO 8601 date; if it has no time zone it is taken as UTC.
     *
     * @param array<string, mixed> $data
     */
    private static function date(array $data, string $key): ?string
    {
        $text = self::str($data, $key);
        if ($text === null) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($text, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:sP');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Reads an amount as a number or as text, in whole millionths so it can be added and subtracted without floating-point errors.
     *
     * @param array<string, mixed> $data
     */
    private static function units(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;
        $text = is_int($value) || is_float($value) ? (string) $value : (is_string($value) ? trim($value) : '');
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $text, $m) !== 1) {
            return null;
        }

        $units = (int) $m[2] * self::SCALE + (int) str_pad(substr($m[3] ?? '', 0, 6), 6, '0');

        return $m[1] === '-' ? -$units : $units;
    }

    /** @param list<int|null> $values */
    private static function sum(array $values): ?int
    {
        $present = array_filter($values, static fn (?int $v): bool => $v !== null);

        return $present === [] ? null : array_sum($present);
    }

    private static function number(?int $units): int|float|null
    {
        if ($units === null) {
            return null;
        }

        return $units % self::SCALE === 0 ? intdiv($units, self::SCALE) : $units / self::SCALE;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>|null
     */
    private static function obj(array $data, string $key): ?array
    {
        $value = $data[$key] ?? null;

        return is_array($value) && !array_is_list($value) || $value === [] ? $value : null;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function items(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        return is_array($value) && array_is_list($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function compact(array $values): array
    {
        return array_filter($values, static fn (mixed $v): bool => $v !== null);
    }

    /**
     * An object with no properties is written as `{}` and not as `[]`.
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>|\stdClass
     */
    private static function object(array $values): array|\stdClass
    {
        return $values === [] ? new \stdClass() : $values;
    }
}
