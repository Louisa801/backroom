<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A3 5.8: fault tests over real HTTP. AtelierClient with curl against the fake atelier
 * (tests/support/fake_orderly.php under php -S): asleep, too slow, the breaker, a wrong key.
 */
final class AtelierFaultTest extends TestCase
{
    use RequestFixtures {
        setUp as fixturesSetUp;
    }

    private static ?ApiServer $fake = null;
    private static string $state;

    public static function setUpBeforeClass(): void
    {
        self::$state = sys_get_temp_dir() . '/backroom-fault-fake-orderly-' . getmypid() . '.json';
        self::$fake = new ApiServer(['FAKE_ORDERLY_STATE' => self::$state], 'tests/support/fake_orderly.php');
    }

    public static function tearDownAfterClass(): void
    {
        self::$fake?->stop();
        @unlink(self::$state);
    }

    protected function setUp(): void
    {
        $this->fixturesSetUp();
        $this->pdo->exec('DELETE FROM integration_state');
        $this->control('reset');
    }

    private function control(string $what, array $body = []): void
    {
        self::assertSame(200, self::$fake->request('POST', "/__control/$what", ['Content-Type' => 'application/json'], json_encode($body))['status']);
    }

    private function client(string $key = FakeOrderly::KEY): AtelierClient
    {
        return new AtelierClient($this->pdo, 'http://127.0.0.1:' . self::$fake->port . '/api/v1', $key, log: static fn () => null);
    }

    public function testAWorkingAtelier(): void
    {
        self::assertTrue($this->client()->health());
        self::assertSame(['12', '13', '14', '15'], array_column($this->client()->tasks(), 'id'));
        $order = $this->client()->createRepairOrder(42, 'Coat', 'M', ['12'], 'Zip');
        self::assertSame('WO-2001', $order['number']);
        self::assertSame('WO-2001', $this->client()->createRepairOrder(42, 'Coat', 'M', ['12'], 'Zip')['number']);
    }

    public function testASleepingAtelierOpensTheBreakerAfterThreeCalls(): void
    {
        $this->control('sleep', ['seconds' => 60]);
        self::assertFalse($this->client()->health());
        for ($i = 0; $i < 3; $i++) {
            try {
                $this->client()->repairOrder('WO-1');                  // each: 1 try + 2 retries after a 503
                self::fail('Expected the atelier to be unreachable.');
            } catch (AtelierUnavailableException $e) {
                self::assertStringContainsString('cannot be reached', $e->getMessage());
            }
        }
        $start = microtime(true);
        try {
            $this->client()->repairOrder('WO-1');
            self::fail('Expected the breaker to be open.');
        } catch (AtelierUnavailableException $e) {
            self::assertStringContainsString('Atelier unreachable', $e->getMessage());
        }
        self::assertLessThan(0.1, microtime(true) - $start, 'An open breaker makes no call.');

        $this->control('sleep', ['seconds' => 0]);
        self::assertTrue($this->client()->health(), 'Awake again: health closes the breaker.');
        self::assertSame(['12', '13', '14', '15'], array_column($this->client()->tasks(), 'id'));
    }

    public function testATooSlowAtelierGivesUpAfterThreeTries(): void
    {
        $this->control('slow', ['seconds' => 4]);
        $start = microtime(true);
        try {
            $this->client()->tasks();
            self::fail('Expected a time-out.');
        } catch (AtelierUnavailableException $e) {
            self::assertStringContainsString('cannot be reached', $e->getMessage());
        } finally {
            $this->control('slow', ['seconds' => 0]);
        }
        $seconds = microtime(true) - $start;
        self::assertGreaterThan(9.0, $seconds, '3 tries of 3 seconds');
        self::assertLessThan(13.0, $seconds, 'never longer than 3 x 3 s plus the short waits');
    }

    public function testAWrongKeyIsRefusedAndShownAsSuch(): void
    {
        try {
            $this->client('not-the-key')->tasks();
            self::fail('Expected a refusal.');
        } catch (AtelierRefusedException $e) {
            self::assertSame('unauthorized', $e->type);
            self::assertStringContainsString("does not accept Backroom's key", RepairDesk::refusal($e)->getMessage());
        }
    }
}
