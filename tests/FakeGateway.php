<?php

declare(strict_types=1);

namespace BasilBook\Canadia\Tests;

use BasilBook\Canadia\CanadiaClient;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A fake Canadia gateway as a PSR-18 client. It checks each request's hash and token the way the
 * portal describes, as the TypeScript spec's local server does. Never Canadia.
 */
final class FakeGateway implements ClientInterface
{
    public const API_KEY = 'fake-api-key-for-spec-only';
    public const USERNAME = 'shop-login-spec';
    public const PASSWORD = 'fake-password-spec';

    /** @var array<string, \Closure(array<string, mixed>): array{0: int, 1: mixed}> */
    public array $routes = [];
    /** @var list<array{path: string, body: array<string, mixed>, raw: string, auth: string|null}> */
    public array $seen = [];
    public ?int $tokenLife = 3600;
    public int $issued = 0;
    /** The token the gateway accepts now: the last one it issued. */
    public string $currentToken = '';
    public bool $offline = false;
    /** @var \Closure(): int Seconds since the epoch, for the `exp` of issued tokens. */
    public \Closure $now;

    public function __construct(private readonly string $base = 'https://sandbox-pay.canadiabank.com.kh/sandbox')
    {
        $this->now = static fn (): int => time();
    }

    /** @return array{0: int, 1: mixed} */
    public static function ok(array $data): array
    {
        return [200, ['status' => ['code' => 0, 'errorCode' => null, 'message' => 'Success'], 'data' => $data]];
    }

    /** @return array{0: int, 1: mixed} */
    public static function refuse(string $errorCode, int $status = 200): array
    {
        return [$status, ['status' => ['code' => 1, 'errorCode' => $errorCode, 'message' => $errorCode]]];
    }

    public function jwt(?int $seconds): string
    {
        $b64 = static fn (array $o): string => rtrim(strtr(base64_encode((string) json_encode($o ?: new \stdClass())), '+/', '-_'), '=');
        $claims = $seconds === null ? [] : ['exp' => ($this->now)() + $seconds];
        return $b64(['alg' => 'HS512']) . '.' . $b64($claims) . '.sig';
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if ($this->offline) {
            throw new class ('offline', $request) extends \RuntimeException implements NetworkExceptionInterface {
                public function __construct(string $m, private readonly RequestInterface $r)
                {
                    parent::__construct($m);
                }

                public function getRequest(): RequestInterface
                {
                    return $this->r;
                }
            };
        }
        $raw = (string) $request->getBody();
        $body = (array) json_decode($raw ?: '{}', true);
        $url = (string) $request->getUri();
        $path = str_starts_with($url, $this->base) ? substr($url, strlen($this->base)) : $url;
        $auth = $request->getHeaderLine('authorization') ?: null;
        $this->seen[] = ['path' => $path, 'body' => $body, 'raw' => $raw, 'auth' => $auth];

        if ($path === CanadiaClient::PATHS['authenticate']) {
            $expected = CanadiaClient::hash(self::API_KEY, [(string) $body['username'], (string) $body['password']], (int) $body['timestamp']);
            if ($body['username'] !== self::USERNAME || $body['password'] !== self::PASSWORD || $body['hash'] !== $expected) {
                return self::respond(self::refuse('PG_UNAUTHORIZED'));
            }
            $this->issued++;
            $this->currentToken = $this->jwt($this->tokenLife);
            return self::respond(self::ok(['token' => $this->currentToken]));
        }
        // Every other call: a valid bearer token is needed.
        if ($auth !== "Bearer {$this->currentToken}") {
            return self::respond(self::refuse('PG_UNAUTHORIZED', 401));
        }
        $handler = $this->routes[$path] ?? null;
        return self::respond($handler !== null ? $handler($body) : self::refuse('PG_INVALID_REQUEST'));
    }

    /** @return list<array{path: string, body: array<string, mixed>, raw: string, auth: string|null}> */
    public function calls(string $path): array
    {
        return array_values(array_filter($this->seen, static fn (array $c): bool => $c['path'] === $path));
    }

    /** @param array{0: int, 1: mixed} $answer */
    private static function respond(array $answer): ResponseInterface
    {
        [$status, $json] = $answer;
        return new Response($status, ['content-type' => 'application/json'], is_string($json) ? $json : (string) json_encode($json));
    }
}
