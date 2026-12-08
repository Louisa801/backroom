<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** A3 5.7 (R8): "Repaired by our atelier" on the tablet's card and item page. */
final class RepairedLabelTest extends TestCase
{
    use RequestFixtures;

    private function cameBack(int $itemId, string $status, string $cost, string $number): void
    {
        $repairs = new Repairs($this->pdo);
        $staff = (int) $this->value("SELECT id FROM staff_users WHERE email = 'fixtures@backroom.test'");
        $order = $repairs->sendToAtelier($itemId, $staff, $number, 'x');
        $repairs->receiveFromAtelier($order['id'], $status, $cost);
    }

    private function inArchive(int $id): ?array
    {
        foreach ((new Items($this->pdo))->filterArchive(['category' => $this->categoryId]) as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        return null;
    }

    public function testARepairedItemSaysSo(): void
    {
        $id = $this->makeItem('Mended coat');
        $this->cameBack($id, 'invoiced', '12.00', 'WO-7001');
        self::assertTrue($this->inArchive($id)['repaired']);
        self::assertTrue((new Items($this->pdo))->findInArchive($id)['repaired']);
    }

    public function testNotRepairedOrCancelledSaysNothing(): void
    {
        $plain = $this->makeItem('Plain coat');
        $cancelled = $this->makeItem('Cancelled coat');
        $this->cameBack($cancelled, 'cancelled', '0.00', 'WO-7002');
        self::assertFalse($this->inArchive($plain)['repaired']);
        self::assertFalse($this->inArchive($cancelled)['repaired']);
        self::assertFalse((new Items($this->pdo))->findInArchive($plain)['repaired']);
    }

    public function testTheLabelIsOnThePage(): void
    {
        $item = ['id' => 1, 'title' => 'Mended', 'size' => 'M', 'sale_price' => '10.00', 'photo_url' => '/x.jpg', 'repaired' => true];
        ob_start();
        require __DIR__ . '/../../templates/item_card.php';
        $html = (string) ob_get_clean();
        self::assertStringContainsString('Repaired by our atelier', $html);
    }
}
