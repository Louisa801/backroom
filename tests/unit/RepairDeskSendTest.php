<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A3 5.5 (R3): sending an item to the atelier: the atelier first, then the database. */
final class RepairDeskSendTest extends TestCase
{
    use RequestFixtures;
    use AtelierFakes;

    private function desk(): RepairDesk
    {
        return new RepairDesk($this->pdo, $this->client());
    }

    private function staff(): int
    {
        return (int) $this->value("SELECT id FROM staff_users WHERE email = 'fixtures@backroom.test'");
    }

    private function priceList(): array
    {
        return self::json(200, ['data' => [self::task('12', 'Replace zip', 1800), self::task('13', 'Shorten hem', 1200),
                                           self::task('14', 'Patch elbow', 900), self::task('15', 'New buttons', 500)]]);
    }

    public function testTheItemGoesToTheAtelierAndThenIntoTheDatabase(): void
    {
        $id = $this->makeItem('Broken zip coat');
        $this->answers = [$this->priceList(), self::json(201, self::order('WO-2001', 'new', ['item_id' => (string) $id]))];

        $result = $this->desk()->send($id, $this->staff(), ['12'], 'Zip broken at the bottom');

        self::assertSame('WO-2001', $result['orderly_number']);
        self::assertSame('in_repair', $this->itemStatus($id));
        self::assertSame('POST', $this->calls[1]['method']);
        self::assertSame(['item_id' => (string) $id, 'title' => 'Broken zip coat', 'size' => 'M', 'task_ids' => ['12'],
                          'defect_note' => 'Zip broken at the bottom'], json_decode($this->calls[1]['body'], true));
    }

    public function testOnlyADescriptionIsEnough(): void
    {
        $id = $this->makeItem('Mystery stain');
        $this->answers = [self::json(201, self::order('WO-2002', 'new', ['item_id' => (string) $id]))];
        $this->desk()->send($id, $this->staff(), [], 'A stain, please assess');
        self::assertCount(1, $this->calls);                         // no price list needed without tasks
        self::assertSame('in_repair', $this->itemStatus($id));
    }

    public function testSendingAgainGivesTheSameOrder(): void
    {
        $id = $this->makeItem('Double click');
        $order = self::json(200, self::order('WO-2003', 'new', ['item_id' => (string) $id]));
        $this->answers = [$order, $order];
        $first = $this->desk()->send($id, $this->staff(), [], 'Torn');
        $second = (new RepairDesk($this->pdo, $this->sameClient()))->send($id, $this->staff(), [], 'Torn');
        self::assertSame($first['id'], $second['id']);
        self::assertFalse($second['created']);
    }

    #[DataProvider('badForms')]
    public function testABadFormIsRefusedBeforeTheAtelierIsAsked(array $tasks, ?string $note, string $message): void
    {
        $id = $this->makeItem('Bad form');
        try {
            $this->desk()->send($id, $this->staff(), $tasks, $note);
            self::fail('Expected a refusal.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame([], $this->calls);
        self::assertSame('in_archive', $this->itemStatus($id));
    }

    public static function badForms(): array
    {
        return [
            'nothing'          => [[], '  ', 'Choose a task or describe'],
            'four tasks'       => [['12', '13', '14', '15'], null, 'at most 3'],
            'the same twice'   => [['12', '12'], null, 'twice'],
            'not a string'     => [[['x']], null, 'not on the price list'],
            'note too long'    => [[], str_repeat('a', 501), '500'],
        ];
    }

    public function testATaskThatIsNotOnThePriceListIsRefused(): void
    {
        $id = $this->makeItem('Old task');
        $this->answers = [$this->priceList()];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not on the price list');
        $this->desk()->send($id, $this->staff(), ['99'], null);
    }

    #[DataProvider('itemsThatCannotGo')]
    public function testAnItemThatCannotGoIsRefusedBeforeTheAtelierIsAsked(string $status): void
    {
        $id = $this->makeItem('Cannot go', $status);
        $this->expectException(TransitionRefusedException::class);
        try {
            $this->desk()->send($id, $this->staff(), [], 'Torn');
        } finally {
            self::assertSame([], $this->calls);
        }
    }

    public static function itemsThatCannotGo(): array
    {
        return [['sold'], ['requested'], ['in_repair']];
    }

    public function testWhenTheAtelierCannotBeReachedNothingChanges(): void
    {
        $id = $this->makeItem('Atelier down');
        $this->answers = [self::problem(500, 'internal-error')];
        $this->expectException(AtelierUnavailableException::class);
        try {
            $this->desk()->send($id, $this->staff(), [], 'Torn');
        } finally {
            self::assertSame('in_archive', $this->itemStatus($id));
            self::assertSame(0, (int) $this->value("SELECT count(*) FROM repair_orders WHERE item_id = $id"));
        }
    }

    public function testAnOrderForAnotherItemIsNotStored(): void
    {
        $id = $this->makeItem('Wrong item');
        $this->answers = [self::json(201, self::order('WO-2004', 'new', ['item_id' => '999']))];
        $this->expectException(AtelierUnavailableException::class);
        try {
            $this->desk()->send($id, $this->staff(), [], 'Torn');
        } finally {
            self::assertSame('in_archive', $this->itemStatus($id));
        }
    }

    #[DataProvider('refusals')]
    public function testARefusalOfTheAtelierBecomesAClearMessage(string $type, int $status, string $message): void
    {
        $id = $this->makeItem('Refused');
        $this->answers = [self::problem($status, $type)];
        try {
            $this->desk()->send($id, $this->staff(), [], 'Torn');
            self::fail('Expected a refusal.');
        } catch (InvalidArgumentException|RuntimeException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame('in_archive', $this->itemStatus($id));
    }

    public static function refusals(): array
    {
        return [
            'unknown task'  => ['unknown-task', 422, 'no longer offered'],
            'wrong key'     => ['unauthorized', 401, 'key'],
            'other'         => ['invalid-field', 422, 'refused'],
        ];
    }

    // ------------------------------------------------------------------ what the form shows

    public function testTheFormKnowsTheItemAndItsMargin(): void
    {
        $id = $this->makeItem('Form coat', 'in_archive', '40.00');                  // purchase price 10.00
        $item = (new Repairs($this->pdo))->itemForSending($id);
        self::assertSame('Form coat', $item['title']);
        self::assertSame('0.00', $item['repair_costs']);
        self::assertTrue($item['can_send']);
        self::assertEqualsWithDelta(0.75, Repairs::margin('40.00', '10.00', '0.00'), 0.0001);
        self::assertEqualsWithDelta(0.30, Repairs::margin('40.00', '10.00', '18.00'), 0.0001);
        self::assertNull((new Repairs($this->pdo))->itemForSending(999_999_999));
    }

    public function testEarlierRepairCostsCount(): void
    {
        $id = $this->makeItem('Repaired before');
        $repairs = new Repairs($this->pdo);
        $order = $repairs->sendToAtelier($id, $this->staff(), 'WO-1', 'x');
        $repairs->receiveFromAtelier($order['id'], 'invoiced', '7.50');
        self::assertSame('7.50', $repairs->itemForSending($id)['repair_costs']);
    }

    public function testTheEstimateIsTheSumOfTheTasks(): void
    {
        $tasks = [AtelierFormat::task(self::task('12', 'Zip', 1800)), AtelierFormat::task(self::task('13', 'Hem', 1250))];
        self::assertSame('30.50', RepairDesk::estimate($tasks, ['12', '13']));
        self::assertSame('0.00', RepairDesk::estimate($tasks, []));
    }
}
