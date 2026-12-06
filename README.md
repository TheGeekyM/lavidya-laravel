# lavidya/laravel

Connects a Laravel shop to [Lavidya](https://social.aidle.pro), so Lavidya can see which posts bring visits, orders and sales.

- Lavidya's links carry `?ref=mk-…` (sometimes `utm_campaign=mk-…`). A middleware keeps that ref in a cookie for 7 days, and the last link clicked wins. It counts one visit per ref, visitor and day, and skips bots and link previews.
- For every other visitor, it records where they came from: Google search, Google Ads, Bing, ChatGPT, Gemini, Perplexity, Copilot, Claude, Facebook, Instagram, TikTok, YouTube, another site, or direct. The first source is kept in a cookie for 30 days, and one visit per source, visitor and day is counted (see [Where visitors come from](#where-visitors-come-from)).
- A new order is stamped with the ref its shopper came with, or, without a ref, with where they first came from.
- An optional checkout field, `<x-lavidya::heard />`, asks "How did you hear about us?" and keeps the answer on the order.
- `GET /lavidya/results` is Lavidya's results feed. It is protected by a key and gives, per ref, the visits, orders and revenue. It also has a row per month for the whole shop, rows per month for each source visitors came from and for each "How did you hear about us?" answer, and an all-time row.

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
   composer require lavidya/laravel:^1.2    # VCS repository
   composer require lavidya/laravel:@dev    # path repository
   ```
2. Install it. This publishes `config/lavidya.php` and four migrations, writes `LAVIDYA_KEY` to `.env`, and prints the feed URL and key:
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
   If orders are created somewhere the shopper's cookies aren't available, set the columns yourself with `$order->lavidya_ref = Lavidya::ref();` and `$order->lavidya_source = Lavidya::source();` (that is `\Lavidya\Laravel\Lavidya`). Examples are a queued job or an API called by a mobile app. In those cases, pass the ref and the source along from the request that has them.
4. Optional: ask "How did you hear about us?" at checkout. Put the component inside the order form (see [The checkout field](#the-checkout-field)):
   ```blade
   <x-lavidya::heard />
   ```
5. Check `config/lavidya.php` (order model, total column, statuses), then migrate:
   ```bash
   php artisan migrate
   ```

### Upgrading from 1.1

```bash
composer update lavidya/laravel   # with a vcs repository: composer update --no-cache lavidya/laravel
php artisan lavidya:install       # publishes only the new migration; the others are "already there"
php artisan migrate               # adds orders.lavidya_source
```

If you published `config/lavidya.php`, add `source_column`, `source_cookie`, `source_cookie_days`, `sources` and `arrival_path` to it, and `ai` to `heard_sources` (the package's defaults apply to the keys you don't have, but your `heard_sources` list replaces the package's). Visits are recorded as soon as the new version runs. Until the migration has run, orders get no source and the feed's source rows count visits only.

### Upgrading from 1.0

```bash
composer update lavidya/laravel   # with a vcs repository: composer update --no-cache lavidya/laravel
php artisan lavidya:install       # publishes only the two new migrations; the others are "already there"
php artisan migrate               # adds orders.lavidya_heard and orders.lavidya_source
```

Use `lavidya:install` rather than `vendor:publish --tag=lavidya-migrations`, which would copy the older migrations again under new dates. If you published `config/lavidya.php`, add `heard_column` and `heard_sources` to it, and the keys listed in [Upgrading from 1.1](#upgrading-from-11) (the package's defaults apply until you do). Until the migrations have run, orders are placed as before and the feed has no heard rows.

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
| `heard_sources` | facebook, instagram, tiktok, youtube, google, ai, friend, other | The answers kept, in the order the field lists them. Each is lower case letters, digits, `_` or `-`. Any other answer is stored as null. |
| `source_column` | `lavidya_source` | The order column that holds where its shopper first came from (added by the package's migration). |
| `source_cookie` / `source_cookie_days` | `lavidya_src` / `30` | The cookie that keeps the first source, and for how long (`LAVIDYA_SOURCE_COOKIE_DAYS`). |
| `sources` | Google, Bing, the AI assistants and the social apps | Host patterns and the source each means, checked in order. See [Where visitors come from](#where-visitors-come-from). |
| `arrival_path` | `lavidya/arrival` | Where a cached page reports where its visitor came from (`LAVIDYA_ARRIVAL_PATH`). See [Cached pages and single-page storefronts](#cached-pages-and-single-page-storefronts). |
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

## Where visitors come from

On a page visit without a Lavidya ref, the middleware works out where the visitor came from. These are checked in order:

1. **An ad's click id** in the address: `gclid`, `gbraid` or `wbraid` is `google-ads`, `fbclid` is `facebook` and `ttclid` is `tiktok`.
2. **`utm_source`**, by host or name: `chatgpt.com` or `openai` is `chatgpt`, `fb` is `facebook`, `ig` is `instagram`, and `google`, `bing`, `gemini`, `perplexity`, `copilot`, `claude`, `tiktok` and `youtube` are themselves. A `utm_source` it doesn't know falls through to the Referer.
3. **The Referer's host**, matched against `sources`: `gemini.google.com` and `bard.google.com` are `gemini` (checked before Google), a Google search host (`google.com`, `www.google.com.eg`, …) is `google`, and so on for `bing.com`, `chatgpt.com`, `chat.openai.com`, `perplexity.ai`, `copilot.microsoft.com`, `claude.ai`, `facebook.com`, `instagram.com`, `tiktok.com`, `youtube.com` and `youtu.be`, with their subdomains (`m.facebook.com`, `l.instagram.com`, …). No Referer is `direct`, and any other host is `other`. A link from the site itself is not a new arrival: nothing is counted and the cookie is left as it is.

The sources are `google`, `google-ads`, `bing`, `chatgpt`, `gemini`, `perplexity`, `copilot`, `claude`, `facebook`, `instagram`, `tiktok`, `youtube`, `other`, `direct` and `app`.

`app` is never set from a visit. It is for orders placed in the shop's own mobile app: where the app's API saves an order, set `$order->lavidya_source = 'app';`. Lavidya then shows the app's orders and revenue each month as a row of their own.

- **First touch.** The source is kept in the `lavidya_src` cookie for 30 days, only when the visitor has none yet. A later visit, from anywhere, never replaces it. Like the ref cookie, it is not encrypted, so API routes can read it.
- **Visits.** One visit per source, visitor and day is counted in `lavidya_visits`, as ref `from:<source>`. A visit with a ref is its post's alone: it records no source.
- **Only page visits count.** The request must be a GET that a browser navigated to, and the answer must be an HTML page. Bots, link previews, prefetches, scripts' requests (XHR, fetch, Livewire, Inertia), redirects, files and JSON are left out.
- **Never on a page a shared cache keeps.** A page sent with `Cache-Control: public` or `s-maxage` (or `X-LiteSpeed-Cache-Control: public`) gets no source cookie and counts no visit, because a CDN or page cache would hand its cookie to every visitor it answers. Such a page tells it itself (see [Cached pages and single-page storefronts](#cached-pages-and-single-page-storefronts)).
- **Orders.** `TracksLavidyaRef` keeps the source on a new order (`lavidya_source`) when the order has no ref. An order with a ref is its post's. A source you set yourself wins, and is checked the same way.
- **Your own sources.** Add a host pattern to `sources`, for example `'news.example.org' => 'newsletter'`. A source name is lower case letters, digits, `_` or `-`, and `utm_source=newsletter` then matches it too. A pattern matches the host and its subdomains. A pattern ending in `.*` matches any domain ending, with or without `www.`, but no other subdomain, so `google.*` matches `www.google.co.uk` but not `mail.google.com`.

### Cached pages and single-page storefronts

When the shop's pages are publicly cached, PHP never sees most visits, and the cached copy can't carry a cookie. The page then reports its own arrival: once per full page load (not on every route change of a single-page app), it posts its address and `document.referrer` to `/lavidya/arrival`, with the cookies:

```js
fetch('/lavidya/arrival', {
  method: 'POST',
  credentials: 'same-origin',
  keepalive: true,
  headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
  body: JSON.stringify({ url: location.href, referrer: document.referrer }),
}).catch(() => {})
```

The same rules apply: a page with a Lavidya ref is left to the middleware, a link from the site itself is no arrival, the first source is kept, and each is counted once a day. It always answers 204 (`no-store`). It is outside the `web` group (no session or CSRF), limited to 300 requests a minute per address, and its path is `arrival_path` (`LAVIDYA_ARRIVAL_PATH`). A page that isn't publicly cached doesn't need it.

## Verify

- `php artisan lavidya:check` shows the feed URL, whether the key, table and column are in place, and the rows Lavidya will read. Add `--json` to print them as the feed sends them.
- Open `https://your-shop/?ref=mk-test1` in a browser. Then place an order. `lavidya:check` should show `mk-test1` with 1 visit and 1 order.
- In a private window, open `https://your-shop/?utm_source=chatgpt.com`, then place an order. `lavidya:check` should show `all:from:chatgpt:YYYY-MM` with 1 visit and 1 order.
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
  { "ref": "all:from:chatgpt:2026-11", "visits": 57, "orders": 3, "revenue": 89000 },
  { "ref": "all", "visits": 0, "orders": 530, "revenue": 18800000 }
]
```

- **Per ref:** one row for each ref seen in the last 400 days. The orders and revenue count only counted orders. The `from:<source>` visits are never a row of their own.
- **Monthly:** 13 rows named `all:YYYY-MM`, on the app's timezone. They cover every counted order, tagged or not.
- **Where visitors came from:** for the same 13 months, one row per source named `all:from:<source>:YYYY-MM`. Its visits are the month's `from:<source>` visits, and its orders and revenue are the counted orders with that source and no ref. Rows with no visits and no orders are left out. Until the `lavidya_source` column exists, the rows have visits only.
- **How shoppers heard of the shop:** for the same 13 months, one row per answer named `all:heard:<source>:YYYY-MM`. It counts the counted orders that have that answer, no ref, and no source other than `direct`. An order with a ref already counts for its post, and one with a source counts for that source, so an order is never counted twice. Months with no such orders have no row, and there are none until the `lavidya_heard` column exists.
- **All time:** one row named `all`.

Revenue is in the currency's minor unit (the amount × 100, as an integer). The feed only runs aggregate queries, so no orders are loaded into memory. It works on MySQL, MariaDB, PostgreSQL and SQLite.

## Limits

- **One currency.** All totals are summed as they are. A multi-currency shop should convert totals, or point `total_column` at a column in the base currency.
- **The total must be a column on the orders table.** If the total lives in another table, such as order lines or payments, store the order's total on the order. Joining order lines in `scope` would count an order once per line.
- **Cookie-based.** A ref or a source is kept only by the browser that clicked the link. If the shopper clicks on a phone and buys on a laptop, the order isn't tagged.
- **Sources follow the browser's Referer.** Many apps and sites send none, or only their domain, so some visits from them count as `direct`. Instagram's links carry `fbclid`, so they count as `facebook`. A page that sends shoppers back, such as a payment page or a "Sign in with Google" screen, counts as a visit from that site (`other`), but the source the shopper first came with is kept.
- **Shared caches.** A page sent as publicly cacheable records no source, and neither does a copy served from a cache that never reaches PHP (LiteSpeed, Varnish, a CDN), unless the page reports it itself ([Cached pages and single-page storefronts](#cached-pages-and-single-page-storefronts)).
- **Statuses are compared as text** with `LOWER()`. With an integer status column, set `status_column` to `null` and use `scope` to filter instead.
- **Page caches.** A page opened with a Lavidya ref (`?ref=mk-…`) is sent with `Cache-Control: no-store` (and `X-LiteSpeed-Cache-Control: no-cache`), for bots too, so a page cache never hands a cookie-less copy (say, a link preview's) to the shoppers who click next. Other pages are left as they are.
- **Route caching.** The feed and arrival routes are registered when the routes aren't cached. Run `php artisan route:cache` again after changing `feed_path` or `arrival_path`.
- **Heard answers are self-reported.** Shoppers pick from a short list, and many skip it. The feed only reports answers on orders without a ref, and without a source other than `direct`.

## Versions

- **1.2.0:** where visitors come from. On a page visit without a ref, the middleware records the source (an ad's click id, `utm_source` or the Referer: Google search, Google Ads, Bing, ChatGPT, Gemini, Perplexity, Copilot, Claude, Facebook, Instagram, TikTok, YouTube, other or direct). It keeps the first source in the `lavidya_src` cookie for 30 days and counts one visit per source, visitor and day (`from:<source>` in `lavidya_visits`). `TracksLavidyaRef` keeps the source on orders without a ref (the `lavidya_source` column, a new migration; `source_column`, `source_cookie`, `source_cookie_days` and `sources`). The feed adds `all:from:<source>:YYYY-MM` rows. The heard rows leave out orders with a source other than `direct`. A publicly cached page gets no source cookie; it reports its visitor's arrival with `POST /lavidya/arrival` instead. The checkout field adds the answer "ChatGPT, Gemini or another AI assistant" (`ai`). `lavidya:check` shows the new column. See [Upgrading from 1.1](#upgrading-from-11).
- **1.1.0:** "How did you hear about us?" at checkout. The `<x-lavidya::heard />` field (English and Arabic), the `lavidya_heard` order column (a new migration; `heard_column` and `heard_sources`), the answer kept by `TracksLavidyaRef`, and `all:heard:<source>:YYYY-MM` rows in the feed for untagged orders. `lavidya:check` shows the new column. The package test sets its own `total_scale` and runs ahead of an app's catch-all route. See [Upgrading from 1.0](#upgrading-from-10).
- **1.0.1:** a page opened with a Lavidya ref is never cached (`Cache-Control: no-store`, `X-LiteSpeed-Cache-Control: no-cache`).
- **1.0.0:** first release. The ref cookie and visit counting, `TracksLavidyaRef`, the results feed, `lavidya:install` and `lavidya:check`.
