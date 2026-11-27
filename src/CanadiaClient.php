<?php

declare(strict_types=1);

namespace BasilBook\Canadia;

use BasilBook\Canadia\Exception\CanadiaConfigException;
use BasilBook\Canadia\Exception\CanadiaInputException;
use BasilBook\Canadia\Exception\CanadiaRefusedException;
use BasilBook\Canadia\Exception\CanadiaUnreachableException;
use BasilBook\Canadia\Internal\Json;
use BasilBook\Canadia\Internal\Transport;
use BasilBook\Khqr\Currency;
use BasilBook\Khqr\Khqr;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * One merchant login on Canadia Bank's KHQR gateway: a KHQR for an amount (`createKhqr`), where a
 * payment stands (`status`), and refunds (`refund`). A login's JWT is kept (`CanadiaTokenStore`)
 * until shortly before its `exp`, then fetched again; a body code `PG_UNAUTHORIZED` drops the
 * token and tries once more. Every refusal is a typed exception.
 *
 * Money is integer minor units plus a currency code; Canadia is sent major units (4.5).
 * The PHP twin of `CanadiaClient` in `@bill-and-go/canadia`: the same calls, the same requests.
 */
final class CanadiaClient
{
    /** Canadia Bank's payment gateway, production and sandbox. */
    public const URL = 'https://pay.canadiabank.com.kh/payment-gateway/v2';
    public const SANDBOX_URL = 'https://sandbox-pay.canadiabank.com.kh/sandbox';

    /** Paths as the developer portal lists them, joined onto the base URL. Unconfirmed against Canadia's spec: see the README. */
    public const PATHS = [
        'authenticate' => '/api/authenticate',
        'init' => '/tps/api/payment/init',
        'status' => '/tps/api/payment/status',
        'refund' => '/tps/api/payment/refund',
    ];

    /** Body codes (`status.errorCode`) to the reason they mean, from the portal's error table. */
    public const REFUSALS = [
        'PG_UNAUTHORIZED' => 'unauthorized',
        'PG_INVALID_REQUEST' => 'invalid_request',
        'PG_EXTERNAL_ID_EXIST' => 'duplicate',
        'PYM_NOT_FOUND' => 'not_found',
        'PG_GET_STATUS_FAILED' => 'expired',
        'PG_GENERATE_DEEPLINK_FAILED' => 'deeplink',
        'PG_MERCHANT_INACTIVE' => 'merchant_inactive',
        'PG_MERCHANT_NOT_EXIST' => 'merchant_unknown',
        'PG_MERCHANT_UNAUTHORIZED' => 'merchant_unauthorized',
        'PG_SYSTEM_UNDER_MAINTENANCE' => 'maintenance',
    ];

    /** Status strings (`data.status`). Anything else is read as pending: never settle on what is not understood. */
    private const STATUSES = [
        'PENDING' => CanadiaPayment::PENDING,
        'SUCCESS' => CanadiaPayment::PAID,
        'FAILED' => CanadiaPayment::FAILED,
        'CANCELLED' => CanadiaPayment::CANCELLED,
    ];

    /** The gateway's `status.code` for success. */
    private const OK = 0;
    /** Refresh a token this long before its `exp`, so a call never leaves with one about to die. */
    private const TOKEN_SLACK_MS = 60_000;
    /** A token with no `exp` lives this long here, until Canadia states a lifetime. */
    private const TOKEN_FALLBACK_MS = 5 * 60_000;

    /** What a QR's image may be asked with (`Khqr::image`); `as` is always a data URL here. */
    private const IMAGE_OPTIONS = ['type' => true, 'size' => true, 'margin' => true, 'errorCorrection' => true];

    private readonly CanadiaConfig $config;
    private readonly Transport $http;
    private readonly CanadiaTokenStore $tokens;

    /**
     * @param CanadiaConfig|array<string, mixed> $config   The merchant login (see `CanadiaConfig`).
     * @param ClientInterface|null               $http     A PSR-18 client; Guzzle when null.
     * @param RequestFactoryInterface|null       $requests PSR-17; Guzzle's when null.
     * @param StreamFactoryInterface|null        $streams  PSR-17; Guzzle's when null.
     *
     * @throws CanadiaConfigException When no HTTP client is given and Guzzle is not installed.
     */
    public function __construct(
        CanadiaConfig|array $config,
        ?ClientInterface $http = null,
        ?RequestFactoryInterface $requests = null,
        ?StreamFactoryInterface $streams = null,
    ) {
        $this->config = is_array($config) ? CanadiaConfig::fromArray($config) : $config;
        $this->http = Transport::make($http, $requests, $streams, $this->config->timeoutMs);
        $this->tokens = $this->config->tokens ?? new CanadiaMemoryTokenStore();
    }

