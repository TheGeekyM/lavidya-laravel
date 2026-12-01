# lavidya/laravel

Connects a Laravel shop to [Lavidya](https://social.aidle.pro), so Lavidya can see which posts bring visits, orders and sales.

- Lavidya's links carry `?ref=mk-…` (sometimes `utm_campaign=mk-…`). A middleware keeps that ref in a cookie for 7 days, and the last link clicked wins. It counts one visit per ref, visitor and day, and skips bots and link previews.
- A new order is stamped with the ref its shopper came with.
- An optional checkout field, `<x-lavidya::heard />`, asks "How did you hear about us?" and keeps the answer on the order.
- `GET /lavidya/results` is Lavidya's results feed. It is protected by a key and gives, per ref, the visits, orders and revenue. It also has a row per month for the whole shop, rows per month for each "How did you hear about us?" answer, and an all-time row.

Requires PHP 8.2+ and Laravel 11, 12 or 13. It has no dependencies outside Laravel.

## Install

Until the package is on Packagist, add a repository to the shop's `composer.json`. Use either of these.

From a folder on the same machine (a path repository):

```json
"repositories": [
    { "type": "path", "url": "/path/to/integrations/laravel" }
]
```

From Git (a VCS repository). Composer needs `composer.json` at the repository root, so the package needs its own repository. For example, make one with `git subtree split --prefix integrations/laravel`:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/<owner>/lavidya-laravel" }
]
```

Then follow these steps.

1. Require the package. From a VCS repository (or Packagist), use the version. A path repository has no version, so use `@dev`:
   ```bash
   composer require lavidya/laravel:^1.1    # VCS repository
   composer require lavidya/laravel:@dev    # path repository
   ```
2. Install it. This publishes `config/lavidya.php` and three migrations, writes `LAVIDYA_KEY` to `.env`, and prints the feed URL and key:
   ```bash
   php artisan lavidya:install
   ```
3. Stamp the orders. Add the trait to the Order model:
   ```php
   use Lavidya\Laravel\TracksLavidyaRef;

   class Order extends Model
   {
       use TracksLavidyaRef;
   }
   ```
   If orders are created somewhere the shopper's cookie isn't available, set the column yourself with `$order->lavidya_ref = Lavidya::ref();` (that is `\Lavidya\Laravel\Lavidya`). Examples are a queued job or an API called by a mobile app. In those cases, pass the ref along from the request that has it.
4. Optional: ask "How did you hear about us?" at checkout. Put the component inside the order form (see [The checkout field](#the-checkout-field)):
   ```blade
   <x-lavidya::heard />
   ```
5. Check `config/lavidya.php` (order model, total column, statuses), then migrate:
   ```bash
   php artisan migrate
   ```

### Upgrading from 1.0

```bash
composer update lavidya/laravel   # with a vcs repository: composer update --no-cache lavidya/laravel
php artisan lavidya:install       # publishes only the new migration; the others are "already there"
php artisan migrate               # adds orders.lavidya_heard
```

Use `lavidya:install` rather than `vendor:publish --tag=lavidya-migrations`, which would copy the two older migrations again under new dates. If you published `config/lavidya.php`, add `heard_column` and `heard_sources` to it (the package's defaults apply until you do). Until the migration has run, orders are placed as before and the feed has no heard rows.

In Lavidya, open **Settings → Store → Laravel website** and paste the **Feed URL** and **Key** that `lavidya:install` printed. The feed URL is `APP_URL` followed by `/lavidya/results`, for example `https://shop.example.com/lavidya/results`.

## Config (`config/lavidya.php`)

