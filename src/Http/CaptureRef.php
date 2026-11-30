<?php

namespace Lavidya\Laravel\Http;

use Closure;
use Illuminate\Http\Request;
use Lavidya\Laravel\Lavidya;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the ref a visitor came with (?ref=mk-… or utm_campaign=mk-…) in a cookie for `cookie_days`
 * (the last link clicked wins) and counts one visit per ref, visitor and day. Bots, link previews,
 * prefetches and anything but GET get no cookie and no visit. A page opened with a ref is never cached.
 */
class CaptureRef
{
    /** Remembers which refs this browser already counted today: "YYYY-MM-DD|mk-a,mk-b". */
    public const SEEN_COOKIE = 'lavidya_seen';

    private const BOTS = '/bot|crawl|spider|slurp|preview|externalhit|facebookcatalog|whatsapp|telegram|discord|slack|skype|embedly|vkshare|pinterest|bitly|headless|lighthouse|pingdom|uptime|monitor|curl|wget|python|java\/|go-http|okhttp|axios|node-fetch|undici|guzzle|httpclient|scrapy|phantom|selenium|puppeteer|playwright|^$/i';

    public function handle(Request $request, Closure $next): Response
    {
        $tagged = $request->isMethod('GET') ? Lavidya::tag($request->query('ref')) ?? Lavidya::tag($request->query('utm_campaign')) : null;
        $ref = $tagged !== null && ! $this->isBot($request) ? $tagged : null;
        if ($ref !== null) {
            $request->attributes->set(Lavidya::ATTRIBUTE, $ref); // an order placed on this very request gets it too
        }

        $response = $next($request);

        if ($tagged !== null) {
            // never cached, for bots too: a page cache keyed on the address (LiteSpeed, Varnish, a CDN) would otherwise keep a
            // copy without the cookie (a link preview's, made when the post went out) and hand it to the shoppers who click next
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('X-LiteSpeed-Cache-Control', 'no-cache');
        }
        if ($ref !== null) {
            $response->headers->setCookie($this->cookie(config('lavidya.cookie', 'lavidya_ref'), $ref, now()->addDays((int) config('lavidya.cookie_days', 7))));
            $this->countOnce($request, $response, $ref);
        }

        return $response;
    }

    private function countOnce(Request $request, Response $response, string $ref): void
    {
        $today = now()->toDateString();
        [$day, $list] = array_pad(explode('|', (string) $request->cookies->get(self::SEEN_COOKIE), 2), 2, '');
        $seen = $day === $today && $list !== '' ? explode(',', $list) : [];
        if (in_array($ref, $seen, true)) {
            return;
        }
        try {
            Lavidya::countVisit($ref);
        } catch (\Throwable) {
            return; // never break the shop (e.g. the visits table isn't migrated yet: `php artisan lavidya:check` says so)
        }
        $seen = array_slice([...$seen, $ref], -20);
        $response->headers->setCookie($this->cookie(self::SEEN_COOKIE, $today.'|'.implode(',', $seen), now()->endOfDay()));
    }

    private function isBot(Request $request): bool
    {
        $purpose = strtolower($request->headers->get('Purpose', '').$request->headers->get('Sec-Purpose', '').$request->headers->get('X-Moz', ''));

        return str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender')
            || preg_match(self::BOTS, (string) $request->userAgent()) === 1;
    }

    /** Not encrypted (the package exempts its cookies), so API routes and the storefront's JS can read it too. */
    private function cookie(string $name, string $value, \DateTimeInterface $expires): Cookie
    {
        return new Cookie($name, $value, $expires, '/', config('session.domain'), config('session.secure'), false, false, Cookie::SAMESITE_LAX);
    }
}
