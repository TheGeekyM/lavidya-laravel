<?php

namespace Lavidya\Laravel;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The shop's side of Lavidya: the ref and the source a visitor came with, the checkout's heard answer, visit counting and the results feed. */
final class Lavidya
{
    /**
     * A Lavidya tag: mk-<postId> with an optional platform suffix (mk-abc123-ig), a group (mk-gr-<id>),
     * the link in bio (mk-bio, mk-bio-tt) and the ad refs (mk-tt-<hex>, mk-gs-<hex>). Whole value, lower case.
     */
    public const PATTERN = '/^mk-(?:(?:gr|gs|tt)-[a-z0-9]+|[a-z0-9]+(?:-(?:ig|tt|yt|sc|x|th|pi|li|wa|gb|st|bi))?)$/D';

    /** The request attribute holding the ref captured on this very request. */
    public const ATTRIBUTE = 'lavidya_ref';

    /** The request attribute holding the source first kept on this very request. */
    public const SOURCE_ATTRIBUTE = 'lavidya_source';

    /** Where a visitor can come from (config `sources` may add its own). */
    public const SOURCES = ['google', 'google-ads', 'bing', 'chatgpt', 'gemini', 'perplexity', 'copilot', 'claude', 'facebook', 'instagram', 'tiktok', 'youtube', 'other', 'direct', 'app'];

    /** Ad click ids in the query, checked first, in this order. */
    private const CLICK_IDS = ['gclid' => 'google-ads', 'gbraid' => 'google-ads', 'wbraid' => 'google-ads', 'fbclid' => 'facebook', 'ttclid' => 'tiktok'];

    /** utm_source's words, in this order (utm_source=fb, openai, ig_story…); a host-like utm_source is matched against `sources` first. */
    private const UTM_NAMES = ['chatgpt' => 'chatgpt', 'openai' => 'chatgpt', 'gemini' => 'gemini', 'bard' => 'gemini', 'perplexity' => 'perplexity', 'copilot' => 'copilot', 'claude' => 'claude', 'google' => 'google', 'bing' => 'bing', 'facebook' => 'facebook', 'fb' => 'facebook', 'instagram' => 'instagram', 'ig' => 'instagram', 'tiktok' => 'tiktok', 'youtube' => 'youtube'];

    private static ?Closure $scope = null;

    /** @var array<string, bool> */
    private static array $hasColumn = [];

    /** The value as a Lavidya tag ('mk-…', lower case), or null when it isn't one. */
    public static function tag(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        return strlen($value) <= 64 && preg_match(self::PATTERN, $value) ? $value : null;
    }

    /**
     * The ref of the visitor behind the request: the one in its link right now, else the one kept in
     * the cookie (last link clicked, `cookie_days`). Null outside a request (jobs, console) or untagged.
     */
    public static function ref(?Request $request = null): ?string
    {
        if (! $request && app()->bound('request')) {
            $request = app('request');
        }
        if (! $request) {
            return null;
        }

        return self::tag($request->attributes->get(self::ATTRIBUTE))
            ?? self::tag($request->cookies->get(config('lavidya.cookie', 'lavidya_ref')));
    }

    /**
     * Where the visitor behind the request came from: the source first seen on this very request, else the
     * one kept in the cookie (`source_cookie_days`). Null outside a request or when none is known.
     */
    public static function source(?Request $request = null): ?string
    {
        if (! $request && app()->bound('request')) {
            $request = app('request');
        }
        if (! $request) {
            return null;
        }

        return self::knownSource($request->attributes->get(self::SOURCE_ATTRIBUTE))
            ?? self::knownSource($request->cookies->get(config('lavidya.source_cookie', 'lavidya_src')));
    }

