<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A3 5.6 (R4-R7): the Atelier tab, decisions, taking an item back and the check. */
final class AtelierTabTest extends TestCase
{
    use RequestFixtures;
    use AtelierFakes;

    /** An item in repair with open order WO-$n; returns [item id, order id]. */
    private function inRepair(string $title, int $n = 2001, string $sale = '40.00'): array
    {
        $item = $this->makeItem($title, 'in_archive', $sale);
        $staff = (int) $this->value("SELECT id FROM staff_users WHERE email = 'fixtures@backroom.test'");
        $order = (new Repairs($this->pdo))->sendToAtelier($item, $staff, "WO-$n", 'Torn');
        return [$item, $order['id']];
    }

    private function remote(int $item, int $n, string $status, array $extra = []): array
    {
        return self::order("WO-$n", $status, $extra + ['item_id' => (string) $item]);
    }

    private function list(array ...$orders): array
    {
        return self::json(200, ['data' => $orders, 'page' => 1, 'page_size' => 100, 'total' => count($orders)]);
    }

    private function overview(): AtelierOverview
    {
        return new AtelierOverview($this->pdo, $this->client());
    }

    private function desk(): RepairDesk
    {
        return new RepairDesk($this->pdo, $this->client());
    }

    // ------------------------------------------------------------------ the tab (R4)

    #[DataProvider('labels')]
    public function testEveryStatusHasItsLabelAndActions(string $status, string $label, bool $receive, bool $return): void
    {
        [$item] = $this->inRepair('Labelled');
        $invoice = $status === 'invoiced' ? ['invoice' => ['number' => 'INV-1', 'total_excl_vat' => self::money(1800)]] : [];
        $this->answers = $status === 'cancelled'
            ? [$this->list(), self::json(200, $this->remote($item, 2001, 'cancelled', ['cancel_reason' => 'Fabric too thin']))]
            : [$this->list($this->remote($item, 2001, $status, $invoice))];

        $row = $this->overview()->orders()['orders'][0];
        self::assertSame($label, $row['label']);
        self::assertSame($receive, $row['can_receive']);
        self::assertSame($return, $row['can_return']);
        self::assertSame($status, $this->value('SELECT status_copy FROM repair_orders WHERE orderly_number = \'WO-2001\''));
    }

    public static function labels(): array
    {
        return [
            ['new', 'Waiting at the atelier', false, false],
            ['assigned', 'Waiting at the atelier', false, false],
            ['in_progress', 'Being repaired', false, false],
            ['ready_for_review', 'Repaired, invoice pending', false, false],
            ['invoiced', 'Ready to collect', true, false],
            ['cancelled', 'Cancelled by the atelier', false, true],
        ];
    }

    public function testAnInvoicedOrderShowsItsRepairCost(): void
    {
        [$item] = $this->inRepair('Invoiced');
        $this->answers = [$this->list($this->remote($item, 2001, 'invoiced',
            ['invoice' => ['number' => 'INV-1', 'total_excl_vat' => self::money(2150)]]))];
        self::assertSame('21.50', $this->overview()->orders()['orders'][0]['repair_cost']);
    }

    public function testWhenTheAtelierIsUnreachableTheLastStatusIsShown(): void
    {
        [$item] = $this->inRepair('Offline');
        $this->pdo->exec("UPDATE repair_orders SET status_copy = 'in_progress' WHERE orderly_number = 'WO-2001'");
        $this->answers = [self::problem(500, 'internal-error')];

        $result = $this->overview()->orders();
        self::assertStringContainsString('last ones Backroom saw', $result['message']);
        self::assertSame('Being repaired', $result['orders'][0]['label']);
        self::assertFalse($result['orders'][0]['fresh']);
        self::assertFalse($result['orders'][0]['can_receive']);
    }

    public function testAtMostFiveSingleLookupsPerRefresh(): void
    {
        for ($n = 1; $n <= 7; $n++) {
            $this->inRepair("Gone $n", 3000 + $n);
        }
        $this->answers = array_merge([$this->list()], array_fill(0, 5, self::problem(404, 'not-found')));
        $rows = $this->overview()->orders()['orders'];
        self::assertCount(7, $rows);
        self::assertCount(6, $this->calls);                    // the list + 5 single orders
    }

