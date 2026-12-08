<?php
declare(strict_types=1);

/**
 * Assignment 3: what staff do with the atelier (R3, R5, R6, R7). Each action asks the atelier
 * first (AtelierClient) and only then changes Backroom's database (Repairs), in one
 * transaction. If the atelier can't be reached, nothing in Backroom changes.
 *
 * Errors for the page:
 * - InvalidArgumentException: the form is wrong; show the message next to the form.
 * - TransitionRefusedException: not possible now (already sent, sold, ...); nothing changed.
 * - AtelierUnavailableException: the atelier can't be reached; nothing changed.
 */
final class RepairDesk
{
    public const MAX_TASKS = 3;

    private Repairs $repairs;

    public function __construct(private PDO $pdo, private AtelierClient $atelier)
    {
        $this->repairs = new Repairs($pdo);
    }

    /**
     * R3: send an item. The same item again (double click, retry) gives the same order.
     *
     * @param mixed $taskIds the form's task_ids (0-3 ids from the price list)
     * @return array{id: int, orderly_number: string, created: bool, title: string, shelf_code: string}
     */
    public function send(int $itemId, int $staffId, mixed $taskIds, ?string $defectNote): array
    {
        $taskIds = self::taskIds($taskIds);
        $note = Repairs::normaliseNote($defectNote);
        if ($taskIds === [] && $note === null) {
            throw new InvalidArgumentException('Choose a task or describe what is wrong.');
        }

        $item = $this->repairs->itemForSending($itemId);
        if ($item === null) {
            throw new TransitionRefusedException('Nothing changed: there is no such item.');
        }
        if ($item['open_order'] !== null) {
            // Already sent (a double click or a retry after the first one went through): the same order.
            return $this->repairs->sendToAtelier($itemId, $staffId, $item['open_order'], $note);
        }
        if (!$item['can_send']) {
            throw new TransitionRefusedException(self::whyNot($item));
        }
        if ($taskIds !== []) {
            $offered = array_column($this->atelier->tasks(), 'id');
            if (array_diff($taskIds, $offered) !== []) {
                throw new InvalidArgumentException('A task you chose is not on the price list any more. Please choose again.');
            }
        }

        try {
            $order = $this->atelier->createRepairOrder($itemId, $item['title'], $item['size'], $taskIds, $note);
        } catch (AtelierRefusedException $e) {
            throw self::refusal($e);
        }
        if ($order['item_id'] !== (string) $itemId) {
            throw new AtelierUnavailableException('The atelier sent an answer Backroom does not understand.');
        }
        return $this->repairs->sendToAtelier($itemId, $staffId, $order['number'], $note);
    }

    /**
     * R5: approve or decline extra work. The answer goes to the atelier at once; the same answer
     * twice changes nothing there (the contract), a different one is refused with a message.
     *
     * @return array{title: string, decision: string}
     */
    public function decide(int $orderId, mixed $approvalId, mixed $decision): array
    {
        if (!is_string($approvalId) || !is_string($decision) || !in_array($decision, ['approved', 'declined'], true)) {
            throw new InvalidArgumentException('Choose Approve or Decline.');
        }
        $order = $this->openOrder($orderId);
        try {
            $remote = $this->atelier->decide($order['orderly_number'], $approvalId, $decision);
        } catch (AtelierRefusedException $e) {
            throw self::refusal($e);
        }
        $this->repairs->recordStatus($order['orderly_number'], $remote['status']);
        return ['title' => $order['title'], 'decision' => $decision];
    }