| Key | Default | What it does |
| --- | --- | --- |
| `key` | `env('LAVIDYA_KEY')` | The feed key. When it is unset, the feed answers 404. |
| `feed_path` | `lavidya/results` | The feed's path (`LAVIDYA_FEED_PATH`). |
| `capture` | `true` | Adds the ref middleware to the `web` group. Set it to `false` to add the `lavidya.ref` middleware where you want it. |
| `cookie_days` | `7` | How long a ref is kept. |
| `order_model` | `App\Models\Order` | The shop's order model. Its table gets the ref column. |
| `ref_column` | `lavidya_ref` | The order column that holds the ref. |
| `total_column` / `total_scale` | `total` / `100` | The order total in major units, multiplied by 100 for Lavidya. Use a scale of `1` if totals are stored in cents. |
| `created_column` | `created_at` | Used for the 400-day window and the monthly rows. |
| `heard_column` | `lavidya_heard` | The order column that holds the "How did you hear about us?" answer (added by the package's migration). |
| `heard_sources` | facebook, instagram, tiktok, youtube, google, friend, other | The answers kept, in the order the field lists them. Each is lower case letters, digits, `_` or `-`. Any other answer is stored as null. |
| `status_column` | `status` | Set it to `null` to count every order. |
| `counted_statuses` | `[]` | If not empty, only these statuses count. |
| `not_counted_statuses` | cancelled, canceled, refunded, failed, returned, rejected | Used when `counted_statuses` is empty. Matched case-insensitively. An order with no status counts. |
| `scope` | `null` | An invokable class or a `Class@method` that receives the order query. It can narrow the counted orders, for example to paid orders only. |

To narrow the counted orders from code instead, add this to a service provider:

```php
Lavidya::scopeOrdersUsing(fn ($query) => $query->whereNotNull('paid_at'));
```

## The checkout field

`<x-lavidya::heard />` renders an optional, labelled `<select name="lavidya_heard">`, inside the form that places the order:

```blade
<x-lavidya::heard />
<x-lavidya::heard class="form-select" label-class="form-label" wrapper-class="mb-3" />
```

- The first option is an empty "Prefer not to say". The field is never required.
- Labels follow the app's locale, in English and Arabic (Modern Standard). Override them with `php artisan vendor:publish --tag=lavidya-lang` (into `lang/vendor/lavidya/{en,ar}/heard.php`). Change the markup with `--tag=lavidya-views`.
- Other attributes (`class`, `required`, `x-model`, …) go on the `<select>`. The `id` prop sets its id (default `lavidya_heard`), `label` its label, and `selected` the chosen answer (by default the old input after a failed validation).

When an order is created during a request that carries `lavidya_heard`, `TracksLavidyaRef` keeps the answer. Only the `heard_sources` are kept, in lower case. Anything else is stored as null.

- **Your own form or a mobile app:** send `lavidya_heard` with the request that places the order (a JSON API works too). `Lavidya::heardOptions()` gives the answers and their labels in the app's locale, for a select you draw yourself.
- **Set it yourself:** `$order->lavidya_heard = 'instagram';`. An answer you set wins over the request's, and is checked the same way. `Lavidya::heard($value)` returns the answer as it would be kept, or null.

## Verify

- `php artisan lavidya:check` shows the feed URL, whether the key, table and column are in place, and the rows Lavidya will read. Add `--json` to print them as the feed sends them.
- Open `https://your-shop/?ref=mk-test1` in a browser. Then place an order. `lavidya:check` should show `mk-test1` with 1 visit and 1 order.
- Call the feed with the key:
  ```bash
  curl -H "Authorization: Bearer $LAVIDYA_KEY" https://your-shop/lavidya/results
  ```
- Run the package's own end-to-end test in your app. It uses its own temporary orders table:
  ```bash
  cp vendor/lavidya/laravel/tests/LavidyaTest.php tests/Feature/ && php artisan test --filter=LavidyaTest
  ```

## The feed

`GET /lavidya/results` needs the header `Authorization: Bearer <LAVIDYA_KEY>`. It answers 401 when the key is wrong and 404 when no key is set. It is outside the `web` group (no session or CSRF) and limited to 60 requests a minute. It returns a JSON array:

```json
[
  { "ref": "mk-abc123-ig", "visits": 12, "orders": 2, "revenue": 39998 },
  { "ref": "all:2026-11", "visits": 0, "orders": 41, "revenue": 1250050 },
  { "ref": "all:heard:instagram:2026-11", "visits": 0, "orders": 9, "revenue": 270000 },
  { "ref": "all", "visits": 0, "orders": 530, "revenue": 18800000 }
]
```

- **Per ref:** one row for each ref seen in the last 400 days. The orders and revenue count only counted orders.
- **Monthly:** 13 rows named `all:YYYY-MM`, on the app's timezone. They cover every counted order, tagged or not.
- **How shoppers heard of the shop:** for the same 13 months, one row per answer named `all:heard:<source>:YYYY-MM`. It counts the counted orders that have that answer and no ref. An order with a ref already counts for its post, so the ref wins. Months with no such orders have no row, and there are none until the `lavidya_heard` column exists.
- **All time:** one row named `all`.

Revenue is in the currency's minor unit (the amount × 100, as an integer). The feed only runs aggregate queries, so no orders are loaded into memory. It works on MySQL, MariaDB, PostgreSQL and SQLite.

## Limits

- **One currency.** All totals are summed as they are. A multi-currency shop should convert totals, or point `total_column` at a column in the base currency.
- **The total must be a column on the orders table.** If the total lives in another table, such as order lines or payments, store the order's total on the order. Joining order lines in `scope` would count an order once per line.
- **Cookie-based.** A ref is kept only by the browser that clicked the link. If the shopper clicks on a phone and buys on a laptop, the order isn't tagged.
- **Statuses are compared as text** with `LOWER()`. With an integer status column, set `status_column` to `null` and use `scope` to filter instead.
- **Page caches.** A page opened with a Lavidya ref (`?ref=mk-…`) is sent with `Cache-Control: no-store` (and `X-LiteSpeed-Cache-Control: no-cache`), for bots too, so a page cache never hands a cookie-less copy (say, a link preview's) to the shoppers who click next. Other pages are left as they are.
- **Route caching.** The feed route is registered when the routes aren't cached. Run `php artisan route:cache` again after changing `feed_path`.
- **Heard answers are self-reported.** Shoppers pick from a short list, and many skip it. The feed only reports answers on orders without a ref.

## Versions

- **1.1.0:** "How did you hear about us?" at checkout. The `<x-lavidya::heard />` field (English and Arabic), the `lavidya_heard` order column (a new migration; `heard_column` and `heard_sources`), the answer kept by `TracksLavidyaRef`, and `all:heard:<source>:YYYY-MM` rows in the feed for untagged orders. `lavidya:check` shows the new column. The package test sets its own `total_scale` and runs ahead of an app's catch-all route. See [Upgrading from 1.0](#upgrading-from-10).
- **1.0.1:** a page opened with a Lavidya ref is never cached (`Cache-Control: no-store`, `X-LiteSpeed-Cache-Control: no-cache`).
- **1.0.0:** first release. The ref cookie and visit counting, `TracksLavidyaRef`, the results feed, `lavidya:install` and `lavidya:check`.
