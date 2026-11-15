<?php

declare(strict_types=1);

namespace BasilBook\Canadia\Tests;

use BasilBook\Canadia\CanadiaClient;
use BasilBook\Canadia\CanadiaConfig;
use BasilBook\Canadia\CanadiaPayment;
use BasilBook\Canadia\Exception\CanadiaInputException;
use BasilBook\Canadia\Exception\CanadiaRefusedException;
use BasilBook\Canadia\Exception\CanadiaUnreachableException;
use BasilBook\Canadia\CanadiaMemoryTokenStore;
use BasilBook\Khqr\Khqr;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** Ported from Bill&Go's canadia.service.spec.ts, case for case where it applies. */
final class CanadiaTest extends TestCase
{
    private FakeGateway $gateway;
    private int $nowMs;

    protected function setUp(): void
    {
        $this->gateway = new FakeGateway();
        $this->nowMs = 1_763_190_000_000;
        $this->gateway->now = fn (): int => intdiv($this->nowMs, 1000);
    }

    /** @var list<array{string, string}> */
    private array $logged = [];

    private function svc(array $config = [], ?CanadiaMemoryTokenStore $tokens = null): CanadiaClient
    {
        $clock = fn (): \DateTimeImmutable => \DateTimeImmutable::createFromFormat('U.v', sprintf('%d.%03d', intdiv($this->nowMs, 1000), $this->nowMs % 1000)) ?: throw new \LogicException();
        $log = fn (string $level, string $message) => $this->logged[] = [$level, $message];
        return new CanadiaClient(
            $config + ['username' => FakeGateway::USERNAME, 'password' => FakeGateway::PASSWORD, 'apiKey' => FakeGateway::API_KEY, 'sandbox' => true, 'tokens' => $tokens, 'now' => $clock, 'log' => $log],
            $this->gateway,
        );
    }

    private function qrRoute(?int $expiry = null): void
    {
        $expiry ??= $this->nowMs + 300_000;
        $this->gateway->routes[CanadiaClient::PATHS['init']] = static fn (): array => FakeGateway::ok(['paymentId' => 'p1', 'paymentQr' => '000201', 'paymentTimeoutMillis' => $expiry]);
    }

    // --- the hash ---

