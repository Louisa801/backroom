<?php
declare(strict_types=1);

/**
 * Assignment 3 (R2, R3, R6): items that go to Orderly Atelier for repair and come back.
 *
 * Backroom's side only: the calls to the atelier are in AtelierClient. The pages first ask
 * the atelier (it makes or confirms the order), then call one of these functions, so the
 * database changes in one transaction only after the atelier said yes.
 */
final class Repairs
{
    /** The atelier's statuses (contract: RepairOrder.status). */
    public const ATELIER_STATUSES = ['new', 'assigned', 'in_progress', 'ready_for_review', 'invoiced', 'cancelled'];
    public const MAX_DEFECT_NOTE = 500;

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Transition in_archive or in_fitting_room -> in_repair, and store the atelier's order.
     * From a fitting room the item counts as returned for its request (closed when done).
     * The same order again (double click, retry) changes nothing and gives the same row.
     *
     * @return array{id: int, orderly_number: string, created: bool, title: string, shelf_code: string}
     * @throws InvalidArgumentException for a bad order number or defect note
     * @throws TransitionRefusedException when the item may not go (nothing changed)
     */
    public function sendToAtelier(int $itemId, int $staffId, string $orderlyNumber, ?string $defectNote): array
    {
        self::checkOrderNumber($orderlyNumber);
        $note = self::normaliseNote($defectNote);

        return transaction($this->pdo, function () use ($itemId, $staffId, $orderlyNumber, $note): array {
            $item = $this->lockItem($itemId);
            $existing = $this->orderByNumber($orderlyNumber);
            if ($existing !== null) {
                if ((int) $existing['item_id'] === $itemId && $existing['returned_at'] === null) {
                    return $this->result((int) $existing['id'], $orderlyNumber, false, $item);
                }
                throw new TransitionRefusedException("Nothing changed: the atelier's order $orderlyNumber belongs to another item.");
            }

            $request = match ($item['status']) {
                'in_archive'      => null,
                'in_fitting_room' => $this->leaveFittingRoom($itemId),
                'in_repair'       => throw new TransitionRefusedException("Nothing changed: {$item['title']} is already at the atelier."),
                'sold'            => throw new TransitionRefusedException("Nothing changed: {$item['title']} is sold."),
                default           => throw new TransitionRefusedException("Nothing changed: {$item['title']} is being fetched for a fitting room."),
            };

            $this->pdo->prepare("UPDATE items SET status = 'in_repair' WHERE id = :id AND status = :from")
                ->execute(['id' => $itemId, 'from' => $item['status']]);
            $stmt = $this->pdo->prepare(
                'INSERT INTO repair_orders (item_id, orderly_number, defect_note, sent_by)
                 VALUES (:item, :number, :note, :staff) RETURNING id'
            );
            $stmt->execute(['item' => $itemId, 'number' => $orderlyNumber, 'note' => $note, 'staff' => $staffId]);
            $id = (int) $stmt->fetchColumn();

            if ($request !== null) {
                (new Requests($this->pdo))->closeIfDone($request);
            }
            return $this->result($id, $orderlyNumber, true, $item);
        });
    }

