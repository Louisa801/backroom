<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A3 5.4: AtelierClient with a scripted transport: requests, retries, the breaker, the cache. */
final class AtelierClientTest extends TestCase
{
    use RequestFixtures;
    use AtelierFakes;

    // ------------------------------------------------------------------ the request

    public function testARequestCarriesTheKeyAndARequestId(): void
    {
        $this->answers = [self::json(200, ['data' => [self::task()]])];
        $this->client()->tasks();

        $call = $this->calls[0];
        self::assertSame('GET', $call['method']);
        self::assertSame('https://atelier.example/api/v1/tasks', $call['url']);
        self::assertSame('Bearer atelier-test-key-123', $call['headers']['Authorization']);
        self::assertSame('application/json', $call['headers']['Accept']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $call['headers']['X-Request-ID']);
    }

    public function testCreatingARepairOrderSendsTheContractFields(): void
    {
        $this->answers = [self::json(201, self::order())];
        $order = $this->client()->createRepairOrder(42, str_repeat('t', 250), 'M', ['12', '13'], 'Zip broken');

        $call = $this->calls[0];
        self::assertSame('POST', $call['method']);
        self::assertSame('https://atelier.example/api/v1/repair-orders', $call['url']);
        self::assertSame('application/json', $call['headers']['Content-Type']);
        $body = json_decode($call['body'], true);
        self::assertSame(['item_id' => '42', 'title' => str_repeat('t', 200), 'size' => 'M',
                          'task_ids' => ['12', '13'], 'defect_note' => 'Zip broken'], $body);
        self::assertSame('WO-2001', $order['number']);
        self::assertSame('18.00', $order['total']);
    }

    public function testWithoutTasksTheListIsEmptyAndWithoutANoteItIsNull(): void
    {
        $this->answers = [self::json(201, self::order())];
        $this->client()->createRepairOrder(42, 'Coat', 'M', [], null);
        self::assertSame(['item_id' => '42', 'title' => 'Coat', 'size' => 'M', 'task_ids' => [], 'defect_note' => null],
            json_decode($this->calls[0]['body'], true));
    }

    public function testDecisionAndCollectionArePuts(): void
    {
        $this->answers = [self::json(200, self::order('WO-7', 'in_progress')), self::json(200, self::order('WO-7', 'invoiced'))];
        $client = $this->client();
        $client->decide('WO-7', 'ap_1', 'approved');
        $client->collect('WO-7');

        self::assertSame('PUT', $this->calls[0]['method']);
        self::assertSame('https://atelier.example/api/v1/repair-orders/WO-7/approvals/ap_1/decision', $this->calls[0]['url']);
        self::assertSame(['decision' => 'approved'], json_decode($this->calls[0]['body'], true));
        self::assertSame('https://atelier.example/api/v1/repair-orders/WO-7/collection', $this->calls[1]['url']);
    }

    public function testABadOrderNumberOrDecisionNeverReachesTheUrl(): void
    {
        $client = $this->client();
        foreach ([fn () => $client->repairOrder('../admin'), fn () => $client->collect('WO-1?x=1'),
                  fn () => $client->decide('WO-1', 'a', 'maybe'), fn () => $client->decide('WO-1', '..', 'approved'),
                  fn () => $client->decide('WO-1', '.', 'approved'), fn () => $client->decide('WO-1', 'a/b', 'approved')] as $call) {
            try {
                $call();
                self::fail('Expected a refusal.');
            } catch (InvalidArgumentException) {
            }
        }
        self::assertSame([], $this->calls);
    }

    public function testOpenOrdersAreReadPageByPage(): void
    {
        $page = fn (int $n, int $total) => self::json(200, ['data' => [self::order("WO-$n")], 'page' => $n, 'page_size' => 100, 'total' => $total]);
        $this->answers = [$page(1, 150), $page(2, 150)];
        $orders = $this->client()->openRepairOrders();
        self::assertSame(['WO-1', 'WO-2'], array_column($orders, 'number'));
        self::assertStringEndsWith('/repair-orders?open=true&page=1&page_size=100', $this->calls[0]['url']);
        self::assertStringEndsWith('page=2&page_size=100', $this->calls[1]['url']);
    }

    // ------------------------------------------------------------------ retries

    public function testATimeoutIsRetriedTwiceThenGivesUp(): void
    {
        $this->answers = [self::timeout(), self::timeout(), self::timeout()];
        $this->expectUnavailable(fn () => $this->client()->repairOrder('WO-1'));
        self::assertCount(3, $this->calls);
        self::assertCount(2, $this->slept);
    }

    public function testA503ThenSuccessWorks(): void
    {
        $this->answers = [self::problem(503, 'internal-error'), self::json(200, self::order('WO-1'))];
        self::assertSame('WO-1', $this->client()->repairOrder('WO-1')['number']);
        self::assertCount(2, $this->calls);
    }

    public function testA429WithAShortRetryAfterIsRetried(): void
    {
        $this->answers = [self::problem(429, 'rate-limited', ['retry-after' => '1']), self::json(200, self::order('WO-1'))];
        $this->client()->repairOrder('WO-1');
        self::assertSame([1.0], $this->slept);
    }

