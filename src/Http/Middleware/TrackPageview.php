<?php

declare(strict_types=1);

namespace Amyla\Insights\Http\Middleware;

use Amyla\Insights\Contract;
use Amyla\Insights\DailyReports;
use Amyla\Insights\EventRecorder;
use Amyla\Insights\Insights;
use Amyla\Insights\RequestClassifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use UnexpectedValueException;

final class TrackPageview
{
    private const TIME = self::class.'.time';

    public function handle(Request $request, Closure $next): mixed
    {
        $start = Insights::enabled() && Contract::version() === 4 ? Date::now('UTC')->toDateTimeImmutable() : null;
        $response = $next($request);

        if (Insights::enabled()) {
            $request->attributes->set(self::TIME, $start ?? Date::now('UTC')->toDateTimeImmutable());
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

            // A confirmed action can precede a later response error. Only legacy reports infer success from the response.
            $events = Contract::version() === 4 || ($success && Contract::version() === 2)
                ? $request->attributes->get(Insights::class.'.events', []) : [];
            $page = $classifier->page($request, $response);
            if ($page === null && $events === []) {
                return;
            }

            $site = $page['site'] ?? $classifier->site($request);
            if ($site !== null) {
                unset($page['site']);
                if (Contract::version() === 4) {
                    app(EventRecorder::class)->record($request, $site, $at, $page, $events);
                } else {
                    $names = [];
                    foreach ($events as $name => $_) {
                        if (! is_string($name)) {
                            throw new UnexpectedValueException('Invalid event name.');
                        }
                        $names[] = $name;
                    }
                    app(DailyReports::class)->record($site, $day, $page, $names);
                }
            }
        } catch (Throwable) {
            // No exception text, URL, request context, payload or credentials.
            try {
                Log::warning(Contract::version() === 4 ? 'Amyla Insights could not persist request events.' : 'Amyla Insights could not increment a daily counter.');
            } catch (Throwable) {
                // A failed logger must not interrupt other terminating middleware.
            }
        }
    }
}
