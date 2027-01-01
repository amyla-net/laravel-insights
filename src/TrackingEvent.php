<?php

declare(strict_types=1);

namespace Amyla\Insights;

use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * @internal The same allowlist applies before storage and before delivery.
 *
 * @phpstan-type Action array{id: string, at: string, type: 'event', visitor: string|null, name: string}
 * @phpstan-type Payment array{
 *     id: string, at: string, type: 'payment', visitor: string|null,
 *     name: string, amount_minor: int, currency: string
 * }
 * @phpstan-type Pageview array{
 *     id: string, at: string, type: 'pageview', visitor: string|null,
 *     automated: bool, page: string, referrer: string, country: string,
 *     browser: string, major: int|null, device: string, campaign?: array<string, string>
 * }
 * @phpstan-type Event Action|Payment|Pageview
 */
final class TrackingEvent
{
    public const TAGS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    /** @return Action */
    public static function action(string $name, DateTimeImmutable $at, ?string $visitor = null): array
    {
        return self::base('event', $at, $visitor) + ['name' => $name];
    }

    /**
     * @template T of string
     *
     * @param  T  $type
     * @return array{id: string, at: string, type: T, visitor: string|null}
     */
    public static function base(string $type, DateTimeImmutable $at, ?string $visitor): array
    {
        return [
            'id' => (string) Str::uuid(),
            'at' => $at->format('Y-m-d\TH:i:s.u\Z'),
            'type' => $type,
            'visitor' => $visitor,
        ];
    }

    public static function tag(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}\z/', $value) === 1;
    }

    public static function payment(string $name, mixed $amountMinor, string $currency): bool
    {
        return in_array($name, ['order.paid', 'order.refunded'], true) && $currency === 'EUR'
            && is_int($amountMinor) && $amountMinor >= 1 && $amountMinor <= 1_000_000_000_000;
    }

    /**
     * @param  array<string, mixed>  $event
     *
     * @phpstan-assert-if-true =Event $event
     */
    public static function valid(array $event): bool
    {
        if (! is_string($event['id'] ?? null) || ! Str::isUuid($event['id'], 4)
            || ! is_string($event['at'] ?? null) || ! preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $event['at'])
            || ! array_key_exists('visitor', $event)
            || ($event['visitor'] !== null && (! is_string($event['visitor']) || ! preg_match('/\A[0-9a-f]{64}\z/', $event['visitor'])))) {
            return false;
        }
        if (($event['type'] ?? null) === 'payment') {
            return count($event) === 7 && is_string($event['name'] ?? null) && is_string($event['currency'] ?? null)
                && self::payment($event['name'], $event['amount_minor'] ?? null, $event['currency']);
        }
        if (($event['type'] ?? null) === 'event') {
            return count($event) === 5 && is_string($event['name'] ?? null) && Contract::event($event['name']);
        }

        if (($event['type'] ?? null) !== 'pageview' || count($event) !== 11 + (int) array_key_exists('campaign', $event)
            || ! is_bool($event['automated'] ?? null)
            || ! is_string($event['page'] ?? null) || ! Contract::page($event['page'])
            || ! is_string($event['referrer'] ?? null)
            || (! in_array($event['referrer'], ['direct', 'other'], true) && ! Contract::domain($event['referrer']))
            || ! is_string($event['country'] ?? null) || ! Contract::country($event['country'])
            || ! in_array($event['device'] ?? null, ['desktop', 'mobile', 'tablet', 'other'], true)
            || ! in_array($event['browser'] ?? null, ['chrome', 'firefox', 'safari', 'edge', 'other'], true)
            || ! array_key_exists('major', $event)
            || ($event['major'] !== null && (! is_int($event['major']) || $event['major'] < 1 || $event['major'] > 999))) {
            return false;
        }
        if (array_key_exists('campaign', $event)) {
            if (! is_array($event['campaign']) || $event['campaign'] === []) {
                return false;
            }
            foreach ($event['campaign'] as $name => $value) {
                if (! in_array($name, self::TAGS, true) || ! self::tag($value)) {
                    return false;
                }
            }
        }

        return true;
    }
}