    /**
     * Transition in_repair -> in_archive: the item is back from the atelier (R6). Only for an
     * order the atelier invoiced or cancelled; the repair cost (excl. VAT) is stored once.
     *
     * @return array{item_id: int, title: string, shelf_code: string}
     * @throws InvalidArgumentException for a status or cost that is not allowed
     * @throws TransitionRefusedException when the order is unknown or already back
     */
    public function receiveFromAtelier(int $orderId, string $atelierStatus, string $repairCost): array
    {
        if (!in_array($atelierStatus, ['invoiced', 'cancelled'], true)) {
            throw new InvalidArgumentException('Only an order the atelier invoiced or cancelled can come back.');
        }
        if (!preg_match('/^[0-9]{1,6}(\.[0-9]{1,2})?$/', $repairCost)) {
            throw new InvalidArgumentException('The repair cost must be an amount in euros, like 15.00.');
        }

        return transaction($this->pdo, function () use ($orderId, $atelierStatus, $repairCost): array {
            $stmt = $this->pdo->prepare(
                'SELECT r.returned_at, r.orderly_number, i.id AS item_id, i.title, i.shelf_code, i.status
                 FROM repair_orders r JOIN items i ON i.id = r.item_id
                 WHERE r.id = :id FOR UPDATE'
            );
            $stmt->execute(['id' => $orderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                throw new TransitionRefusedException('Nothing changed: there is no such repair order.');
            }
            if ($row['returned_at'] !== null) {
                throw new TransitionRefusedException("Nothing changed: {$row['title']} is already back in the archive.");
            }
            if ($row['status'] !== 'in_repair') {
                throw new TransitionRefusedException("Nothing changed: {$row['title']} is not at the atelier.");
            }

            $this->pdo->prepare(
                'UPDATE repair_orders SET status_copy = :status, repair_cost = :cost, returned_at = now(), last_synced_at = now()
                 WHERE id = :id AND returned_at IS NULL'
            )->execute(['status' => $atelierStatus, 'cost' => $repairCost, 'id' => $orderId]);
            $this->pdo->prepare("UPDATE items SET status = 'in_archive' WHERE id = :id AND status = 'in_repair'")
                ->execute(['id' => $row['item_id']]);

            return ['item_id' => (int) $row['item_id'], 'title' => $row['title'], 'shelf_code' => $row['shelf_code']];
        });
    }

    /**
     * Copy the atelier's status of an open order (the Atelier tab's refresh).
     * Returns false when there is no open order with that number.
     */
    public function recordStatus(string $orderlyNumber, string $atelierStatus): bool
    {
        if (!in_array($atelierStatus, self::ATELIER_STATUSES, true)) {
            throw new InvalidArgumentException('Unknown status from the atelier.');
        }
        $stmt = $this->pdo->prepare(
            'UPDATE repair_orders SET status_copy = :status, last_synced_at = now()
             WHERE orderly_number = :number AND returned_at IS NULL'
        );
        $stmt->execute(['status' => $atelierStatus, 'number' => $orderlyNumber]);
        return $stmt->rowCount() === 1;
    }

    /**
     * The open repair orders (the Atelier tab), oldest first, with what the margin needs.
     *
     * @return list<array{id: int, orderly_number: string, status_copy: string, sent_at: string, last_synced_at: string,
     *   item_id: int, title: string, size: string, shelf_code: string, sale_price: string, purchase_price: string,
     *   repair_costs: string, photo_url: string}>
     */
    public function openOrders(): array
    {
        $rows = $this->pdo->query(
            "SELECT r.id, r.orderly_number, r.status_copy, r.sent_at, r.last_synced_at,
                    i.id AS item_id, i.title, i.size, i.shelf_code, i.sale_price, i.purchase_price, i.photo_id, i.photo_path,
                    coalesce((SELECT sum(repair_cost) FROM repair_orders p WHERE p.item_id = i.id), 0)::numeric(8,2) AS repair_costs
             FROM repair_orders r JOIN items i ON i.id = r.item_id
             WHERE r.returned_at IS NULL
             ORDER BY r.sent_at, r.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'orderly_number' => $r['orderly_number'], 'status_copy' => $r['status_copy'],
            'sent_at' => $r['sent_at'], 'last_synced_at' => $r['last_synced_at'], 'item_id' => (int) $r['item_id'],
            'title' => $r['title'], 'size' => $r['size'], 'shelf_code' => $r['shelf_code'], 'sale_price' => $r['sale_price'],
            'purchase_price' => $r['purchase_price'], 'repair_costs' => $r['repair_costs'],
            'photo_url' => Items::photoUrl($r['photo_id'], $r['photo_path']),
        ], $rows);
    }

    /** One open order by its id, or null. */
    public function openOrder(int $orderId): ?array
    {
        foreach ($this->openOrders() as $order) {
            if ($order['id'] === $orderId) {
                return $order;
            }
        }
        return null;
    }

