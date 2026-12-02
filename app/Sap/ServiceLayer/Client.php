<?php

namespace App\Sap\ServiceLayer;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SAP Service Layer client (docs/SPEC.md section 2). Only the queue worker uses it.
 *
 * Keeps a pool of logged-in sessions (SAP_SL_POOL_SIZE, default 4), reuses each
 * session's B1SESSION and ROUTEID cookies, and logs in again once on a 401.
 * Never logs in per request.
 */
class Client
{
    private const SLOT_LOCK_SECONDS = 120;

    private const WAIT_FOR_SLOT_SECONDS = 15;

    /**
     * @param  array<string, mixed>|null  $body
     *
     * @throws SapUnreachable
     */
    public function send(string $method, string $path, ?array $body = null): SlResponse
    {
        [$slot, $lock] = $this->acquireSlot();

        try {
            $cookie = Cache::get($this->cookieKey($slot)) ?? $this->login($slot);
            $response = $this->request($method, $path, $body, $cookie);

            if ($response->status() === 401) {
                $response = $this->request($method, $path, $body, $this->login($slot));
            }

            return new SlResponse($response->status(), $response->json() ?? [], $response->header('Location') ?: null);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{0: int, 1: Lock}
     */
    private function acquireSlot(): array
    {
        $size = max(1, (int) config('services.sap_sl.pool_size'));
        $deadline = microtime(true) + self::WAIT_FOR_SLOT_SECONDS;

        do {
            for ($slot = 0; $slot < $size; $slot++) {
                $lock = Cache::lock("sap.sl.slot.{$slot}", self::SLOT_LOCK_SECONDS);
                if ($lock->get()) {
                    return [$slot, $lock];
                }
            }
            usleep(200_000);
        } while (microtime(true) < $deadline);

        throw new SapUnreachable('Every SAP session is busy. The posting will be retried.');
    }

    /**
     * @throws SapUnreachable
     */
    private function login(int $slot): string
    {
        try {
            $response = $this->http()->post($this->url('Login'), [
                'CompanyDB' => config('services.sap_sl.company'),
                'UserName' => config('services.sap_sl.username'),
                'Password' => config('services.sap_sl.password'),
            ]);
        } catch (ConnectionException $e) {
            throw new SapUnreachable('Cannot reach SAP: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful()) {
            $message = (new SlResponse($response->status(), $response->json() ?? []))->errorMessage();
            Log::error('SAP Service Layer login failed', ['status' => $response->status(), 'message' => $message]);

            throw new SapUnreachable('SAP login failed: '.$message);
        }

        $cookies = [];
        foreach (['B1SESSION', 'ROUTEID'] as $name) {
            $value = $response->cookies()->getCookieByName($name)?->getValue();
            if ($value !== null) {
                $cookies[] = "{$name}={$value}";
            }
        }

        if ($cookies === []) {
            throw new SapUnreachable('SAP login returned no session cookie.');
        }

        $cookie = implode('; ', $cookies);
        // SAP ends idle sessions after 30 minutes by default; drop ours a little earlier.
        Cache::put($this->cookieKey($slot), $cookie, now()->addMinutes(25));

        return $cookie;
    }

    /**
     * @param  array<string, mixed>|null  $body
     *
     * @throws SapUnreachable
     */
    private function request(string $method, string $path, ?array $body, string $cookie): Response
    {
        try {
            return $this->http()
                ->withHeaders(['Cookie' => $cookie])
                ->send($method, $this->url($path), $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException $e) {
            throw new SapUnreachable('Cannot reach SAP: '.$e->getMessage(), previous: $e);
        }
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout((int) config('services.sap_sl.timeout'))
            ->withOptions(['verify' => config('services.sap_sl.verify')]);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.sap_sl.url'), '/').'/'.ltrim($path, '/');
    }

    private function cookieKey(int $slot): string
    {
        return "sap.sl.session.{$slot}";
    }
}
