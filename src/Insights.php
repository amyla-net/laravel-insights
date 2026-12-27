<?php

declare(strict_types=1);

namespace Amyla\Insights;

final class Insights
{
    /** Call once the application has confirmed the side effect, not on form submission. */
    public static function contactSucceeded(): void
    {
        // An injected FormRequest has its own attribute bag. The HTTP kernel
        // terminates the original request bound in the application container.
        if (! self::enabled()) {
            return;
        }
        request()->attributes->set(self::class.'.contact', true);
    }

    /** True when this environment and the capture switch permit counting. */
    public static function enabled(): bool
    {
        return config('insights.enabled') === true && self::storageAllowed();
    }

    /**
     * @internal
     *
     * @return class-string<DailyReports>|null
     */
    public static function reportDriver(): ?string
    {
        return match (config('insights.driver')) {
            'database' => DatabaseDailyReports::class,
            default => null,
        };
    }

    /** Retention and outbox inspection remain available while capture is paused. */
    public static function storageAllowed(): bool
    {
        if (self::reportDriver() === null || Contract::project() === null) {
            return false;
        }

        return match (app()->environment()) {
            'local', 'testing' => config('insights.live_enabled', false) === false,
            'production' => config('app.env') === 'production'
                && config('app.debug') === false
                && config('insights.live_enabled') === true,
            default => false,
        };
    }
}
