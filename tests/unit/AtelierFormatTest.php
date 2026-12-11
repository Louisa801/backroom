<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A3 5.4: reading the atelier's answers; money without floats. No database. */
final class AtelierFormatTest extends TestCase
{
    public function testMoneyIsCentsInAndEuroStringsOut(): void
    {
        self::assertSame('15.00', AtelierFormat::euros(['amount' => 1500, 'currency' => 'EUR']));
        self::assertSame('0.05', AtelierFormat::euros(['amount' => 5, 'currency' => 'EUR']));
        self::assertSame(1550, AtelierFormat::eurosToCents('15.5'));
        self::assertSame(1505, AtelierFormat::eurosToCents('15.05'));
        self::assertSame(1500, AtelierFormat::eurosToCents('15'));
    }

    #[DataProvider('badMoney')]
    public function testStrangeMoneyIsRefused(mixed $money): void
    {
        $this->expectException(UnexpectedValueException::class);
        AtelierFormat::euros($money);
    }

    public static function badMoney(): array
    {
        return [[['amount' => 15.0, 'currency' => 'EUR']], [['amount' => '1500', 'currency' => 'EUR']],
                [['amount' => -1, 'currency' => 'EUR']], [['amount' => 100, 'currency' => 'USD']],
                [['amount' => 100_000_000, 'currency' => 'EUR']], [null]];
    }

    public function testQuantityTimesPriceRoundsHalfUp(): void
    {
        self::assertSame(2250, AtelierFormat::times(1500, '1.5'));
        self::assertSame(1, AtelierFormat::times(1, '0.5'));          // 0.5 cent -> 1 cent
        self::assertSame(0, AtelierFormat::times(1, '0.49'));
    }

    public function testAnApprovalGetsItsAmount(): void
    {
        $order = [
            'number' => 'WO-9', 'item_id' => '1', 'status' => 'in_progress', 'defect_note' => null, 'cancel_reason' => null,
            'collected_at' => null, 'lines' => [], 'total_excl_vat' => ['amount' => 0, 'currency' => 'EUR'], 'invoice' => null,
            'approvals' => [['id' => '5', 'description' => 'Replace lining', 'qty' => '2', 'unit' => 'm',
                             'unit_price_excl_vat' => ['amount' => 750, 'currency' => 'EUR'], 'note' => null, 'status' => 'open']],
        ];
        $approval = AtelierFormat::order($order)['approvals'][0];
        self::assertSame('15.00', $approval['amount']);
        self::assertSame('7.50', $approval['price']);
    }

    public function testAnInvoiceIsRead(): void
    {
        $order = [
            'number' => 'WO-9', 'item_id' => '1', 'status' => 'invoiced', 'defect_note' => null, 'cancel_reason' => null,
            'collected_at' => null, 'lines' => [], 'approvals' => [], 'total_excl_vat' => ['amount' => 1800, 'currency' => 'EUR'],
            'invoice' => ['number' => 'INV-1', 'total_excl_vat' => ['amount' => 1800, 'currency' => 'EUR']],
        ];
        self::assertSame(['number' => 'INV-1', 'total_excl_vat' => '18.00'], AtelierFormat::order($order)['invoice']);
    }

    #[DataProvider('badOrders')]
    public function testAnOrderThatDoesNotMatchTheContractIsRefused(array $change): void
    {
        $order = array_replace([
            'number' => 'WO-9', 'item_id' => '1', 'status' => 'new', 'defect_note' => null, 'cancel_reason' => null,
            'collected_at' => null, 'lines' => [], 'approvals' => [], 'total_excl_vat' => ['amount' => 0, 'currency' => 'EUR'], 'invoice' => null,
        ], $change);
        $this->expectException(UnexpectedValueException::class);
        AtelierFormat::order($order);
    }

    public static function badOrders(): array
    {
        return [
            'number'          => [['number' => '9']],
            'status'          => [['status' => 'done']],
            'item id empty'   => [['item_id' => '']],
            'note too long'   => [['defect_note' => str_repeat('a', 501)]],
            'lines not list'  => [['lines' => 'x']],
            'a bad approval'  => [['approvals' => [['id' => '1', 'status' => 'maybe']]]],
            'a bad line'      => [['lines' => [['description' => 'x', 'qty' => '1', 'unit' => 'p',
                                                'unit_price_excl_vat' => ['amount' => 1, 'currency' => 'EUR'], 'done' => 'yes']]]],
        ];
    }
}