    /**
     * R6: the item comes back. Invoiced: Backroom confirms the collection to the atelier, then
     * stores the invoice total (excl. VAT) as the repair cost. Cancelled by the atelier: back to
     * the archive; if the atelier still invoiced work done, that invoice is the repair cost.
     *
     * @return array{item_id: int, title: string, shelf_code: string, repair_cost: string, cancelled: bool}
     */
    public function takeBack(int $orderId): array
    {
        $order = $this->openOrder($orderId);
        $number = $order['orderly_number'];
        try {
            $remote = $this->atelier->repairOrder($number);
            if ($remote['item_id'] !== (string) $order['item_id']) {
                throw new AtelierUnavailableException('The atelier sent an answer Backroom does not understand.');
            }
            $cancelled = $remote['status'] === 'cancelled';
            if (!$cancelled && ($remote['status'] !== 'invoiced' || $remote['invoice'] === null)) {
                $this->repairs->recordStatus($number, $remote['status']);
                throw new TransitionRefusedException("Nothing changed: the atelier has not invoiced $number yet.");
            }
            if (!$cancelled) {
                $this->atelier->collect($number);          // safe to repeat (the contract)
            }
        } catch (AtelierRefusedException $e) {
            throw self::refusal($e);
        }
        $cost = $remote['invoice']['total_excl_vat'] ?? '0.00';
        $result = $this->repairs->receiveFromAtelier($orderId, $cancelled ? 'cancelled' : 'invoiced', $cost);
        return $result + ['repair_cost' => $cost, 'cancelled' => $cancelled];
    }

    private function openOrder(int $orderId): array
    {
        return $this->repairs->openOrder($orderId)
            ?? throw new TransitionRefusedException('Nothing changed: this repair order is not open any more.');
    }

    /** Sum of the chosen tasks (price x default quantity), excl. VAT, as "36.00". */
    public static function estimate(array $tasks, array $chosenIds): string
    {
        $cents = 0;
        foreach ($tasks as $task) {
            if (in_array($task['id'], $chosenIds, true)) {
                $cents += AtelierFormat::times(AtelierFormat::eurosToCents($task['price']), $task['default_qty']);
            }
        }
        return AtelierFormat::centsToEuros($cents);
    }

    /** The margin once the estimate is spent too (R3: "the new margin"). */
    public static function marginAfter(array $item, string $estimate): ?float
    {
        $costs = AtelierFormat::eurosToCents($item['repair_costs']) + AtelierFormat::eurosToCents($estimate);
        return Repairs::margin($item['sale_price'], $item['purchase_price'], AtelierFormat::centsToEuros($costs));
    }

    /** Why an item can't go to the atelier now, for the page. */
    public static function whyNot(array $item): string
    {
        return match ($item['status']) {
            'in_repair' => "{$item['title']} is already at the atelier.",
            'sold'      => "{$item['title']} is sold.",
            default     => "{$item['title']} is being fetched for a fitting room. Send it once it is in the room or back in the archive.",
        };
    }

    /** The atelier said no: a message staff can act on. */
    public static function refusal(AtelierRefusedException $e): RuntimeException|InvalidArgumentException
    {
        return match ($e->type) {
            'unknown-task', 'too-many-tasks' => new InvalidArgumentException('A task you chose is no longer offered by the atelier. Please choose again.'),
            'nothing-to-repair'              => new InvalidArgumentException('Choose a task or describe what is wrong.'),
            'unauthorized'                   => new AtelierUnavailableException("The atelier does not accept Backroom's key. Please tell the manager."),
            'approval-already-answered'      => new TransitionRefusedException('Nothing changed: this extra work was already answered.'),
            'approval-withdrawn'             => new TransitionRefusedException('Nothing changed: the atelier withdrew this question.'),
            'order-cancelled'                => new TransitionRefusedException('Nothing changed: the atelier cancelled this order.'),
            'not-invoiced'                   => new TransitionRefusedException('Nothing changed: the atelier has not invoiced this order yet.'),
            'not-found'                      => new TransitionRefusedException('Nothing changed: the atelier does not know this order.'),
            default                          => new TransitionRefusedException('Nothing changed: the atelier refused this (' . $e->type . ').'),
        };
    }

    /** @return list<string> 0-3 different ids, each a short string */
    private static function taskIds(mixed $taskIds): array
    {
        $taskIds ??= [];
        if (!is_array($taskIds)) {
            throw new InvalidArgumentException('A task you chose is not on the price list.');
        }
        $ids = [];
        foreach ($taskIds as $id) {
            if (!is_string($id) || !preg_match('/^.{1,64}$/u', $id)) {
                throw new InvalidArgumentException('A task you chose is not on the price list.');
            }
            $ids[] = $id;
        }
        if (count($ids) > self::MAX_TASKS) {
            throw new InvalidArgumentException('Choose at most ' . self::MAX_TASKS . ' tasks.');
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('You chose the same task twice.');
        }
        return $ids;
    }
}
