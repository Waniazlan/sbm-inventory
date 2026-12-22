<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** The other branches' Inventory apps, as stock transfers see them. A branch is identified by its host. */
class TransferPeers
{
    public static function ownHost(): string
    {
        return PortalBranchNames::host(config('app.url')) ?? '';
    }

    /** @return array<string, array{host: string, name: string, url: string}> by host */
    public function all(): array
    {
        $token = config('sbm.peer_token');
        if (! config('sbm.peers') || ! is_string($token) || strlen($token) < 32) {
            return [];
        }
        $names = app(PortalBranchNames::class)->byHost();
        $peers = [];
        foreach (config('sbm.peers') as $peer) {
            $host = PortalBranchNames::host($peer['url']);
            if ($host !== null && $host !== self::ownHost()) {
                $peers[$host] = ['host' => $host, 'name' => mb_substr($names[$host] ?? $peer['name'], 0, 150), 'url' => $peer['url']];
            }
        }

        return $peers;
    }

    /** @return array{host: string, name: string, url: string} */
    public function find(string $host): array
    {
        return $this->all()[$host] ?? abort(422, 'This branch is not set up for stock transfers.');
    }

    /**
     * Transfers each branch has sent here that are still open.
     *
     * @return array<string, array|null> by host; null when the branch could not be reached
     */
    public function pending(): array
    {
        $peers = $this->all();
        if (! $peers) {
            return [];
        }
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (array $peer) => $pool->as($peer['host'])->acceptJson()->withToken(config('sbm.peer_token'))->connectTimeout(3)->timeout(8)
                ->post($peer['url'].'/api/v1/peer/transfers', ['branch' => self::ownHost()]),
            array_values($peers),
        ));

        return array_map(function (array $peer) use ($responses) {
            $response = $responses[$peer['host']] ?? null;
            $rows = $response instanceof Response && $response->successful() ? $response->json('data') : null;
            if (! is_array($rows)) {
                Log::warning('Incoming transfers unavailable', ['branch' => $peer['name'], 'result' => $response instanceof Response ? $response->status() : get_debug_type($response)]);

                return null;
            }

            return $rows;
        }, $peers);
    }

    /** Asks the sending branch to do something; its refusal reaches the user, and no reply is a retryable 503. */
    public function ask(array $peer, string $path, array $body = []): Response
    {
        try {
            $response = Http::acceptJson()->withToken(config('sbm.peer_token'))->connectTimeout(3)->timeout(10)
                ->post($peer['url'].'/api/v1/peer/transfers'.$path, ['branch' => self::ownHost()] + $body);
        } catch (ConnectionException) {
            $response = null;
        }
        if ($response?->successful()) {
            return $response;
        }
        if ($response?->status() === 409) {
            abort(409, (string) ($response->json('message') ?: 'The sending branch refused this change.'));
        }
        Log::warning('Stock transfer request failed', ['branch' => $peer['name'], 'path' => $path, 'status' => $response?->status()]);
        abort(503, 'Could not confirm with '.$peer['name'].'. Nothing was changed in this branch. Try again shortly.');
    }
}