    /** The base URL this client talks to. */
    public function baseUrl(): string
    {
        return rtrim($this->config->baseUrl ?? ($this->config->sandbox ? self::SANDBOX_URL : self::URL), '/');
    }

    /**
     * Makes a KHQR for one amount. The string is the one the screen draws.
     *
     * @param string               $externalId   Your reference for the payment: unique per merchant (Canadia refuses a second one as `duplicate`).
     * @param int                  $amount       Integer minor units: 450 is $4.50, 20900 is 20,900 riel.
     * @param string|null          $customerName Sent when given.
     * @param string|null          $callbackUrl  Where Canadia posts when the payment moves; sent when given.
     * @param 'string'|'image'     $format       'image' also gives `image`, drawn from the string (Canadia sends no picture).
     * @param array<string, mixed> $image        How to draw it: `type`, `size`, `margin`, `errorCorrection` (`Khqr::image`).
     *
     * @throws CanadiaInputException       `format`: nothing was sent.
     * @throws CanadiaRefusedException     Canadia refused (no QR in the answer is `unknown` / `NO_QR`).
     * @throws CanadiaUnreachableException Canadia did not answer.
     */
    public function createKhqr(
        string $externalId,
        int $amount,
        string $currency,
        ?string $customerName = null,
        ?string $callbackUrl = null,
        string $format = 'string',
        array $image = [],
    ): CanadiaKhqr {
        if ($format !== 'string' && $format !== 'image') {
            throw new CanadiaInputException('format', "A QR is asked as 'string' or 'image', not '{$format}'");
        }
        $major = $this->major($amount, $currency);
        $data = $this->send(self::PATHS['init'], fn (int $ts): array => $this->signed(
            $ts,
            [
                'amount' => $major,
                'ccy' => $currency,
                'externalId' => $externalId,
                'paymentType' => 'KHQR',
            ] + ($customerName !== null && $customerName !== '' ? ['customerName' => $customerName] : [])
              + ($callbackUrl !== null && $callbackUrl !== '' ? ['callbackUrl' => $callbackUrl] : []),
            [Currency::jsNumber($major), $externalId, $currency],
        ));
        $qr = isset($data['paymentQr']) && is_string($data['paymentQr']) ? $data['paymentQr'] : '';
        $expiresAt = Currency::number($data['paymentTimeoutMillis'] ?? null);
        if ($qr === '' || $expiresAt === null) {
            throw new CanadiaRefusedException('unknown', 'NO_QR');
        }
        return new CanadiaKhqr(
            paymentId: Json::string($data['paymentId'] ?? ''),
            qr: $qr,
            expiresAt: self::fromMs((int) $expiresAt),
            link: isset($data['paymentKHQRLink']) && is_string($data['paymentKHQRLink']) ? $data['paymentKHQRLink'] : null,
            image: $format === 'image' ? Khqr::image($qr, ...array_intersect_key($image, self::IMAGE_OPTIONS), as: 'dataUrl') : null,
        );
    }

    /**
     * Where one payment stands, by your `externalId`. An expired QR is `expired`, not an error.
     *
     * @throws CanadiaRefusedException     Canadia refused (but not for an expired QR).
     * @throws CanadiaUnreachableException Canadia did not answer.
     */
    public function status(string $externalId): CanadiaPayment
    {
        try {
            $data = $this->send(self::PATHS['status'], fn (int $ts): array => $this->signed($ts, ['type' => 'EXTERNAL_ID', 'externalId' => $externalId], [$externalId]));
        } catch (CanadiaRefusedException $e) {
            if ($e->reason === 'expired') {
                return new CanadiaPayment(CanadiaPayment::EXPIRED, null, null, null);
            }
            throw $e;
        }
        $raw = array_key_exists('status', $data) ? Json::string($data['status']) : 'undefined';
        $status = self::STATUSES[$raw] ?? null;
        if ($status === null) {
            $this->log('warn', "Canadia status {$raw} is not known: read as pending");
        }
        $amount = $data['amount'] ?? null;
        $ccy = $data['ccy'] ?? null;
        $hasAmount = (is_int($amount) || is_float($amount)) && is_string($ccy);
        return new CanadiaPayment(
            status: $status ?? CanadiaPayment::PENDING,
            refNumber: isset($data['refNumber']) && is_string($data['refNumber']) ? $data['refNumber'] : null,
            amount: $hasAmount ? $this->minor($amount, $ccy) : null,
            currency: $hasAmount ? $ccy : null,
        );
    }

