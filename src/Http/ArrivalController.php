<?php

namespace Lavidya\Laravel\Http;

use Illuminate\Http\Request;
use Lavidya\Laravel\Lavidya;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST /<arrival_path> with { url, referrer }: where a visitor came from, told by the page itself (its
 * address and document.referrer). For pages a shared cache keeps, which can't carry a visitor's cookie
 * (the middleware leaves them alone), and single-page storefronts: call it once per full page load, with
 * the cookies. The same rules as the middleware: a page with a Lavidya ref is its post's, a link from the
 * site itself is no arrival, the first source is kept and each is counted once a day. Always 204.
 */
class ArrivalController
{
    public function __invoke(Request $request, CaptureRef $capture): Response
    {
        $response = response()->noContent()->header('Cache-Control', 'no-store, private');

        $url = $request->input('url');
        $referrer = $request->input('referrer');
        if (! is_string($url) || $url === '' || strlen($url) > 4096 || ($referrer !== null && ! is_string($referrer)) || $capture->isBot($request)) {
            return $response;
        }

        // the page, on this site's own address (so a link from the site itself is recognised as one)
        $parts = parse_url($url) ?: [];
        $page = Request::create($request->getSchemeAndHttpHost().'/'.ltrim($parts['path'] ?? '', '/').(isset($parts['query']) ? '?'.$parts['query'] : ''));
        if ((Lavidya::tag($page->query('ref')) ?? Lavidya::tag($page->query('utm_campaign'))) !== null) {
            return $response; // a post's link: its visit is the post's alone (the middleware counted it)
        }
        if (filled($referrer)) {
            $page->headers->set('Referer', substr($referrer, 0, 2048));
        }

        if (($source = Lavidya::arrival($page)) !== null) {
            $capture->arrive($request, $response, $source);
        }

        return $response;
    }
}
