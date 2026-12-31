<?php

declare(strict_types=1);

namespace Amyla\Insights;

use DateTimeImmutable;
use DateTimeZone;
use Dotenv\Dotenv;
use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Throwable;

final class Transport
{
    private const LIVE_TOKEN = 'AMYLA_INSIGHTS_LIVE_TOKEN';

    public function ready(): bool
    {
        return $this->destination() !== null;
    }

    /** @param  array<string, mixed>  $payload */
    public function send(array $payload, bool $archived = false): Delivery
    {
        return $this->attempt($payload, $archived)->result;
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $payload
     */
    public function attempt(array $payload, bool $archived = false): DeliveryAttempt
    {
        $destination = $this->destination(version: in_array($payload['schema_version'] ?? null, [1, 2, 3], true)
            ? $payload['schema_version'] : null);
        if ($destination === null) {
            return new DeliveryAttempt(Delivery::Unavailable);
        }

        try {
            if (! Contract::valid($payload, $archived)) {
                return new DeliveryAttempt(Delivery::Rejected);
            }

            // Empty dimensions and events must also be JSON objects.
            if ($payload['schema_version'] >= 2) {
                $payload['events'] = (object) $payload['events'];
            }
            if (($payload['measurement']['state'] ?? null) === 'complete') {
                foreach (['browser_versions', 'conversions'] as $key) {
                    $payload['measurement'][$key] = (object) $payload['measurement'][$key];
                }
            }
            if (isset($payload['measurement']['analysis'])) {
                $analysis = $payload['measurement']['analysis'];
                $segments = array_map(static fn (array $group) => self::mapObjects([
                    ...$group, 'conversions' => (object) $group['conversions'],
                ]), $analysis['segments']);
                $payload['measurement'] = [
                    ...$payload['measurement'], 'analysis' => self::mapObjects([...$analysis, 'segments' => (object) $segments]),
                ];
            }
            foreach (Contract::DIMENSIONS as $dimension) {
                $payload[$dimension] = (object) $payload[$dimension];
            }
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (strlen($body) > ($payload['schema_version'] >= 2 ? 2_097_152 : 16_384)) {
                return new DeliveryAttempt(Delivery::Rejected);
            }
        } catch (Throwable) {
            return new DeliveryAttempt(Delivery::Rejected);
        }

        try {
            $response = $this->post($destination, $body);
            $result = $this->outcome($response);

            return new DeliveryAttempt($result, $result === Delivery::Retry ? $this->retryAfter($response) : null);
        } catch (Throwable) {
            // The receiver may have committed. Keep exception text and credentials out of the outbox.
            return new DeliveryAttempt(Delivery::Retry);
        }
    }

    private function retryAfter(Response $response): ?int
    {
        $header = trim($response->header('Retry-After'));
        if (preg_match('/\A[0-9]+\z/', $header)) {
            return (int) $header;
        }

        // A strict IMF-fixdate round trip rejects relative dates, rollovers and duplicate headers.
        if (strlen($header) !== 29) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $header, new DateTimeZone('UTC'));

        return $date && $date->format(DATE_RFC7231) === $header
            ? max(0, $date->getTimestamp() - Date::now('UTC')->timestamp)
            : null;
    }

    private static function mapObjects(array $row): array
    {
        $objects = [];
        foreach (array_keys(AnalysisContract::MAPS) as $key) {
            $objects[$key] = (object) $row[$key];
        }

        return array_replace($row, $objects);
    }

    /** Explicit CLI diagnostic. Never claim or acknowledge a report, even when delivery is enabled. */
    public function check(string $site): Delivery
    {
        if (PHP_SAPI !== 'cli' || ! app()->runningInConsole() || request()->route() !== null
            || Contract::version() < 2 || ! in_array($site, Contract::sites(), true)) {
            return Delivery::Unavailable;
        }

        $destination = $this->destination(check: true);
        if ($destination === null) {
            return Delivery::Unavailable;
        }

        try {
            $response = $this->post($destination, json_encode(['site' => $site], JSON_THROW_ON_ERROR));
            if (! $this->isJsonOk($response)) {
                return $response->clientError() && ! in_array($response->status(), [408, 429], true)
                    ? Delivery::Rejected : Delivery::Retry;
            }

            $reply = $response->json();

            return is_array($reply) && count($reply) === 3 && ($reply['status'] ?? null) === 'connected'
                && ($reply['project'] ?? null) === Contract::project() && ($reply['site'] ?? null) === $site
                ? Delivery::Accepted : Delivery::Rejected;
        } catch (Throwable) {
            return Delivery::Retry;
        }
    }