    /**
     * Gives money back on a payment, by Canadia's `refNumber`. Without `$amount` it refunds the
     * whole payment; with it (minor units, and its currency), a partial refund. Several partial
     * refunds may add up to the payment, never more.
     *
     * @param int|null    $amount   Minor units, above zero; null for the whole payment.
     * @param string|null $currency Needed with `$amount`.
     *
     * @throws CanadiaInputException       `amount`: a partial refund with no currency or no amount above zero. Nothing was sent.
     * @throws CanadiaRefusedException     Canadia refused.
     * @throws CanadiaUnreachableException Canadia did not answer.
     */
    public function refund(string $refNumber, string $reason, ?int $amount = null, ?string $currency = null): CanadiaRefund
    {
        $partial = $amount !== null;
        if ($partial && ($currency === null || $currency === '' || $amount <= 0)) {
            throw new CanadiaInputException('amount', 'A partial refund needs a whole amount above zero and its currency.');
        }
        $major = $partial ? $this->major($amount, (string) $currency) : null;
        $data = $this->send(self::PATHS['refund'], fn (int $ts): array => $partial
            ? $this->signed(
                $ts,
                ['refNumber' => $refNumber, 'amount' => $major, 'ccy' => $currency, 'reason' => $reason],
                [$reason, $refNumber, Currency::jsNumber($major), (string) $currency],
            )
            : $this->signed($ts, ['refNumber' => $refNumber, 'reason' => $reason], [$reason, $refNumber]));
        $ccy = Json::string($data['refundCcy'] ?? $currency ?? '');
        $given = Currency::number($data['refundAmount'] ?? null);
        return new CanadiaRefund(
            refundRef: Json::string($data['refundTrxnRef'] ?? ''),
            amount: $given === null ? null : $this->minor($given, $ccy),
            currency: $ccy,
            at: Json::string($data['refundTrxnDate'] ?? ''),
        );
    }

    // --- The package functions (`canadiaHash`, `jwtExpiresAt`), the package word dropped. ---

    /**
     * The `hash` every request carries: the values run together, then the timestamp in ms, then
     * the API key, SHA-256, hex. Read from Canadia's public samples, not from its spec (see the README).
     *
     * @param list<string> $values In the order the portal lists them for the call.
     */
    public static function hash(string $apiKey, array $values, int $timestampMs): string
    {
        return hash('sha256', implode('', $values) . $timestampMs . $apiKey);
    }