    public function testA429WithALongRetryAfterIsNotWaitedFor(): void
    {
        $this->answers = [self::problem(429, 'rate-limited', ['retry-after' => '30'])];
        $this->expectUnavailable(fn () => $this->client()->repairOrder('WO-1'), 'busy');
        self::assertCount(1, $this->calls);
    }

    #[DataProvider('notRetried')]
    public function testOtherFailuresAreNotRetried(array|Throwable $answer): void
    {
        $this->answers = [$answer];
        $this->expectUnavailable(fn () => $this->client()->repairOrder('WO-1'));
        self::assertCount(1, $this->calls);
    }

    public static function notRetried(): array
    {
        return [
            'connection refused' => [new AtelierTransportException('connection')],
            'a 500'              => [self::problem(500, 'internal-error')],
            'a redirect'         => [['status' => 302, 'headers' => ['location' => 'https://evil.example'], 'body' => '']],
            'not JSON'           => [['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html>']],
            'too big'            => [new AtelierTransportException('too_big')],
        ];
    }

    public function testAnAnswerThatDoesNotMatchTheContractIsRefused(): void
    {
        $this->answers = [self::json(200, self::order('WO-1', 'on_fire'))];
        $this->expectUnavailable(fn () => $this->client()->repairOrder('WO-1'), 'does not understand');
    }

    // ------------------------------------------------------------------ problems from the atelier

    public function testAProblemFromTheAtelierIsRefusedWithItsType(): void
    {
        $this->answers = [self::problem(409, 'approval-already-answered')];
        try {
            $this->client()->decide('WO-1', '5', 'approved');
            self::fail('Expected a refusal.');
        } catch (AtelierRefusedException $e) {
            self::assertSame('approval-already-answered', $e->type);
            self::assertSame(409, $e->status);
        }
    }

    public function testAStrangeProblemTypeIsNotTrusted(): void
    {
        $this->answers = [self::json(404, ['type' => '<script>', 'status' => 404])];
        try {
            $this->client()->repairOrder('WO-1');
            self::fail('Expected a refusal.');
        } catch (AtelierRefusedException $e) {
            self::assertSame('unknown', $e->type);
        }
    }

    // ------------------------------------------------------------------ the breaker

    public function testThreeFailedCallsOpenTheBreakerFor30Seconds(): void
    {
        $this->answers = [self::problem(500, 'internal-error'), self::problem(500, 'internal-error'), self::problem(500, 'internal-error')];
        $client = $this->client();
        for ($i = 0; $i < 3; $i++) {
            $this->expectUnavailable(fn () => $client->repairOrder('WO-1'));
        }
        $this->expectUnavailable(fn () => $this->sameClient()->repairOrder('WO-1'), 'unreachable');
        self::assertCount(3, $this->calls);                         // the 4th call never left Backroom

        $this->clock += 29;
        $this->expectUnavailable(fn () => $this->sameClient()->repairOrder('WO-1'), 'unreachable');
        self::assertCount(3, $this->calls);
    }

    public function testAfter30SecondsOneTrialCallIsMade(): void
    {
        $this->openTheBreaker();
        $this->clock += 31;
        $this->answers = [self::json(200, self::order('WO-1'))];
        self::assertSame('WO-1', $this->sameClient()->repairOrder('WO-1')['number']);

        $this->answers = [self::json(200, self::order('WO-1'))];
        $this->sameClient()->repairOrder('WO-1');                   // closed again: calls go through
        self::assertCount(5, $this->calls);
    }

    public function testAFailedTrialOpensTheBreakerAgain(): void
    {
        $this->openTheBreaker();
        $this->clock += 31;
        $this->answers = [self::problem(500, 'internal-error')];
        $this->expectUnavailable(fn () => $this->sameClient()->repairOrder('WO-1'));
        $this->expectUnavailable(fn () => $this->sameClient()->repairOrder('WO-1'), 'unreachable');
        self::assertCount(4, $this->calls);
    }

    public function testOnlyOnePageGetsTheTrialCall(): void
    {
        $this->openTheBreaker();
        $this->clock += 31;
        $this->answers = [function () {
            // While the trial call is under way, another page view tries too.
            $this->expectUnavailable(fn () => $this->sameClient()->repairOrder('WO-2'), 'unreachable');
            return self::json(200, self::order('WO-1'));
        }];
        $this->sameClient()->repairOrder('WO-1');
        self::assertCount(4, $this->calls);
    }

    public function testAProblemFromTheAtelierDoesNotCountAsAFailure(): void
    {
        $this->answers = [self::problem(500, 'internal-error'), self::problem(500, 'internal-error'),
                          self::problem(404, 'not-found'), self::problem(500, 'internal-error'), self::json(200, self::order('WO-1'))];
        $client = $this->client();
        $this->expectUnavailable(fn () => $client->repairOrder('WO-1'));
        $this->expectUnavailable(fn () => $client->repairOrder('WO-1'));
        try {
            $client->repairOrder('WO-1');
        } catch (AtelierRefusedException) {
        }
        $this->expectUnavailable(fn () => $client->repairOrder('WO-1'));
        self::assertSame('WO-1', $client->repairOrder('WO-1')['number']);   // not open: only 1 failure in a row
    }

