<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Support\Facades\Date;

final class Contract
{
    public const DIMENSIONS = ['pages', 'referrers', 'countries', 'devices', 'browsers'];

    public static function project(): ?string
    {
        $id = config('insights.project');

        return is_string($id) && strlen($id) <= 64 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $id)
            ? $id : null;
    }

    public static function domain(string $host): bool
    {
        return strlen($host) <= 253 && preg_match('/\A[a-z0-9.-]+\.[a-z]{2,63}\z/', $host) === 1
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /** @return list<string> */
    private static function vocabulary(string $key, callable $accept): array
    {
        $values = config('insights.'.$key);

        if (! is_array($values) || ! array_is_list($values)) {
            return [];
        }

        return array_values(array_filter($values, static fn ($value) => is_string($value) && $accept($value)));
    }

    /** @return list<string> */
    public static function sites(): array
    {
        return self::vocabulary('sites', static fn ($site) => strlen($site) <= 64 && self::domain($site));
    }

    /** @return list<string> */
    public static function pages(): array
    {
        return self::vocabulary('pages', static fn ($page) => preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $page));
    }

    /** @return list<string> */
    public static function referrers(): array
    {
        return ['direct', ...self::vocabulary('referrers', self::domain(...)), 'other'];
    }

    /** @return list<string> */
    public static function countries(): array
    {
        return [...self::vocabulary('countries', static fn ($code) => preg_match('/\A[A-Z]{2}\z/', $code)), 'other'];
    }

    /** @return array<string,list<string>> */
    private static function dimensions(): array
    {
        return [
            'pages' => self::pages(),
            'referrers' => self::referrers(),
            'countries' => self::countries(),
            'devices' => ['desktop', 'mobile', 'tablet', 'other'],
            'browsers' => ['chrome', 'safari', 'firefox', 'edge', 'other'],
        ];
    }

    public static function earliest(): string
    {
        return Date::today('UTC')->subDays(179)->toDateString();
    }

    public static function validDay(string $date): bool
    {
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && $date >= self::earliest() && $date <= Date::today('UTC')->toDateString();
    }

    private static function count(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= 4_294_967_295;
    }

    /** @param  array<string,mixed>  $data */
    public static function valid(array $data): bool
    {
        $dimensions = self::dimensions();
        if (count($data) !== 6 + count($dimensions)
            || ($data['schema_version'] ?? null) !== 1
            || ! is_int($data['revision'] ?? null) || $data['revision'] < 1
            || ! in_array($data['site'] ?? null, self::sites(), true)
            || ! is_string($data['date'] ?? null) || ! self::validDay($data['date'])
            || ! self::count($data['views'] ?? null) || ! self::count($data['contacts'] ?? null)) {
            return false;
        }

        foreach ($dimensions as $key => $allowed) {
            if (! is_array($data[$key] ?? null)) {
                return false;
            }
            $sum = 0;
            foreach ($data[$key] as $category => $count) {
                if (! in_array($category, $allowed, true) || ! self::count($count)) {
                    return false;
                }
                $sum += $count;
            }
            if ($sum !== $data['views']) {
                return false;
            }
        }

        return true;
    }
}
