<?php

declare(strict_types=1);

namespace BasilBook\Canadia\Tests;

use BasilBook\Canadia\CanadiaClient;
use BasilBook\Canadia\Exception\CanadiaException;
use PHPUnit\Framework\TestCase;

/**
 * What the TypeScript `@bill-and-go/canadia` sent, returned and threw for the same calls and the same
 * answers from Canadia's gateway (tests/fixtures/ts-vectors.json, written by packages/php-vectors.mjs
 * from the built package): the sign-in, the kept token, every hash and every reading. PHP must do
 * exactly the same: a failure here is a difference between the two.
 */
final class TsVectorsTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $vectors = null;

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        return self::$vectors ??= json_decode((string) file_get_contents(__DIR__ . '/fixtures/ts-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed>              $extra
     * @param list<array{0: string, 1: string}> $logs
     */
    private static function client(VectorHttp $http, array $extra, ?array &$logs): CanadiaClient
    {
        $v = self::vectors();
        $logs = [];
        $now = new \DateTimeImmutable($v['now']);
        return new CanadiaClient(array_replace($v['config'], $extra, [
            'now' => static fn (): \DateTimeImmutable => $now,
            'log' => static function (string $level, string $message) use (&$logs): void {
                $logs[] = [$level, $message];
            },
        ]), $http);
    }

    /** @param list<mixed> $args */
    private static function call(CanadiaClient $client, string $call, array $args): mixed
    {
        $a = $args[0];
        return match ($call) {
            'createKhqr' => $client->createKhqr(
                externalId: $a['externalId'],
                amount: $a['amount'],
                currency: $a['currency'],
                customerName: $a['customerName'] ?? null,
                callbackUrl: $a['callbackUrl'] ?? null,
                format: $a['format'] ?? 'string',
                image: $a['image'] ?? [],
            ),
            'status' => $client->status($a),
            'refund' => $client->refund(refNumber: $a['refNumber'], reason: $a['reason'], amount: $a['amount'] ?? null, currency: $a['currency'] ?? null),
        };
    }

    /** A result as plain values, as the vectors write it (dates as epoch ms; image left out). */
    private static function plain(object $result): array
    {
        $out = [];
        foreach (get_object_vars($result) as $name => $value) {
            if ($name === 'image' && $value === null) {
                continue;
            }
            $out[$name] = $value instanceof \DateTimeInterface ? (int) $value->format('Uv') : $value;
        }
        return $out;
    }

    public function testCallsCanadiaAsTheTypeScriptDoes(): void
    {
        foreach (self::vectors()['cases'] as $case) {
            $http = new VectorHttp($case['answers']);
            $client = self::client($http, $case['config'], $logs);
            try {
                $result = self::call($client, $case['call'], $case['args']);
            } catch (CanadiaException $e) {
                self::assertArrayHasKey('error', $case, "{$case['name']}: PHP threw " . $e::class . ': ' . $e->getMessage());
                self::assertSame($case['error'], preg_replace('/^.*\\\\|Exception$/', '', $e::class), $case['name']);
                self::assertSame($case['message'], $e->getMessage(), $case['name']);
                foreach (['problem', 'reason', 'canadiaCode', 'status'] as $key) {
                    if (array_key_exists($key, $case)) {
                        self::assertSame($case[$key], $e->{$key}, "{$case['name']} {$key}");
                    }
                }
                self::assertSame($case['requests'], $http->requests, $case['name']);
                self::assertSame($case['logs'], $logs, $case['name']);
                continue;
            }
            self::assertArrayNotHasKey('error', $case, "{$case['name']}: TypeScript threw " . ($case['message'] ?? ''));
            $want = $case['result'] + ['link' => null];
            $got = self::plain($result);
            if ($case['call'] !== 'createKhqr') {
                unset($want['link']);
            }
            ksort($want);
            ksort($got);
            self::assertSame($want, $got, $case['name']);
            self::assertSame($case['requests'], $http->requests, $case['name']);
            self::assertSame($case['logs'], $logs, $case['name']);
        }
    }

    public function testKeepsTheTokenBetweenCalls(): void
    {
        $kept = self::vectors()['keptToken'];
        $http = new VectorHttp($kept['answers']);
        $client = self::client($http, [], $logs);
        $client->createKhqr(externalId: 'o1', amount: 100, currency: 'USD');
        $status = $client->status('o1');
        $want = $kept['result'];
        $got = self::plain($status);
        ksort($want);
        ksort($got);
        self::assertSame($want, $got);
        self::assertSame($kept['requests'], $http->requests);
    }

    public function testSignsAndReadsTokensAsTheTypeScriptDoes(): void
    {
        $v = self::vectors();
        foreach ($v['canadiaHash'] as $case) {
            self::assertSame($case['hash'], CanadiaClient::hash($case['apiKey'], $case['values'], $case['timestampMs']));
        }
        foreach ($v['jwtExpiresAt'] as $case) {
            self::assertSame($case['ms'], CanadiaClient::jwtExpiresAt($case['token']), $case['token']);
        }
        $c = $v['constants'];
        self::assertSame($c['CANADIA_URL'], CanadiaClient::URL);
        self::assertSame($c['CANADIA_SANDBOX_URL'], CanadiaClient::SANDBOX_URL);
        self::assertSame($c['CANADIA_PATHS'], CanadiaClient::PATHS);
        self::assertSame($c['CANADIA_REFUSALS'], CanadiaClient::REFUSALS);
    }
}
