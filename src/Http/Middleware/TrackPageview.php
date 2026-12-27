<?php

declare(strict_types=1);

namespace Amyla\Insights\Http\Middleware;

use Amyla\Insights\DailyReports;
use Amyla\Insights\Insights;
use Amyla\Insights\RequestClassifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class TrackPageview
{
    private const DAY = self::class.'.day';

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        if (Insights::enabled()) {
            $request->attributes->set(self::DAY, Date::today('UTC')->toDateString());
        }

        return $response;
    }

    // Laravel resolves a fresh middleware instance at termination. Consume the marker
    // on the request itself so duplicate registration still gives just one count.
    public function terminate(Request $request, Response $response): void
    {
        $day = $request->attributes->get(self::DAY);
        $request->attributes->remove(self::DAY);
        if (! is_string($day) || ! Insights::enabled()) {
            return;
        }

        try {
            $classifier = app(RequestClassifier::class);
            if ($request->attributes->get(Insights::class.'.contact') === true
                && ($response->isSuccessful() || in_array($response->getStatusCode(), [302, 303], true))
                && ($site = $classifier->contact($request)) !== null) {
                app(DailyReports::class)->record($site, $day);

                return;
            }

            if (($page = $classifier->page($request, $response)) !== null) {
                $site = $page['site'];
                unset($page['site']);
                app(DailyReports::class)->record($site, $day, $page);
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