    public function testWithoutOpenOrdersTheAtelierIsNotAsked(): void
    {
        self::assertSame(['orders' => [], 'message' => null], $this->overview()->orders());
        self::assertSame([], $this->calls);
    }

    public function testAnOrderOfAnotherItemIsNotTrusted(): void
    {
        $this->inRepair('Mixed up');
        $this->answers = [$this->list(self::order('WO-2001', 'invoiced', ['item_id' => '999999']))];
        $row = $this->overview()->orders()['orders'][0];
        self::assertFalse($row['fresh']);
        self::assertSame('new', $this->value("SELECT status_copy FROM repair_orders WHERE orderly_number = 'WO-2001'"));
    }

    // ------------------------------------------------------------------ approvals (R5)

    public function testAnOpenApprovalShowsTheMarginWithoutAndWith(): void
    {
        [$item] = $this->inRepair('Lining coat', 2001, '40.00');                 // purchase 10.00
        $approval = ['id' => '7', 'description' => 'Replace lining', 'qty' => '1', 'unit' => 'piece',
                     'unit_price_excl_vat' => self::money(1500), 'note' => 'Torn inside', 'status' => 'open',
                     'requested_at' => '2026-12-08T11:00:00Z', 'answered_at' => null];
        $answered = ['id' => '6', 'status' => 'approved'] + $approval;
        $this->answers = [$this->list($this->remote($item, 2001, 'in_progress', ['approvals' => [$approval, $answered]]))];

        $approvals = $this->overview()->orders()['orders'][0]['approvals'];
        self::assertCount(1, $approvals);
        self::assertSame('15.00', $approvals[0]['amount']);
        self::assertEqualsWithDelta((40 - 10 - 18) / 40, $approvals[0]['margin_now'], 0.0001);         // order total 18.00
        self::assertEqualsWithDelta((40 - 10 - 18 - 15) / 40, $approvals[0]['margin_after'], 0.0001);
    }

    public function testADecisionGoesToTheAtelier(): void
    {
        [$item, $order] = $this->inRepair('Decide');
        $this->answers = [self::json(200, $this->remote($item, 2001, 'in_progress'))];
        self::assertSame(['title' => 'Decide', 'decision' => 'approved'], $this->desk()->decide($order, '7', 'approved'));
        self::assertSame('PUT', $this->calls[0]['method']);
        self::assertStringEndsWith('/repair-orders/WO-2001/approvals/7/decision', $this->calls[0]['url']);
        self::assertSame('in_progress', $this->value("SELECT status_copy FROM repair_orders WHERE id = $order"));
    }

    #[DataProvider('decisionRefusals')]
    public function testARefusedDecisionIsAClearMessage(string $type, string $message): void
    {
        [, $order] = $this->inRepair('Refused decision');
        $this->answers = [self::problem(409, $type)];
        $this->expectException(TransitionRefusedException::class);
        $this->expectExceptionMessage($message);
        $this->desk()->decide($order, '7', 'declined');
    }

    public static function decisionRefusals(): array
    {
        return [['approval-already-answered', 'already answered'], ['approval-withdrawn', 'withdrew']];
    }

    public function testABadDecisionNeverLeavesBackroom(): void
    {
        [, $order] = $this->inRepair('Bad decision');
        foreach ([['7', 'maybe'], [['7'], 'approved'], ['7', null]] as [$id, $decision]) {
            try {
                $this->desk()->decide($order, $id, $decision);
                self::fail('Expected a refusal.');
            } catch (InvalidArgumentException) {
            }
        }
        self::assertSame([], $this->calls);
    }

    // ------------------------------------------------------------------ taking it back (R6)

    public function testAnInvoicedItemIsCollectedThenBackInTheArchive(): void
    {
        [$item, $order] = $this->inRepair('Collected');
        $invoiced = $this->remote($item, 2001, 'invoiced', ['invoice' => ['number' => 'INV-1', 'total_excl_vat' => self::money(1800)]]);
        $this->answers = [self::json(200, $invoiced), self::json(200, $invoiced)];

        $result = $this->desk()->takeBack($order);
        self::assertSame('18.00', $result['repair_cost']);
        self::assertFalse($result['cancelled']);
        self::assertSame('PUT', $this->calls[1]['method']);
        self::assertStringEndsWith('/WO-2001/collection', $this->calls[1]['url']);
        self::assertSame('in_archive', $this->itemStatus($item));
        self::assertSame('18.00', $this->value("SELECT repair_cost FROM repair_orders WHERE id = $order"));
    }

