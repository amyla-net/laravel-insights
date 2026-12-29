<?php

declare(strict_types=1);

namespace Amyla\Insights\Http\Middleware;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\Insights;
use Amyla\Insights\Measurement;
use Amyla\Insights\RequestClassifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class TrackPageview
{
    private const TIME = self::class.'.time';

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        if (Insights::enabled()) {
            $request->attributes->set(self::TIME, Date::now('UTC')->toDateTimeImmutable());
        }

        return $response;
    }

    // Laravel resolves a fresh middleware instance at termination. Consume the marker
    // on the request itself so duplicate registration still gives just one count.
    public function terminate(Request $request, Response $response): void
    {
        $at = $request->attributes->get(self::TIME);
        $request->attributes->remove(self::TIME);
        if (! $at instanceof \DateTimeImmutable || ! Insights::enabled()) {
            return;
        }

        try {
            $day = $at->format('Y-m-d');
            $classifier = app(RequestClassifier::class);
            $success = $response->isSuccessful() || in_array($response->getStatusCode(), [302, 303], true);
            if ($success && Contract::version() === 1 && $request->attributes->get(Insights::class.'.contact') === true
                && ($site = $classifier->contact($request)) !== null) {
                app(DailyReports::class)->record($site, $day);

                return;
            }

            $events = $success && Contract::version() >= 2
                ? array_keys($request->attributes->get(Insights::class.'.events', [])) : [];
            $page = $classifier->page($request, $response);
            if ($page === null && $events === []) {
                return;
            }

            $site = $page['site'] ?? $classifier->site($request);
            if ($site !== null) {
                unset($page['site']);
                if (Contract::version() === 3) {
                    app(Measurement::class)->record($request, $site, $at, $page, $events);
                } else {
                    app(DailyReports::class)->record($site, $day, $page, $events);
                }
            }
        } catch (Throwable) {
            // No exception text, URL, request context, payload or credentials.
            try {
                Log::warning('Amyla Insights could not increment a daily counter.');
            } catch (Throwable) {
                // A failed logger must not interrupt other terminating middleware.
            }
        }
    }
}
