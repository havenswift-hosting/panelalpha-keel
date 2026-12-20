<?php

declare(strict_types=1);

namespace Keel\Extensions\panelalpha;

use App\Domain\Provisioning\Server;
use Illuminate\Support\Facades\Http;

final class PanelAlphaApi
{
    public const DEFAULT_PORT = 8443;

    public const CREATE_TIMEOUT = 180;

    private const PER_PAGE = 100;

    private const MAX_PAGES = 100;

    public function __construct(private readonly Server $server)
    {
    }

    /** Sends one request to the admin API; the body comes back decoded, or null when it is not JSON. */
    public function send(string $method, string $path, ?array $body = null, int $timeout = 60): array
    {
        $port    = $this->server->port ?? self::DEFAULT_PORT;
        $address = ($this->server->secure ? 'https://' : 'http://') . $this->server->urlHost() . ':' . $port . '/api/admin/' . ltrim($path, '/');

        $response = Http::withToken($this->server->requireToken())
            ->withOptions($this->server->requestOptions($port) + ['allow_redirects' => false])
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout($timeout)
            ->send($method, $address, $body === null ? [] : ['json' => $body]);

        return ['status' => $response->status(), 'body' => json_decode($response->body(), true)];
    }

    public function get(string $path): array
    {
        return $this->send('GET', $path);
    }

    /** Every item of a paged list, or null when a page cannot be read. */
    public function all(string $path): ?array
    {
        $items = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $answer = $this->get($path . (str_contains($path, '?') ? '&' : '?') . 'per_page=' . self::PER_PAGE . '&page=' . $page);

            if (! self::ok($answer) || ! is_array($answer['body'])) {
                return null;
            }

            $data  = is_array($answer['body']['data'] ?? null) ? array_values($answer['body']['data']) : [];
            $items = array_merge($items, $data);
            $last  = $answer['body']['meta']['last_page'] ?? null;

            if (is_numeric($last) ? $page >= (int) $last : count($data) < self::PER_PAGE) {
                break;
            }
        }

        return $items;
    }

    public static function ok(array $answer): bool
    {
        return $answer['status'] >= 200 && $answer['status'] < 300;
    }

    /** The "data" member of an answer, or null when there is none. */
    public static function data(array $answer): mixed
    {
        return is_array($answer['body']) ? ($answer['body']['data'] ?? null) : null;
    }

    public static function message(array $answer, string $otherwise): string
    {
        $body = $answer['body'];

        if (is_array($body) && is_string($body['message'] ?? null) && $body['message'] !== '') {
            return $otherwise . ': ' . $body['message'];
        }

        return $otherwise . ' (HTTP ' . $answer['status'] . ')';
    }
}