    /** The `exp` of a JWT in epoch milliseconds, or null when it has none. Read only; the gateway checks it. */
    public static function jwtExpiresAt(string $token): ?int
    {
        $parts = explode('.', $token);
        if (!isset($parts[1]) || $parts[1] === '') {
            return null;
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        try {
            $claims = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        $exp = is_array($claims) ? ($claims['exp'] ?? null) : null;
        return is_int($exp) || is_float($exp) ? (int) round($exp * 1000) : null;
    }

    // --- The rest is private. ---

    /**
     * A body with its `timestamp` and `hash`; the hash covers `$hashed` in order, as the portal lists them.
     *
     * @param array<string, mixed> $fields
     * @param list<string>         $hashed
     *
     * @return array<string, mixed>
     */
    private function signed(int $timestampMs, array $fields, array $hashed): array
    {
        return $fields + ['timestamp' => (string) $timestampMs, 'hash' => self::hash($this->config->apiKey, $hashed, $timestampMs)];
    }

    /**
     * One signed call with the login's token. A `PG_UNAUTHORIZED` gets one fresh token and one more try.
     *
     * @param \Closure(int): array<string, mixed> $build
     *
     * @return array<string, mixed>
     */
    private function send(string $path, \Closure $build): array
    {
        $answer = $this->post($path, $build($this->nowMs()), $this->token());
        if ($answer['errorCode'] === 'PG_UNAUTHORIZED') {
            $this->tokens->delete($this->key());
            $answer = $this->post($path, $build($this->nowMs()), $this->token());
        }
        if ($answer['code'] != self::OK) {
            $this->log('warn', "Canadia {$path} refused: " . ($answer['errorCode'] ?? 'no code'));
            throw self::refused($answer['errorCode']);
        }
        return $answer['data'];
    }

    /** The login's token: the kept one while it lasts, else one sign-in. */
    private function token(): string
    {
        $kept = $this->tokens->get($this->key());
        if ($kept !== null && $this->nowMs() < $kept['expiresAt']) {
            return $kept['token'];
        }
        $ts = $this->nowMs();
        $answer = $this->post(
            self::PATHS['authenticate'],
            $this->signed($ts, ['username' => $this->config->username, 'password' => $this->config->password], [$this->config->username, $this->config->password]),
        );
        if ($answer['code'] != self::OK) {
            $this->log('warn', 'Canadia sign-in refused: ' . ($answer['errorCode'] ?? 'no code'));
            throw self::refused($answer['errorCode']);
        }
        $token = isset($answer['data']['token']) && is_string($answer['data']['token']) ? $answer['data']['token'] : '';
        if ($token === '') {
            throw new CanadiaRefusedException('unknown', 'NO_TOKEN');
        }
        $exp = self::jwtExpiresAt($token);
        $this->tokens->set($this->key(), $token, $exp !== null ? $exp - self::TOKEN_SLACK_MS : $this->nowMs() + self::TOKEN_FALLBACK_MS);
        return $token;
    }

    /**
     * One POST. The body's status is read whatever the HTTP status: Canadia answers refusals as 200 or 401.
     *
     * @param array<string, mixed> $body
     *
     * @return array{code: int|float, errorCode: string|null, data: array<string, mixed>}
     */
    private function post(string $path, array $body, ?string $token = null): array
    {
        $res = $this->http->postJson($this->baseUrl() . $path, $body, $token !== null ? ['authorization' => "Bearer {$token}"] : []);
        if ($res === null) {
            $this->log('warn', "Canadia {$path} did not answer: " . ($this->http->lastError ?? 'no answer'));
            throw new CanadiaUnreachableException();
        }
        $json = $res['json'];
        $code = is_array($json) && is_array($json['status'] ?? null) ? ($json['status']['code'] ?? null) : null;
        if (!is_int($code) && !is_float($code)) {
            $this->log('warn', "Canadia {$path} answered {$res['status']} with no status");
            throw new CanadiaUnreachableException($res['status']);
        }
        $errorCode = $json['status']['errorCode'] ?? null;
        return [
            'code' => $code,
            'errorCode' => is_string($errorCode) ? $errorCode : null,
            'data' => isset($json['data']) && is_array($json['data']) ? $json['data'] : [],
        ];
    }

    private static function refused(?string $errorCode): CanadiaRefusedException
    {
        $reason = ($errorCode !== null ? (self::REFUSALS[$errorCode] ?? null) : null) ?? 'unknown';
        return new CanadiaRefusedException($reason, $errorCode ?? 'NONE');
    }

    private function key(): string
    {
        return $this->baseUrl() . '|' . $this->config->username;
    }

    /** Minor units to the decimal Canadia takes: 450 cents is 4.5, 20900 riel is 20900. */
    private function major(int $minor, string $currency): int|float
    {
        return Currency::toMajor($minor, $this->decimals($currency));
    }

    /** Canadia's decimal back to minor units. */
    private function minor(int|float $amount, string $currency): int
    {
        return Currency::toMinor($amount, $this->decimals($currency));
    }

    private function decimals(string $currency): int
    {
        return $this->config->decimals !== null ? (int) ($this->config->decimals)($currency) : Currency::decimals($currency);
    }

    private function nowMs(): int
    {
        $now = $this->config->now !== null ? ($this->config->now)() : new \DateTimeImmutable('now');
        return (int) $now->format('Uv');
    }

    private static function fromMs(int $ms): \DateTimeImmutable
    {
        $at = \DateTimeImmutable::createFromFormat('U.v', sprintf('%d.%03d', intdiv($ms, 1000), abs($ms % 1000)), new \DateTimeZone('UTC'));
        return $at === false ? new \DateTimeImmutable('@0') : $at;
    }

    private function log(string $level, string $message): void
    {
        if ($this->config->log !== null) {
            ($this->config->log)($level, $message);
        }
    }
}