    /** @param  array{url: string, token: string, live: bool}  $destination */
    private function post(array $destination, string $body): Response
    {
        $live = $destination['live'];
        $request = $live
            ? app(LiveHttp::class)->createPendingRequest()
            : Http::withoutGlobalConfiguration(static fn () => Http::createPendingRequest());

        return $request->acceptJson()
            ->withToken($destination['token'])
            ->withBody($body, 'application/json')
            ->withOptions(['proxy' => '', 'debug' => false, 'verify' => true])
            ->withoutRedirecting()
            // Allow Laravel Cloud to wake up.
            ->connectTimeout($live ? 5 : 1)
            ->timeout($live ? 30 : 3)
            ->post($destination['url']);
    }

    /** @return array{url: string, token: string, live: bool}|null */
    private function destination(bool $check = false, ?int $version = null): ?array
    {
        if (! Insights::storageAllowed() || Insights::hasObsoleteLiveSwitch()) {
            return null;
        }
        if (! $check && (! Insights::enabled() || config('insights.send_enabled') !== true)) {
            return null;
        }

        $path = '/api/v'.($check ? 2 : ($version ?? Contract::version())).'/apps/'.Contract::project().'/analytics/'.($check ? 'check' : 'daily');
        $origin = config('insights.origin');
        if (app()->isProduction()) {
            if (PHP_SAPI !== 'cli' || ! app()->runningInConsole()
                || ! is_string($origin) || $origin !== config('insights.live_origin')
                || ! str_starts_with($origin, 'https://') || ! Contract::domain(substr($origin, 8))) {
                return null;
            }

            $token = $this->liveToken();
            if (! is_string($token) || ! preg_match('/\Aweb_prd_[0-9a-f]{64}\z/', $token)) {
                return null;
            }

            return ['url' => $origin.$path, 'token' => $token, 'live' => true];
        }

        $token = config('insights.token');
        if (! is_string($origin) || ! preg_match('~\Ahttps?://127\.0\.0\.1(?::([1-9][0-9]{0,4}))?\z~', $origin, $parts)
            || (int) ($parts[1] ?? 0) > 65535
            || ! is_string($token) || ! preg_match('/\Aweb_[0-9a-f]{64}\z/', $token)) {
            return null;
        }

        return ['url' => $origin.$path, 'token' => $token, 'live' => false];
    }

    private function liveToken(): ?string
    {
        $token = getenv(self::LIVE_TOKEN, true);
        if ($token !== false) {
            return $token;
        }

        // Laravel Cloud PHP writes .env. With config:cache Artisan skips it.
        // Read only the CLI credential into a private, non-global repository.
        try {
            $repository = RepositoryBuilder::createWithNoAdapters()
                ->addAdapter(ArrayAdapter::class)
                ->allowList([self::LIVE_TOKEN])
                ->make();
            $values = Dotenv::create($repository, app()->environmentPath(), app()->environmentFile())->safeLoad();

            return $values[self::LIVE_TOKEN] ?? null;
        } catch (Throwable) {
            // A parser exception can contain arbitrary lines of the environment file.
            return null;
        }
    }

    private function isJsonOk(Response $response): bool
    {
        $mediaType = trim(explode(';', $response->header('Content-Type'), 2)[0]);

        return $response->ok() && strtolower($mediaType) === 'application/json';
    }

    private function outcome(Response $response): Delivery
    {
        if ($response->status() === 409) {
            return Delivery::Conflict;
        }

        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            return Delivery::Retry;
        }

        if (! $response->successful()) {
            return Delivery::Rejected;
        }

        // Only an explicit acknowledgement can mark a revision as delivered.
        if (! $this->isJsonOk($response)) {
            return Delivery::Retry;
        }

        return match ($response->json()) {
            ['status' => 'accepted'] => Delivery::Accepted,
            ['status' => 'duplicate'] => Delivery::Duplicate,
            default => Delivery::Retry,
        };
    }
}
