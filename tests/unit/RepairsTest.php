<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A3 5.3 (R2, R6): repair orders in the database; send and receive. Rolled back, own fixtures. */
final class RepairsTest extends TestCase
{
    use RequestFixtures;

    private function repairs(): Repairs
    {
        return new Repairs($this->pdo);
    }

    private function send(int $itemId, string $number = 'WO-101', ?string $note = 'Torn seam'): array
    {
        $staff = (int) $this->value("SELECT id FROM staff_users WHERE email = 'fixtures@backroom.test'");
        return $this->repairs()->sendToAtelier($itemId, $staff, $number, $note);
    }

    // ------------------------------------------------------------------ send

    public function testAnArchivedItemGoesToTheAtelier(): void
    {
        $id = $this->makeItem('Torn jacket');
        $order = $this->send($id);

        self::assertSame('in_repair', $this->itemStatus($id));
        self::assertSame('WO-101', $order['orderly_number']);
        self::assertTrue($order['created']);
        $row = $this->pdo->query("SELECT * FROM repair_orders WHERE id = {$order['id']}")->fetch(PDO::FETCH_ASSOC);
        self::assertSame($id, (int) $row['item_id']);
        self::assertSame('new', $row['status_copy']);
        self::assertSame('Torn seam', $row['defect_note']);
        self::assertNull($row['returned_at']);
        self::assertNull($row['repair_cost']);
    }

    public function testTheItemKeepsItsShelfCode(): void
    {
        $id = $this->makeItem('Keeps spot');
        $code = $this->value("SELECT shelf_code FROM items WHERE id = $id");
        $this->send($id);
        self::assertContains($code, (new Intake($this->pdo))->takenShelfCodes());
    }

    public function testSendingTheSameOrderAgainChangesNothing(): void
    {
        $id = $this->makeItem('Double click');
        $first = $this->send($id);
        $second = $this->send($id);
        self::assertSame($first['id'], $second['id']);
        self::assertFalse($second['created']);
        self::assertSame(1, (int) $this->value("SELECT count(*) FROM repair_orders WHERE item_id = $id"));
    }

    public function testASecondOpenOrderWithAnotherNumberIsRefused(): void
    {
        $id = $this->makeItem('Already away');
        $this->send($id);
        $this->expectException(TransitionRefusedException::class);
        $this->expectExceptionMessage('already at the atelier');
        $this->send($id, 'WO-102');
    }

    public function testAnItemInAFittingRoomCountsAsReturned(): void
    {
        $a = $this->makeItem('Room item A');
        $b = $this->makeItem('Room item B');
        $request = $this->makeRequest([$a, $b], 'ready');

        $this->send($a);
        self::assertSame('in_repair', $this->itemStatus($a));
        self::assertSame('returned', $this->value("SELECT outcome FROM request_items WHERE request_id = $request AND item_id = $a"));
        self::assertSame('ready', $this->value("SELECT status FROM tryon_requests WHERE id = $request"));

        (new Requests($this->pdo))->returnItem($request, $b);
        self::assertSame('closed', $this->value("SELECT status FROM tryon_requests WHERE id = $request"));
    }

    public function testTheLastItemOfAFittingRoomClosesTheRequest(): void
    {
        $a = $this->makeItem('Only item');
        $request = $this->makeRequest([$a], 'ready');
        $this->send($a);
        self::assertSame('closed', $this->value("SELECT status FROM tryon_requests WHERE id = $request"));
    }

