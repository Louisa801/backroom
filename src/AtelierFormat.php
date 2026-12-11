<?php
declare(strict_types=1);

/**
 * Assignment 3: reads what Orderly Atelier answers (contract/openapi.json) into plain arrays
 * the pages can use. Everything is checked; anything that does not match the contract throws
 * UnexpectedValueException, so a strange answer never reaches the database or a page.
 * Money: the contract sends cents ({"amount": 1500, "currency": "EUR"}); Backroom uses euro
 * strings ("15.00"), the same as NUMERIC(8,2). No floats.
 */
final class AtelierFormat
{
    private const ORDER_NUMBER = '/^WO-[0-9]{1,18}$/';
    private const QUANTITY = '/^[0-9]{1,6}(\.[0-9]{1,2})?$/';
    private const MAX_CENTS = 99_999_999;            // NUMERIC(8,2): at most 999,999.99

    /** @return array{id: string, category: string, name: string, unit: string, default_qty: string, price: string} */
    public static function task(mixed $task): array
    {
        $task = self::object($task);
        self::times(self::cents($task['unit_price_excl_vat'] ?? null), self::quantity($task, 'default_qty'));   // fits NUMERIC(8,2)
        return [
            'id'          => self::text($task, 'id', 64),
            'category'    => self::text($task, 'category', 40),
            'name'        => self::text($task, 'name', 120),
            'unit'        => self::text($task, 'unit', 20),
            'default_qty' => self::quantity($task, 'default_qty'),
            'price'       => self::euros($task['unit_price_excl_vat'] ?? null),
        ];
    }

    /**
     * One repair order, with only what Backroom uses.
     *
     * @return array{number: string, item_id: string, status: string, defect_note: ?string, cancel_reason: ?string,
     *   collected: bool, total: string, lines: list<array>, approvals: list<array>, invoice: ?array{number: string, total_excl_vat: string}}
     */
    public static function order(mixed $order): array
    {
        $order = self::object($order);
        $number = self::text($order, 'number', 24);
        if (!preg_match(self::ORDER_NUMBER, $number)) {
            throw new UnexpectedValueException('number');
        }
        $status = self::text($order, 'status', 20);
        if (!in_array($status, Repairs::ATELIER_STATUSES, true)) {
            throw new UnexpectedValueException('status');
        }
        if (!array_key_exists('collected_at', $order) || !is_array($order['lines'] ?? null) || !is_array($order['approvals'] ?? null)) {
            throw new UnexpectedValueException('order');
        }
        $invoice = $order['invoice'] ?? null;
        return [
            'number'        => $number,
            'item_id'       => self::text($order, 'item_id', 64),
            'status'        => $status,
            'defect_note'   => self::nullableText($order, 'defect_note', 500),
            'cancel_reason' => self::nullableText($order, 'cancel_reason', 500),
            'collected'     => $order['collected_at'] !== null,
            'total'         => self::euros($order['total_excl_vat'] ?? null),
            'lines'         => array_map(self::line(...), array_values($order['lines'])),
            'approvals'     => array_map(self::approval(...), array_values($order['approvals'])),
            'invoice'       => $invoice === null ? null : [
                'number'         => self::text(self::object($invoice), 'number', 20),
                'total_excl_vat' => self::euros($invoice['total_excl_vat'] ?? null),
            ],
        ];
    }

    /** @return array{description: string, qty: string, unit: string, price: string, done: bool} */
    private static function line(mixed $line): array
    {
        $line = self::object($line);
        if (!is_bool($line['done'] ?? null)) {
            throw new UnexpectedValueException('done');
        }
        return [
            'description' => self::text($line, 'description', 200),
            'qty'         => self::quantity($line, 'qty'),
            'unit'        => self::text($line, 'unit', 20),
            'price'       => self::euros($line['unit_price_excl_vat'] ?? null),
            'done'        => $line['done'],
        ];
    }

    /** @return array{id: string, description: string, qty: string, unit: string, price: string, amount: string, note: ?string, status: string} */
    private static function approval(mixed $approval): array
    {
        $approval = self::object($approval);
        $status = self::text($approval, 'status', 20);
        if (!in_array($status, ['open', 'approved', 'declined', 'withdrawn'], true)) {
            throw new UnexpectedValueException('approval status');
        }
        $qty = self::quantity($approval, 'qty');
        $cents = self::cents($approval['unit_price_excl_vat'] ?? null);
        return [
            'id'          => self::text($approval, 'id', 64),
            'description' => self::text($approval, 'description', 200),
            'qty'         => $qty,
            'unit'        => self::text($approval, 'unit', 20),
            'price'       => self::centsToEuros($cents),
            'amount'      => self::centsToEuros(self::times($cents, $qty)),
            'note'        => self::nullableText($approval, 'note', 500),
            'status'      => $status,
        ];
    }

    /** Money -> "15.00". */
    public static function euros(mixed $money): string
    {
        return self::centsToEuros(self::cents($money));
    }

    public static function centsToEuros(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    /** "15.00" -> 1500 (also "15" and "15.5"). */
    public static function eurosToCents(string $euros): int
    {
        if (!preg_match('/^([0-9]{1,6})(?:\.([0-9]{1,2}))?$/', $euros, $m)) {
            throw new UnexpectedValueException('euros');
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    /** cents x a quantity like "1.5", rounded half up to whole cents. */
    public static function times(int $cents, string $qty): int
    {
        $hundredths = self::eurosToCents($qty);            // same format: at most 2 decimals
        $total = intdiv($cents * $hundredths + 50, 100);
        if ($total > self::MAX_CENTS) {
            throw new UnexpectedValueException('amount');
        }
        return $total;
    }

    private static function cents(mixed $money): int
    {
        if (!is_array($money) || ($money['currency'] ?? null) !== 'EUR' || !is_int($money['amount'] ?? null)
            || $money['amount'] < 0 || $money['amount'] > self::MAX_CENTS) {
            throw new UnexpectedValueException('money');
        }
        return $money['amount'];
    }

    private static function object(mixed $value): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new UnexpectedValueException('object');
        }
        return $value;
    }

    private static function text(array $object, string $field, int $max): string
    {
        $value = $object[$field] ?? null;
        if (!is_string($value) || $value === '' || mb_strlen($value) > $max) {
            throw new UnexpectedValueException($field);
        }
        return $value;
    }

    private static function nullableText(array $object, string $field, int $max): ?string
    {
        return ($object[$field] ?? null) === null ? null : self::text($object, $field, $max);
    }

    private static function quantity(array $object, string $field): string
    {
        $value = $object[$field] ?? null;
        if (!is_string($value) || !preg_match(self::QUANTITY, $value)) {
            throw new UnexpectedValueException($field);
        }
        return $value;
    }
}