    /** Items in repair without an open order (should never happen; R7 shows it). @return list<array{id: int, title: string}> */
    public function inRepairWithoutOrder(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'title' => $r['title']], $this->pdo->query(
            "SELECT id, title FROM items i WHERE status = 'in_repair'
             AND NOT EXISTS (SELECT 1 FROM repair_orders r WHERE r.item_id = i.id AND r.returned_at IS NULL) ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * An item for the Send to atelier form: its prices, earlier repair costs and whether it may go.
     *
     * @return array{id: int, title: string, size: string, status: string, shelf_code: string, purchase_price: string,
     *   sale_price: string, photo_url: string, repair_costs: string, can_send: bool, open_order: ?string}|null
     */
    public function itemForSending(int $itemId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT i.id, i.title, i.size, i.status, i.shelf_code, i.purchase_price, i.sale_price, i.photo_id, i.photo_path,
                    coalesce((SELECT sum(repair_cost) FROM repair_orders WHERE item_id = i.id), 0)::numeric(8,2) AS repair_costs,
                    (SELECT orderly_number FROM repair_orders WHERE item_id = i.id AND returned_at IS NULL) AS open_order
             FROM items i WHERE i.id = :id"
        );
        $stmt->execute(['id' => $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'id' => (int) $row['id'], 'title' => $row['title'], 'size' => $row['size'], 'status' => $row['status'],
            'shelf_code' => $row['shelf_code'], 'purchase_price' => $row['purchase_price'], 'sale_price' => $row['sale_price'],
            'photo_url' => Items::photoUrl($row['photo_id'] === null ? null : (int) $row['photo_id'], $row['photo_path']),
            'repair_costs' => $row['repair_costs'], 'can_send' => in_array($row['status'], ['in_archive', 'in_fitting_room'], true),
            'open_order' => $row['open_order'],
        ];
    }

    /**
     * Margin = (sale price - purchase price - repair costs) / sale price (R5, R8), all excl. VAT.
     * Amounts are NUMERIC strings; worked out in cents. Null when there is no sale price.
     */
    public static function margin(string $salePrice, string $purchasePrice, string $repairCosts): ?float
    {
        $sale = AtelierFormat::eurosToCents($salePrice);
        if ($sale === 0) {
            return null;
        }
        return ($sale - AtelierFormat::eurosToCents($purchasePrice) - AtelierFormat::eurosToCents($repairCosts)) / $sale;
    }

    // ------------------------------------------------------------------

    /** @throws InvalidArgumentException */
    public static function checkOrderNumber(string $number): void
    {
        if (!preg_match('/^WO-[0-9]{1,18}$/', $number)) {
            throw new InvalidArgumentException('The atelier sent an order number Backroom does not understand.');
        }
    }

    /** The defect note: trimmed, empty = none, at most 500 characters. */
    public static function normaliseNote(?string $note): ?string
    {
        $note = trim((string) $note);
        if ($note === '') {
            return null;
        }
        if (mb_strlen($note) > self::MAX_DEFECT_NOTE) {
            throw new InvalidArgumentException('The defect description can have at most ' . self::MAX_DEFECT_NOTE . ' characters.');
        }
        return $note;
    }

    /** @return array{id: int, title: string, status: string, shelf_code: string} the item, locked */
    private function lockItem(int $itemId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, title, status, shelf_code FROM items WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $itemId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($item === false) {
            throw new TransitionRefusedException('Nothing changed: there is no such item.');
        }
        return $item;
    }

    private function orderByNumber(string $number): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, item_id, returned_at FROM repair_orders WHERE orderly_number = :number FOR UPDATE');
        $stmt->execute(['number' => $number]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The item leaves its fitting room: outcome 'returned'. @return int the request id */
    private function leaveFittingRoom(int $itemId): int
    {
        $stmt = $this->pdo->prepare('SELECT request_id FROM request_items WHERE item_id = :item AND outcome IS NULL');
        $stmt->execute(['item' => $itemId]);
        $requestId = $stmt->fetchColumn();
        if ($requestId === false) {
            throw new TransitionRefusedException('Nothing changed: this item is not part of an open request.');
        }
        $requestId = (int) $requestId;
        (new Requests($this->pdo))->lockFittingRoomItem($requestId, $itemId);
        $this->pdo->prepare(
            "UPDATE request_items SET outcome = 'returned', outcome_at = now() WHERE request_id = :request AND item_id = :item AND outcome IS NULL"
        )->execute(['request' => $requestId, 'item' => $itemId]);
        return $requestId;
    }

    private function result(int $id, string $number, bool $created, array $item): array
    {
        return ['id' => $id, 'orderly_number' => $number, 'created' => $created,
                'title' => $item['title'], 'shelf_code' => $item['shelf_code']];
    }
}
