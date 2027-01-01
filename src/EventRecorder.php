<?php

declare(strict_types=1);

namespace Amyla\Insights;

use DateTimeImmutable;
use Illuminate\Http\Request;

/** @internal Keep each observation. Session boundaries and attribution belong to the receiver. */
final class EventRecorder
{
    public function __construct(private EventOutbox $outbox, private RequestClassifier $classifier) {}

    /**
     * @param  array{pages: string, referrers: string, countries: string, devices: string, browsers: string}|null  $page
     * @param  list<array{name: string, at: DateTimeImmutable}>  $actions
     */
    public function record(Request $request, string $site, DateTimeImmutable $at, ?array $page, array $actions): void
    {
        $class = $this->classifier->visitorClass($request);
        [$browser, $major, $device] = $class;
        $visitor = $this->visitor($request, $site, $at, $class);

        $events = [];
        if ($page !== null) {
            $view = TrackingEvent::base('pageview', $at, $visitor) + [
                'automated' => $this->classifier->automated($request),
                'page' => $page['pages'], 'referrer' => $page['referrers'], 'country' => $page['countries'],
                'browser' => $browser, 'major' => $major === null ? null : (int) $major, 'device' => $device,
            ];
            $tags = $this->campaign($request);
            if ($tags !== []) {
                $view['campaign'] = $tags;
            }
            $events[] = $view;
        }
        foreach ($actions as $action) {
            $sameDay = $action['at']->format('Y-m-d') === $at->format('Y-m-d');
            $events[] = TrackingEvent::action(
                $action['name'], $action['at'], $sameDay ? $visitor : $this->visitor($request, $site, $action['at'], $class)
            );
        }
        $this->outbox->append($site, $events);
    }

    /** @param  array{string, string|null, string}|null  $class  Browser family, major version, device class. */
    public function visitor(Request $request, string $site, DateTimeImmutable $time, ?array $class = null): ?string
    {
        [$browser, $major, $device] = $class ?? $this->classifier->visitorClass($request);
        $address = $this->classifier->clientAddress($request);

        $key = config('app.key');
        if ($address === null || ! is_string($key) || $key === '') {
            return null;
        }

        return hash_hmac('sha256', implode("\0", [
            'amyla-insights-v4', app()->environment(), Contract::project(), $site, $time->format('Y-m-d'),
            $browser, $major, $device, $address,
        ]), $key);
    }

    /** @return array<value-of<TrackingEvent::TAGS>, string> */
    private function campaign(Request $request): array
    {
        // PHP folds repeated query keys and rewrites dots. Only copy unambiguous campaign codes.
        $tags = $seen = [];
        foreach (explode('&', (string) $request->server->get('QUERY_STRING')) as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            $key = urldecode($key);
            if (! in_array($key, TrackingEvent::TAGS, true)) {
                continue;
            }
            $value = urldecode($value);
            if (! isset($seen[$key]) && TrackingEvent::tag($value)) {
                $tags[$key] = $value;
            } else {
                unset($tags[$key]);
            }
            $seen[$key] = true;
        }

        return $tags;
    }
}