    public function testHealthIsAllowedWhileTheBreakerIsOpenAndClosesIt(): void
    {
        $this->openTheBreaker();
        $this->answers = [self::json(200, ['status' => 'ok']), self::json(200, self::order('WO-1'))];
        self::assertTrue($this->sameClient()->health());
        self::assertSame('WO-1', $this->sameClient()->repairOrder('WO-1')['number']);
    }

    public function testAFailedHealthCheckIsNoFailure(): void
    {
        $this->answers = [self::timeout(), self::timeout(), self::timeout(), self::timeout(), self::json(200, self::order('WO-1'))];
        $client = $this->client();
        for ($i = 0; $i < 4; $i++) {
            self::assertFalse($client->health());
        }
        self::assertSame('WO-1', $client->repairOrder('WO-1')['number']);
        self::assertCount(5, $this->calls);                         // health is never retried
    }

    // ------------------------------------------------------------------ the price list

    public function testThePriceListIsCachedForTenMinutes(): void
    {
        $this->answers = [self::json(200, ['data' => [self::task('12', 'Replace zip', 1850)]]),
                          self::json(200, ['data' => [self::task('12', 'Replace zip', 2000)]])];
        $client = $this->client();
        self::assertSame('18.50', $client->tasks()[0]['price']);
        $this->clock += 599;
        self::assertSame('18.50', $this->sameClient()->tasks()[0]['price']);
        self::assertCount(1, $this->calls);
        $this->clock += 2;
        self::assertSame('20.00', $this->sameClient()->tasks()[0]['price']);
    }

    public function testATaskThatDoesNotMatchTheContractIsLeftOut(): void
    {
        $bad = self::task('13');
        $bad['unit_price_excl_vat'] = ['amount' => 1.5, 'currency' => 'EUR'];
        $tooDear = self::task('14', 'Gold thread', 99_999_999);
        $tooDear['default_qty'] = '999999';                    // price x quantity over 999,999.99
        $this->answers = [self::json(200, ['data' => [self::task('12'), $bad, 'nonsense', $tooDear]])];
        self::assertSame(['12'], array_column($this->client()->tasks(), 'id'));
    }

    // ------------------------------------------------------------------ settings, logs

    public function testWithoutSettingsNothingIsCalled(): void
    {
        $client = $this->client(null, null);
        self::assertFalse($client->isConfigured());
        $this->expectUnavailable(fn () => $client->tasks(), 'not set up');
        self::assertFalse($client->health());
        self::assertSame([], $this->calls);
    }

    public function testTheKeyIsNeverLogged(): void
    {
        $this->answers = [self::json(200, ['data' => []]), self::problem(401, 'unauthorized')];
        $client = $this->client();
        $client->tasks();
        try {
            $client->repairOrder('WO-1');
        } catch (AtelierRefusedException) {
        }
        $log = implode("\n", $this->logLines);
        self::assertStringContainsString('GET /tasks 200', $log);
        self::assertStringNotContainsString('atelier-test-key-123', $log);
        self::assertStringNotContainsString('Bearer', $log);
    }

    #[DataProvider('settings')]
    public function testTheSettingsComeFromTheEnvironment(string $url, ?string $expected): void
    {
        putenv("ATELIER_URL=$url");
        try {
            self::assertSame($expected, AtelierClient::baseUrlFromEnv());
        } finally {
            putenv('ATELIER_URL');
        }
    }

    public static function settings(): array
    {
        return [
            'https'            => ['https://orderly-atelier.onrender.com/api/v1/', 'https://orderly-atelier.onrender.com/api/v1'],
            'local http'       => ['http://127.0.0.1:5001/api/v1', 'http://127.0.0.1:5001/api/v1'],
            'localhost http'   => ['http://localhost:5001/api/v1', 'http://localhost:5001/api/v1'],
            'http elsewhere'   => ['http://orderly-atelier.onrender.com/api/v1', null],
            'no scheme'        => ['orderly-atelier.onrender.com', null],
            'a password in it' => ['https://u:p@atelier.example/api/v1', null],
            'a query'          => ['https://atelier.example/api/v1?x=1', null],
            'file'             => ['file:///etc/passwd', null],
        ];
    }

    // ------------------------------------------------------------------

    private function openTheBreaker(): void
    {
        $this->answers = [self::problem(500, 'internal-error'), self::problem(500, 'internal-error'), self::problem(500, 'internal-error')];
        $client = $this->client();
        for ($i = 0; $i < 3; $i++) {
            $this->expectUnavailable(fn () => $client->repairOrder('WO-1'));
        }
    }

    private function expectUnavailable(Closure $call, string $message = ''): void
    {
        try {
            $call();
            self::fail('Expected AtelierUnavailableException.');
        } catch (AtelierUnavailableException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