    /**
     * The sources a visitor can have: SOURCES, then any of the config's own (lower case letters, digits,
     * _ and -, so each fits a feed ref, all:from:<source>:YYYY-MM).
     *
     * @return list<string>
     */
    public static function sources(): array
    {
        $sources = self::SOURCES;
        foreach ((array) config('lavidya.sources', []) as $source) {
            if (is_string($source) && preg_match('/^[a-z0-9_-]{1,32}$/D', $source) && ! in_array($source, $sources, true)) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /** The value as one of the sources (lower case), or null when it isn't one. */
    public static function knownSource(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        return in_array($value, self::sources(), true) ? $value : null;
    }

    /**
     * Where a page visit without a Lavidya ref came from: an ad click id, else utm_source, else the Referer's
     * host (none: direct; one `sources` doesn't know: other). Null when the Referer is the site itself (a
     * visitor moving between its pages is not a new arrival).
     */
    public static function arrival(Request $request): ?string
    {
        foreach (self::CLICK_IDS as $param => $source) {
            if (filled($request->query($param))) {
                return $source;
            }
        }

        $utm = $request->query('utm_source');
        if (is_string($utm) && ($utm = strtolower(trim($utm))) !== '') {
            if ($source = self::matchHost($utm)) {
                return $source;
            }
            $names = self::UTM_NAMES;
            foreach (array_diff(self::sources(), self::SOURCES) as $source) {
                $names[$source] ??= $source; // a source of the config's own: utm_source=<source>
            }
            $words = preg_split('/[^a-z0-9]+/', $utm, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($names as $name => $source) {
                if (in_array((string) $name, $words, true)) {
                    return $source;
                }
            }
        }

        $referer = trim((string) $request->headers->get('referer'));
        if ($referer === '') {
            return 'direct';
        }
        $host = strtolower(rtrim((string) parse_url($referer, PHP_URL_HOST), '.'));
        if ($host === '') {
            return 'direct';
        }
        $own = array_filter([$request->getHost(), parse_url((string) config('app.url'), PHP_URL_HOST)]);
        $bare = fn (string $h) => preg_replace('/^www\./', '', strtolower($h));
        if (in_array($bare($host), array_map($bare, $own), true)) {
            return null;
        }

        return self::matchHost($host) ?? 'other';
    }

    /** The source of the first `sources` pattern the host matches, or null. */
    private static function matchHost(string $host): ?string
    {
        foreach ((array) config('lavidya.sources', []) as $pattern => $source) {
            $pattern = strtolower(trim((string) $pattern));
            if ($pattern === '' || ! is_string($source) || ! in_array($source, self::sources(), true)) {
                continue;
            }
            $regex = str_ends_with($pattern, '.*')
                ? '/^(?:www\.)?'.preg_quote(substr($pattern, 0, -2), '/').'\.[a-z]{2,}(?:\.[a-z]{2,})?$/D'
                : '/^(?:[a-z0-9-]+\.)*'.preg_quote($pattern, '/').'$/D';
            if (preg_match($regex, $host)) {
                return $source;
            }
        }

        return null;
    }

    /** One more visit for the ref (or from:<source>) today (one statement, so visits at the same moment all count). */
    public static function countVisit(string $ref): void
    {
        $db = DB::connection();
        $table = $db->getQueryGrammar()->wrapTable('lavidya_visits');
        $db->table('lavidya_visits')->upsert(
            [['ref' => $ref, 'day' => now()->toDateString(), 'visits' => 1]],
            ['ref', 'day'],
            ['visits' => DB::raw("{$table}.visits + 1")],
        );
    }

    /** Narrow the orders the feed counts (e.g. only paid ones): fn (Builder $query) => … */
    public static function scopeOrdersUsing(?Closure $scope): void
    {
        self::$scope = $scope;
    }

    /** @internal */
    public static function orderScope(): ?Closure
    {
        return self::$scope;
    }

    /** The feed's rows, as Lavidya reads them. @return list<array{ref: string, visits: int, orders: int, revenue: int}> */
    public static function feed(): array
    {
        return app(Feed::class)->rows();
    }

    /**
     * The "How did you hear about us?" answers kept (config heard_sources): lower case, only
     * letters, digits, _ and - (so each fits a feed ref, all:heard:<source>:YYYY-MM), in config order.
     *
     * @return list<string>
     */
    public static function heardSources(): array
    {
        $sources = [];
        foreach ((array) config('lavidya.heard_sources', []) as $source) {
            $source = is_string($source) ? strtolower(trim($source)) : '';
            if (preg_match('/^[a-z0-9_-]{1,32}$/D', $source) && ! in_array($source, $sources, true)) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /** The value as one of the heard_sources (lower case), or null when it isn't one. */
    public static function heard(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        return in_array($value, self::heardSources(), true) ? $value : null;
    }

    /**
     * The checkout's answers with their labels in the locale (the app's by default): the package's
     * lavidya::heard.sources.<source> translation, else the source itself with a capital letter.
     *
     * @return array<string, string>
     */
    public static function heardOptions(?string $locale = null): array
    {
        $options = [];
        foreach (self::heardSources() as $source) {
            $key = "lavidya::heard.sources.{$source}";
            $label = trans($key, [], $locale);
            $options[$source] = is_string($label) && $label !== $key ? $label : ucfirst(str_replace(['_', '-'], ' ', $source));
        }

        return $options;
    }

    /** The heard answer the request carries (field lavidya_heard), or null when absent, not allowed or outside a request. */
    public static function heardFromRequest(?Request $request = null): ?string
    {
        if (! $request && app()->bound('request')) {
            $request = app('request');
        }

        return $request ? self::heard($request->input('lavidya_heard')) : null;
    }

    /** Whether the order's table has the ref column (once found, remembered for the process). */
    public static function hasRefColumn(Model $order): bool
    {
        return self::hasColumn($order, config('lavidya.ref_column', 'lavidya_ref'));
    }

    /** Whether the order's table has the heard column: false until the 1.1 migration has run. */
    public static function hasHeardColumn(Model $order): bool
    {
        return self::hasColumn($order, config('lavidya.heard_column', 'lavidya_heard'));
    }

    /** Whether the order's table has the source column: false until the 1.2 migration has run. */
    public static function hasSourceColumn(Model $order): bool
    {
        return self::hasColumn($order, config('lavidya.source_column', 'lavidya_source'));
    }

    private static function hasColumn(Model $order, string $column): bool
    {
        $key = $order->getConnectionName().'|'.$order->getTable().'|'.$column;
        if (isset(self::$hasColumn[$key])) {
            return true;
        }
        // only a column found is remembered: a long-lived worker (Octane, queues) sees it once `migrate` has added it
        $has = Schema::connection($order->getConnectionName())->hasColumn($order->getTable(), $column);
        if ($has) {
            self::$hasColumn[$key] = true;
        }

        return $has;
    }
}