    public function testNotInvoicedYetIsRefusedAndNothingIsCollected(): void
    {
        [$item, $order] = $this->inRepair('Too early');
        $this->answers = [self::json(200, $this->remote($item, 2001, 'ready_for_review'))];
        $this->expectException(TransitionRefusedException::class);
        try {
            $this->desk()->takeBack($order);
        } finally {
            self::assertCount(1, $this->calls);
            self::assertSame('in_repair', $this->itemStatus($item));
        }
    }

    public function testACancelledOrderGoesBackWithoutCollectionAndCostsNothing(): void
    {
        [$item, $order] = $this->inRepair('Cancelled');
        $this->answers = [self::json(200, $this->remote($item, 2001, 'cancelled'))];
        $result = $this->desk()->takeBack($order);
        self::assertTrue($result['cancelled']);
        self::assertSame('0.00', $result['repair_cost']);
        self::assertCount(1, $this->calls);
        self::assertSame('in_archive', $this->itemStatus($item));
    }

    public function testACancelledOrderWithAnInvoiceCostsTheInvoice(): void
    {
        [$item, $order] = $this->inRepair('Cancelled but charged');
        $this->answers = [self::json(200, $this->remote($item, 2001, 'cancelled',
            ['invoice' => ['number' => 'INV-2', 'total_excl_vat' => self::money(500)]]))];
        self::assertSame('5.00', $this->desk()->takeBack($order)['repair_cost']);
    }

    public function testWhenTheAtelierIsDownTheItemStaysInRepair(): void
    {
        [$item, $order] = $this->inRepair('Down');
        $this->answers = [self::problem(500, 'internal-error')];
        $this->expectException(AtelierUnavailableException::class);
        try {
            $this->desk()->takeBack($order);
        } finally {
            self::assertSame('in_repair', $this->itemStatus($item));
        }
    }

    public function testAnOrderThatIsNotOpenIsRefused(): void
    {
        $this->expectException(TransitionRefusedException::class);
        $this->desk()->takeBack(999_999_999);
    }

    // ------------------------------------------------------------------ the check (R7)

    public function testTheCheckFindsEveryDifference(): void
    {
        [$ok] = $this->inRepair('All fine', 2001);
        [$invoiced] = $this->inRepair('Invoiced coat', 2002);
        $this->inRepair('Cancelled coat', 2003);
        $this->inRepair('Unknown coat', 2004);
        $lost = $this->makeItem('Lost coat', 'in_repair');                       // in repair without an order
        $this->answers = [
            $this->list($this->remote($ok, 2001, 'in_progress'), $this->remote($invoiced, 2002, 'invoiced'),
                        self::order('WO-2999', 'new', ['item_id' => '777'])),
            self::json(200, self::order('WO-2003', 'cancelled')),
            self::problem(404, 'not-found'),
        ];

        $differences = $this->overview()->check();
        self::assertSame([
            'Lost coat is in repair in Backroom, but has no repair order.',
            'Invoiced coat: WO-2002 is invoiced and ready to collect.',
            'Cancelled coat: the atelier cancelled WO-2003. Put it back in the archive.',
            'Unknown coat: the atelier has no open order WO-2004.',
            'WO-2999 (777) is open at the atelier, but Backroom has no record of it.',
        ], $differences);
        self::assertNotNull($lost);
    }

    public function testWhenEverythingMatchesTheCheckIsEmpty(): void
    {
        [$item] = $this->inRepair('Matches');
        $this->answers = [$this->list($this->remote($item, 2001, 'assigned'))];
        self::assertSame([], $this->overview()->check());
    }

    public function testTheCheckNeedsTheAtelier(): void
    {
        $this->inRepair('No atelier');
        $this->answers = [self::timeout(), self::timeout(), self::timeout()];
        $this->expectException(AtelierUnavailableException::class);
        $this->overview()->check();
    }
}