    #[DataProvider('statusesThatCannotBeSent')]
    public function testOnlyArchiveAndFittingRoomItemsCanBeSent(string $status, string $message): void
    {
        $id = $this->makeItem("Item $status", $status);
        try {
            $this->send($id);
            self::fail('Expected a refusal.');
        } catch (TransitionRefusedException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame($status, $this->itemStatus($id));
        self::assertSame(0, (int) $this->value("SELECT count(*) FROM repair_orders WHERE item_id = $id"));
    }

    public static function statusesThatCannotBeSent(): array
    {
        return [['sold', 'is sold'], ['requested', 'being fetched']];
    }

    public function testAnUnknownItemIsRefused(): void
    {
        $this->expectException(TransitionRefusedException::class);
        $this->send(999_999_999);
    }

    #[DataProvider('badInput')]
    public function testBadInputIsRefusedBeforeAnythingChanges(string $number, ?string $note): void
    {
        $id = $this->makeItem('Bad input');
        try {
            $this->send($id, $number, $note);
            self::fail('Expected a refusal.');
        } catch (InvalidArgumentException) {
        }
        self::assertSame('in_archive', $this->itemStatus($id));
    }

    public static function badInput(): array
    {
        return [
            'not a WO number' => ['101', 'x'],
            'note too long'   => ['WO-1', str_repeat('a', 501)],
            'number too long' => ['WO-' . str_repeat('1', 30), 'x'],
        ];
    }

    public function testAnItemCanGoToTheAtelierAgainAfterItCameBack(): void
    {
        $id = $this->makeItem('Twice');
        $first = $this->send($id, 'WO-1');
        $this->repairs()->receiveFromAtelier($first['id'], 'invoiced', '12.50');
        $second = $this->send($id, 'WO-2');
        self::assertNotSame($first['id'], $second['id']);
    }

    // ------------------------------------------------------------------ receive

    public function testReceivingPutsTheItemBackWithItsCost(): void
    {
        $id = $this->makeItem('Fixed coat');
        $order = $this->send($id);
        $result = $this->repairs()->receiveFromAtelier($order['id'], 'invoiced', '15.00');

        self::assertSame('in_archive', $this->itemStatus($id));
        self::assertArrayHasKey('shelf_code', $result);
        $row = $this->pdo->query("SELECT * FROM repair_orders WHERE id = {$order['id']}")->fetch(PDO::FETCH_ASSOC);
        self::assertSame('15.00', $row['repair_cost']);
        self::assertSame('invoiced', $row['status_copy']);
        self::assertNotNull($row['returned_at']);
    }

    public function testACancelledOrderWithoutChargeCostsNothing(): void
    {
        $id = $this->makeItem('Cancelled');
        $order = $this->send($id);
        $this->repairs()->receiveFromAtelier($order['id'], 'cancelled', '0.00');
        self::assertSame('0.00', $this->value("SELECT repair_cost FROM repair_orders WHERE id = {$order['id']}"));
        self::assertSame('in_archive', $this->itemStatus($id));
    }

    public function testReceivingTwiceIsRefusedAndTheCostIsStoredOnce(): void
    {
        $id = $this->makeItem('Once');
        $order = $this->send($id);
        $this->repairs()->receiveFromAtelier($order['id'], 'invoiced', '15.00');
        try {
            $this->repairs()->receiveFromAtelier($order['id'], 'invoiced', '99.00');
            self::fail('Expected a refusal.');
        } catch (TransitionRefusedException $e) {
            self::assertStringContainsString('already back', $e->getMessage());
        }
        self::assertSame('15.00', $this->value("SELECT repair_cost FROM repair_orders WHERE id = {$order['id']}"));
    }

    #[DataProvider('badReceipts')]
    public function testOnlyAFinishedOrderWithAValidCostCanBeReceived(string $status, string $cost): void
    {
        $id = $this->makeItem('Not yet');
        $order = $this->send($id);
        try {
            $this->repairs()->receiveFromAtelier($order['id'], $status, $cost);
            self::fail('Expected a refusal.');
        } catch (InvalidArgumentException) {
        }
        self::assertSame('in_repair', $this->itemStatus($id));
    }

    public static function badReceipts(): array
    {
        return [
            'still in progress' => ['in_progress', '10.00'],
            'negative'          => ['invoiced', '-1.00'],
            'three decimals'    => ['invoiced', '1.005'],
            'too big'           => ['invoiced', '1000000.00'],
            'text'              => ['invoiced', 'ten'],
        ];
    }

    public function testAnUnknownOrderCannotBeReceived(): void
    {
        $this->expectException(TransitionRefusedException::class);
        $this->repairs()->receiveFromAtelier(999_999_999, 'invoiced', '1.00');
    }

    // ------------------------------------------------------------------ the atelier's status

    public function testTheAtelierStatusIsCopied(): void
    {
        $id = $this->makeItem('Synced');
        $order = $this->send($id);
        self::assertTrue($this->repairs()->recordStatus('WO-101', 'in_progress'));
        self::assertSame('in_progress', $this->value("SELECT status_copy FROM repair_orders WHERE id = {$order['id']}"));
        self::assertFalse($this->repairs()->recordStatus('WO-999', 'in_progress'));
    }

    public function testAStrangeStatusIsNotCopied(): void
    {
        $id = $this->makeItem('Strange');
        $this->send($id);
        $this->expectException(InvalidArgumentException::class);
        $this->repairs()->recordStatus('WO-101', 'on_fire');
    }

    public function testInRepairItemsAreNotShownToCustomers(): void
    {
        $id = $this->makeItem('Hidden');
        $this->send($id);
        self::assertNull((new Items($this->pdo))->findInArchive($id));
    }
}
