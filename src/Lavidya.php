<?php

namespace Lavidya\Laravel;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The shop's side of Lavidya: the ref a visitor came with, the checkout's heard answer, visit counting and the results feed. */
final class Lavidya
{
    /**
     * A Lavidya tag: mk-<postId> with an optional platform suffix (mk-abc123-ig), a group (mk-gr-<id>),
     * the link in bio (mk-bio, mk-bio-tt) and the ad refs (mk-tt-<hex>, mk-gs-<hex>). Whole value, lower case.
     */
    public const PATTERN = '/^mk-(?:(?:gr|gs|tt)-[a-z0-9]+|[a-z0-9]+(?:-(?:ig|tt|yt|sc|x|th|pi|li|wa|gb|st|bi))?)$/D';

    /** The request attribute holding the ref captured on this very request. */
    public const ATTRIBUTE = 'lavidya_ref';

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

    /** One more visit for the ref today (one statement, so visits at the same moment all count). */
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
