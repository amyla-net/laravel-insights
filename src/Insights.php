<?php

declare(strict_types=1);

namespace Amyla\Insights;

use Illuminate\Support\Facades\Date;

final class Insights
{
    /** Record a confirmed action. Legacy reports count each name once per request. */
    public static function event(string $name): void
    {
        if (! self::enabled() || Contract::version() < 2 || ! Contract::event($name)) {
            return;
        }

        $attributes = request()->attributes;
        $events = $attributes->get(self::class.'.events', []);
        if (Contract::version() === 4) {
            $events[] = ['name' => $name, 'at' => Date::now('UTC')->toDateTimeImmutable()];
        } else {
            $events[$name] = true;
        }
        $attributes->set(self::class.'.events', $events);
    }

    /** For a worker processing a confirmed business action, inside its idempotent transaction. */
    public static function recordEvent(string $name, string $site): void
    {
        if (! self::enabled() || Contract::version() < 2 || ! Contract::event($name)
            || ! app()->runningInConsole() || request()->route() !== null
            || ! in_array($site, Contract::sites(), true)) {
            return;
        }

        if (Contract::version() === 4) {
            app(EventOutbox::class)->append($site, [TrackingEvent::action($name, Date::now('UTC')->toDateTimeImmutable())]);

            return;
        }

        app(DailyReports::class)->record($site, Date::today('UTC')->toDateString(), null, [$name]);
    }

    /** Call once the application has confirmed the side effect, not on form submission. */
    public static function contactSucceeded(): void
    {
        // An injected FormRequest has its own attribute bag. The HTTP kernel
        // terminates the original request bound in the application container.
        if (! self::enabled()) {
            return;
        }
        if (Contract::version() >= 2) {
            self::event('contact.submitted');

            return;
        }

        request()->attributes->set(self::class.'.contact', true);
    }

    /** True when this environment and the capture switch permit counting. */
    public static function enabled(): bool
    {
        return config('insights.enabled') === true && self::storageAllowed() && ! self::hasObsoleteLiveSwitch();
    }

    /** @internal A pre-0.3 config cache may have relied on the extra gate to prevent live capture. */
    public static function hasObsoleteLiveSwitch(): bool
    {
        return app()->isProduction() && config()->has('insights.live_enabled');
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
        if (self::reportDriver() === null || Contract::project() === null || Contract::version() === 0) {
            return false;
        }

        $environment = app()->environment();
        if (config('app.env') !== $environment) {
            return false;
        }

        return match ($environment) {
            'local', 'testing' => true,
            'production' => config('app.debug') === false,
            default => false,
        };
    }
}