    public function testRunsTheValuesTogetherThenTheTimestampThenTheKeyAsSha256Hex(): void
    {
        $expected = hash('sha256', '100order_1KHR' . '1700000000000' . 'key');
        self::assertSame($expected, CanadiaClient::hash('key', ['100', 'order_1', 'KHR'], 1700000000000));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $expected);
    }

    public function testIsWhatTheGatewayChecksARequestSignedWithAnotherKeyIsRefused(): void
    {
        $e = $this->error(fn () => $this->svc(['apiKey' => 'wrong-key'])->createKhqr('o1', 100, 'USD'));
        self::assertInstanceOf(CanadiaRefusedException::class, $e);
        self::assertSame('unauthorized', $e->reason);
    }

    // --- the kept token ---

    public function testSignsInOnceAndReusesTheTokenAcrossCalls(): void
    {
        $this->qrRoute();
        $svc = $this->svc();
        $svc->createKhqr('o1', 100, 'USD');
        $svc->createKhqr('o2', 100, 'USD');
        self::assertSame(1, $this->gateway->issued);
    }

    public function testSignsInAgainOnceTheTokenIsNearItsExp(): void
    {
        $this->qrRoute();
        $this->gateway->tokenLife = 600;
        $svc = $this->svc();
        $svc->createKhqr('o1', 100, 'USD');
        $this->nowMs += 570_000; // 9.5 minutes of a 10-minute token: inside the 60-second slack
        $svc->createKhqr('o2', 100, 'USD');
        self::assertSame(2, $this->gateway->issued);
    }

    public function testUsesTheFallbackLifetimeForATokenWithNoExp(): void
    {
        self::assertNull(CanadiaClient::jwtExpiresAt($this->gateway->jwt(null)));
        self::assertSame((intdiv($this->nowMs, 1000) + 60) * 1000, CanadiaClient::jwtExpiresAt($this->gateway->jwt(60)));
        $this->qrRoute();
        $this->gateway->tokenLife = null;
        $tokens = new CanadiaMemoryTokenStore();
        $this->svc(tokens: $tokens)->createKhqr('o1', 100, 'USD');
        self::assertSame($this->nowMs + 300_000, $tokens->get('https://sandbox-pay.canadiabank.com.kh/sandbox|' . FakeGateway::USERNAME)['expiresAt'] ?? null);
    }

    public function testSignsInAgainAndRetriesOnceWhenTheGatewaySaysTheTokenIsNoGood(): void
    {
        $this->qrRoute();
        $svc = $this->svc();
        $svc->createKhqr('o1', 100, 'USD');
        $this->gateway->currentToken = 'stale';
        $svc->createKhqr('o2', 100, 'USD');
        self::assertSame(2, $this->gateway->issued);
    }

    public function testKeepsTheTokenInTheStoreItIsGiven(): void
    {
        $this->qrRoute();
        $tokens = new CanadiaMemoryTokenStore();
        $this->svc(tokens: $tokens)->createKhqr('o1', 100, 'USD');
        $this->svc(tokens: $tokens)->createKhqr('o2', 100, 'USD');
        self::assertSame(1, $this->gateway->issued, 'a second client with the same store signs in no more');
    }

    // --- body codes to typed errors ---

    /** @return iterable<array{string, string}> */
    public static function refusals(): iterable
    {
        yield ['PG_INVALID_REQUEST', 'invalid_request'];
        yield ['PG_EXTERNAL_ID_EXIST', 'duplicate'];
        yield ['PYM_NOT_FOUND', 'not_found'];
        yield ['PG_GENERATE_DEEPLINK_FAILED', 'deeplink'];
        yield ['PG_MERCHANT_INACTIVE', 'merchant_inactive'];
        yield ['PG_MERCHANT_NOT_EXIST', 'merchant_unknown'];
        yield ['PG_MERCHANT_UNAUTHORIZED', 'merchant_unauthorized'];
        yield ['PG_SYSTEM_UNDER_MAINTENANCE', 'maintenance'];
        yield ['SOMETHING_NEW', 'unknown'];
    }

    #[DataProvider('refusals')]
    public function testMapsABodyCodeToItsTypedError(string $code, string $reason): void
    {
        $this->gateway->routes[CanadiaClient::PATHS['init']] = static fn (): array => FakeGateway::refuse($code);
        $e = $this->error(fn () => $this->svc()->createKhqr('o1', 100, 'USD'));
        self::assertInstanceOf(CanadiaRefusedException::class, $e);
        self::assertSame($reason, $e->reason);
        self::assertSame($code, $e->canadiaCode);
        self::assertSame("Canadia Bank refused the request: {$reason} ({$code})", $e->getMessage());
        self::assertSame(['warn', "Canadia /tps/api/payment/init refused: {$code}"], $this->logged[0]);
    }

    public function testAnswersAnUnauthorizedBodyOnHttp401WithOneFreshTokenThenTheTypedError(): void
    {
        $this->gateway->routes[CanadiaClient::PATHS['init']] = static fn (): array => FakeGateway::refuse('PG_UNAUTHORIZED', 401);
        $e = $this->error(fn () => $this->svc()->createKhqr('o1', 100, 'USD'));
        self::assertInstanceOf(CanadiaRefusedException::class, $e);
        self::assertSame('unauthorized', $e->reason);
        self::assertSame(2, $this->gateway->issued);
    }

    public function testIsUnreachableWhenNoStatusComesBack(): void
    {
        $down = new class () implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(503, [], '<html>down</html>');
            }
        };
        $logged = [];
        $svc = new CanadiaClient(['username' => 'u', 'password' => 'p', 'apiKey' => 'k', 'log' => function (string $l, string $m) use (&$logged): void {
            $logged[] = [$l, $m];
        }], $down);
        $e = $this->error(fn () => $svc->createKhqr('o1', 100, 'USD'));
        self::assertInstanceOf(CanadiaUnreachableException::class, $e);
        self::assertSame(503, $e->status);
        self::assertSame('Canadia Bank did not answer', $e->getMessage());
        self::assertSame([['warn', 'Canadia /api/authenticate answered 503 with no status']], $logged);
        $this->gateway->offline = true;
        $e = $this->error(fn () => $this->svc()->createKhqr('o1', 100, 'USD'));
        self::assertInstanceOf(CanadiaUnreachableException::class, $e);
        self::assertNull($e->status);
        self::assertSame(['warn', 'Canadia /api/authenticate did not answer: offline'], $this->logged[0]);
    }

    // --- status values ---

    /** @return iterable<array{string, string}> */
    public static function statuses(): iterable
    {
        yield ['PENDING', 'pending'];
        yield ['SUCCESS', 'paid'];
        yield ['FAILED', 'failed'];
        yield ['CANCELLED', 'cancelled'];
        yield ['WHATEVER', 'pending'];
    }

    #[DataProvider('statuses')]
    public function testReadsAStatusWithTheAmountInMinorUnits(string $raw, string $status): void
    {
        $this->gateway->routes[CanadiaClient::PATHS['status']] = static fn (): array => FakeGateway::ok(['externalId' => 'o1', 'status' => $raw, 'refNumber' => 'FT1', 'amount' => 4.5, 'ccy' => 'USD']);
        self::assertEquals(new CanadiaPayment($status, 'FT1', 450, 'USD'), $this->svc()->status('o1'));
        self::assertSame($raw === 'WHATEVER' ? [['warn', 'Canadia status WHATEVER is not known: read as pending']] : [], $this->logged);
    }

    public function testReadsAnExpiredQrAsExpiredNotAsAnError(): void
    {
        $this->gateway->routes[CanadiaClient::PATHS['status']] = static fn (): array => FakeGateway::refuse('PG_GET_STATUS_FAILED');
        self::assertEquals(new CanadiaPayment('expired', null, null, null), $this->svc()->status('o1'));
    }

    public function testSignsTheStatusCallByExternalIdTimestampAndKey(): void
    {
        $this->gateway->routes[CanadiaClient::PATHS['status']] = static fn (): array => FakeGateway::ok(['status' => 'PENDING']);
        $p = $this->svc()->status('o1');
        self::assertNull($p->amount);
        $call = $this->gateway->calls(CanadiaClient::PATHS['status'])[0];
        self::assertSame('EXTERNAL_ID', $call['body']['type']);
        self::assertSame('o1', $call['body']['externalId']);
        self::assertSame((string) $this->nowMs, $call['body']['timestamp']);
        self::assertSame(CanadiaClient::hash(FakeGateway::API_KEY, ['o1'], (int) $call['body']['timestamp']), $call['body']['hash']);
    }

    // --- refunds ---

    private function refundRoute(): void
    {
        $this->gateway->routes[CanadiaClient::PATHS['refund']] = static fn (): array => FakeGateway::ok(['refundTrxnRef' => 'FT9', 'refundTrxnDate' => '20261114 10:00:00', 'refundAmount' => 9.9, 'refundCcy' => 'USD']);
    }

    public function testRefundsAWholePaymentByItsRefNumberWithTheReasonNoAmount(): void
    {
        $this->refundRoute();
        $out = $this->svc()->refund('FT1', 'Customer cancelled order');
        self::assertSame(['FT9', 990, 'USD', '20261114 10:00:00'], [$out->refundRef, $out->amount, $out->currency, $out->at]);
        $call = $this->gateway->calls(CanadiaClient::PATHS['refund'])[0];
        self::assertArrayNotHasKey('amount', $call['body']);
        self::assertSame(CanadiaClient::hash(FakeGateway::API_KEY, ['Customer cancelled order', 'FT1'], (int) $call['body']['timestamp']), $call['body']['hash']);
    }

    public function testRefundsPartOfAPaymentAmountAndCurrencyGoInAndIntoTheHash(): void
    {
        $this->refundRoute();
        $this->svc()->refund('FT1', 'Customer dispute', 990, 'USD');
        $call = $this->gateway->calls(CanadiaClient::PATHS['refund'])[0];
        self::assertSame(['refNumber' => 'FT1', 'amount' => 9.9, 'ccy' => 'USD', 'reason' => 'Customer dispute'], array_diff_key($call['body'], ['timestamp' => 1, 'hash' => 1]));
        self::assertSame(CanadiaClient::hash(FakeGateway::API_KEY, ['Customer dispute', 'FT1', '9.9', 'USD'], (int) $call['body']['timestamp']), $call['body']['hash']);
    }

    public function testRefusesAPartialRefundWithNoCurrencyOrNoAmountAboveZeroBeforeSendingAnything(): void
    {
        foreach ([fn () => $this->svc()->refund('FT1', 'x', 100), fn () => $this->svc()->refund('FT1', 'x', 0, 'USD')] as $call) {
            $e = $this->error($call);
            self::assertInstanceOf(CanadiaInputException::class, $e);
            self::assertSame('amount', $e->problem);
        }
        self::assertSame([], $this->gateway->calls(CanadiaClient::PATHS['refund']));
    }

    // --- createKhqr ---

    public function testReturnsTheKhqrStringAndItsExpiryAndSignsAmountExternalIdAndCurrency(): void
    {
        $expiry = $this->nowMs + 300_123;
        $this->gateway->routes[CanadiaClient::PATHS['init']] = static fn (): array => FakeGateway::ok(['paymentId' => 'p1', 'paymentQr' => '00020101021230', 'paymentKHQRLink' => 'https://x', 'paymentTimeoutMillis' => $expiry]);
        $out = $this->svc()->createKhqr('o1', 450, 'USD');
        self::assertSame(['p1', '00020101021230', 'https://x', null], [$out->paymentId, $out->qr, $out->link, $out->image]);
        self::assertSame((string) $expiry, $out->expiresAt->format('Uv'));
        $call = $this->gateway->calls(CanadiaClient::PATHS['init'])[0];
        self::assertSame(['amount' => 4.5, 'ccy' => 'USD', 'externalId' => 'o1', 'paymentType' => 'KHQR'], array_diff_key($call['body'], ['timestamp' => 1, 'hash' => 1]));
        self::assertSame(CanadiaClient::hash(FakeGateway::API_KEY, ['4.5', 'o1', 'USD'], (int) $call['body']['timestamp']), $call['body']['hash']);
        self::assertStringStartsWith('Bearer ', (string) $call['auth']);
    }

    public function testSendsRielWithNoDecimalsAndTheOptionalFieldsWhenGiven(): void
    {
        $this->qrRoute();
        $this->svc()->createKhqr('o2', 20900, 'KHR', customerName: 'Dara', callbackUrl: 'https://shop.example/cb');
        $call = $this->gateway->calls(CanadiaClient::PATHS['init'])[0];
        self::assertSame(20900, $call['body']['amount']);
        self::assertStringContainsString('"amount":20900,', $call['raw']);
        self::assertSame('Dara', $call['body']['customerName']);
        self::assertStringContainsString('"callbackUrl":"https://shop.example/cb"', $call['raw']);
    }

    public function testRefusesAnAnswerWithNoQr(): void
    {
        $this->gateway->routes[CanadiaClient::PATHS['init']] = static fn (): array => FakeGateway::ok(['paymentId' => 'p1']);
        $e = $this->error(fn () => $this->svc()->createKhqr('o1', 100, 'USD'));
        self::assertInstanceOf(CanadiaRefusedException::class, $e);
        self::assertSame('NO_QR', $e->canadiaCode);
    }

    public function testDrawsTheImageFromTheStringWhenAskedForOne(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('ext-gd is not loaded');
        }
        $qr = Khqr::encode(['accountId' => 'shop@cadi', 'merchantName' => 'Lotus', 'amount' => 450, 'currency' => 'USD', 'createdAt' => 1, 'expiresAt' => 2]);
        $this->gateway->routes[CanadiaClient::PATHS['init']] = fn (): array => FakeGateway::ok(['paymentId' => 'p1', 'paymentQr' => $qr, 'paymentTimeoutMillis' => $this->nowMs + 1000]);
        $image = (string) $this->svc()->createKhqr('o1', 450, 'USD', format: 'image')->image;
        self::assertStringStartsWith('data:image/png;base64,', $image);
        self::assertSame($qr, (string) (new \chillerlan\QRCode\QRCode())->readFromBlob((string) base64_decode(substr($image, 22), true)));
        $e = $this->error(fn () => $this->svc()->createKhqr('o1', 450, 'USD', format: 'pdf'));
        self::assertInstanceOf(CanadiaInputException::class, $e);
        self::assertSame('format', $e->problem);
        $svg = (string) $this->svc()->createKhqr('o1', 450, 'USD', format: 'image', image: ['type' => 'svg', 'size' => 200])->image;
        self::assertStringStartsWith('data:image/svg+xml;base64,', $svg);
    }

    public function testReadsTheRefundAmountOnlyWhenItIsANumber(): void
    {
        $this->gateway->routes[CanadiaClient::PATHS['refund']] = static fn (): array => FakeGateway::ok(['refundTrxnRef' => 'FT9', 'refundAmount' => '9.90', 'refundCcy' => 'USD']);
        self::assertSame(990, $this->svc()->refund('FT1', 'x')->amount);
        $this->gateway->routes[CanadiaClient::PATHS['refund']] = static fn (): array => FakeGateway::ok(['refundTrxnRef' => 'FT9']);
        $out = $this->svc()->refund('FT1', 'x', 990, 'USD');
        self::assertNull($out->amount);
        self::assertSame('USD', $out->currency);
    }

    public function testRefusesAQrWhoseExpiryIsNotANumber(): void
    {
        $this->gateway->routes[CanadiaClient::PATHS['init']] = static fn (): array => FakeGateway::ok(['paymentId' => 'p1', 'paymentQr' => '000201', 'paymentTimeoutMillis' => 'soon']);
        $e = $this->error(fn () => $this->svc()->createKhqr('o1', 100, 'USD'));
        self::assertInstanceOf(CanadiaRefusedException::class, $e);
        self::assertSame(['unknown', 'NO_QR'], [$e->reason, $e->canadiaCode]);
    }

    public function testTalksToTheAddressGiven(): void
    {
        $gateway = new FakeGateway('https://canadia.test/gw');
        $gateway->routes[CanadiaClient::PATHS['init']] = fn (): array => FakeGateway::ok(['paymentId' => 'p1', 'paymentQr' => '000201', 'paymentTimeoutMillis' => $this->nowMs]);
        $client = new CanadiaClient(['username' => FakeGateway::USERNAME, 'password' => FakeGateway::PASSWORD, 'apiKey' => FakeGateway::API_KEY, 'baseUrl' => 'https://canadia.test/gw/'], $gateway);
        self::assertSame('https://canadia.test/gw', $client->baseUrl());
        self::assertSame('000201', $client->createKhqr('o1', 100, 'USD')->qr);
        self::assertSame(CanadiaClient::URL, (new CanadiaClient(['username' => 'u', 'password' => 'p', 'apiKey' => 'k'], $gateway))->baseUrl());
    }

    // --- credentials ---

    public function testNeverPrintsTheCredentials(): void
    {
        $config = new CanadiaConfig(FakeGateway::USERNAME, FakeGateway::PASSWORD, FakeGateway::API_KEY);
        $text = print_r($config, true) . var_export($config->__debugInfo(), true);
        self::assertStringNotContainsString(FakeGateway::PASSWORD, $text);
        self::assertStringNotContainsString(FakeGateway::API_KEY, $text);
    }

    private function error(\Closure $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }
        self::fail('Nothing was thrown');
    }
}
