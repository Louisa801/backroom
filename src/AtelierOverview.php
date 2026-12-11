<?php
declare(strict_types=1);

/**
 * Assignment 3: the Atelier tab (R4, R5) and "Check with atelier" (R7). Reads Backroom's open
 * repair orders, asks the atelier how each one is doing and copies its status. When the atelier
 * can't be reached, the tab shows the last status Backroom saw.
 */
final class AtelierOverview
{
    /** What staff read for each atelier status (R4). Never colour alone: the label is the text. */
    public const LABELS = [
        'new'              => 'Waiting at the atelier',
        'assigned'         => 'Waiting at the atelier',
        'in_progress'      => 'Being repaired',
        'ready_for_review' => 'Repaired, invoice pending',
        'invoiced'         => 'Ready to collect',
        'cancelled'        => 'Cancelled by the atelier',
    ];

    /** Orders missing from the open list are asked for one by one; at most this many per refresh. */
    private const MAX_SINGLE_LOOKUPS = 5;

    private Repairs $repairs;
    private int $lookups = 0;

    public function __construct(PDO $pdo, private AtelierClient $atelier)
    {
        $this->repairs = new Repairs($pdo);
    }

    /**
     * Every open repair order, with the atelier's latest status.
     *
     * @return array{orders: list<array>, message: ?string} message: why the statuses may be old
     */
    public function orders(): array
    {
        $local = $this->repairs->openOrders();
        $message = null;
        $remote = [];
        if ($local !== []) {
            try {
                $remote = $this->byNumber($this->atelier->openRepairOrders());
            } catch (AtelierUnavailableException $e) {
                $message = $e->getMessage() . ' The statuses below are the last ones Backroom saw.';
            } catch (AtelierRefusedException $e) {
                $message = RepairDesk::refusal($e)->getMessage();
            }
        }

        $rows = [];
        foreach ($local as $order) {
            $fresh = $message === null ? ($remote[$order['orderly_number']] ?? $this->single($order['orderly_number'])) : null;
            if ($fresh !== null && $fresh['item_id'] === (string) $order['item_id']) {
                $this->repairs->recordStatus($order['orderly_number'], $fresh['status']);
            } else {
                $fresh = null;
            }
            $rows[] = $this->row($order, $fresh);
        }
        return ['orders' => $rows, 'message' => $message];
    }

    /**
     * R7: every difference between Backroom's items in repair and the atelier's orders.
     *
     * @return list<string> one sentence per difference; empty when everything matches
     * @throws AtelierUnavailableException when the atelier can't be reached
     */
    public function check(): array
    {
        try {
            $remote = $this->byNumber($this->atelier->openRepairOrders());
        } catch (AtelierRefusedException $e) {
            throw new AtelierUnavailableException(RepairDesk::refusal($e)->getMessage());
        }
        $differences = [];
        foreach ($this->repairs->inRepairWithoutOrder() as $item) {
            $differences[] = "{$item['title']} is in repair in Backroom, but has no repair order.";
        }
        $known = [];
        foreach ($this->repairs->openOrders() as $order) {
            $number = $order['orderly_number'];
            $known[$number] = true;
            $atelier = $remote[$number] ?? $this->single($number);
            $differences[] = match (true) {
                $atelier === null                   => "{$order['title']}: the atelier has no open order $number.",
                $atelier['status'] === 'cancelled'  => "{$order['title']}: the atelier cancelled $number. Put it back in the archive.",
                $atelier['collected']               => "{$order['title']}: the atelier says $number was collected, but Backroom has not received it.",
                $atelier['status'] === 'invoiced'   => "{$order['title']}: $number is invoiced and ready to collect.",
                default                             => '',
            };
        }
        foreach ($remote as $number => $atelier) {
            if (!isset($known[$number])) {
                $differences[] = "$number ({$atelier['item_id']}) is open at the atelier, but Backroom has no record of it.";
            }
        }
        return array_values(array_filter($differences));
    }

    /** One row of the tab. */
    private function row(array $order, ?array $fresh): array
    {
        $status = $fresh['status'] ?? $order['status_copy'];
        $total = $fresh['total'] ?? null;
        $costs = AtelierFormat::eurosToCents($order['purchase_price']) + AtelierFormat::eurosToCents($order['repair_costs'])
               + ($total === null ? 0 : AtelierFormat::eurosToCents($total));
        $margin = static fn (int $extra): ?float => Repairs::margin($order['sale_price'], '0', AtelierFormat::centsToEuros($costs + $extra));

        $approvals = [];
        foreach ($fresh['approvals'] ?? [] as $approval) {
            if ($approval['status'] === 'open' && $status !== 'cancelled') {
                $approvals[] = $approval + [
                    'margin_now'   => $margin(0),
                    'margin_after' => $margin(AtelierFormat::eurosToCents($approval['amount'])),
                ];
            }
        }
        return $order + [
            'status'        => $status,
            'label'         => self::LABELS[$status],
            'fresh'         => $fresh !== null,
            'repair_cost'   => $fresh['invoice']['total_excl_vat'] ?? null,
            'cancel_reason' => $fresh['cancel_reason'] ?? null,
            'approvals'     => $approvals,
            'can_receive'   => $fresh !== null && $status === 'invoiced' && $fresh['invoice'] !== null,
            'can_return'    => $fresh !== null && $status === 'cancelled',
        ];
    }

    /** An order that is not in the open list (cancelled or collected), or null when unknown or unreachable. */
    private function single(string $number): ?array
    {
        if (++$this->lookups > self::MAX_SINGLE_LOOKUPS) {
            return null;                                    // shown as the last known status; next refresh tries again
        }
        try {
            return $this->atelier->repairOrder($number);
        } catch (AtelierUnavailableException|AtelierRefusedException) {
            return null;
        }
    }

    /** @return array<string, array> */
    private function byNumber(array $orders): array
    {
        $byNumber = [];
        foreach ($orders as $order) {
            $byNumber[$order['number']] = $order;
        }
        return $byNumber;
    }
}
