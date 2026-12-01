<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Lavidya\Laravel\Lavidya;
use Lavidya\Laravel\LavidyaServiceProvider;
use Lavidya\Laravel\TracksLavidyaRef;
use Tests\TestCase;

/**
 * The lavidya/laravel package end to end, in your own app (no testbench needed):
 *   cp vendor/lavidya/laravel/tests/LavidyaTest.php tests/Feature/ && php artisan test --filter=LavidyaTest
 * It uses its own temporary orders table, so it checks the package, not your order mapping
 * (`php artisan lavidya:check` shows what the feed reads from your real orders).
 */
class LavidyaTest extends TestCase
{
    use RefreshDatabase;

    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0 Safari/537.36';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('lavidya_test_orders', function (Blueprint $t) {
            $t->id();
            $t->string('status')->nullable();
            $t->decimal('total', 12, 2);
            $t->string('lavidya_ref', 64)->nullable();
            $t->string('lavidya_heard', 32)->nullable();
            $t->string('lavidya_source', 32)->nullable();
            $t->timestamps();
        });
        if (! Schema::hasTable('lavidya_visits')) {
            Schema::create('lavidya_visits', function (Blueprint $t) {
                $t->id();
                $t->string('ref', 64);
                $t->date('day');
                $t->unsignedInteger('visits')->default(0);
                $t->unique(['ref', 'day']);
            });
        }
        config([
            'lavidya.key' => 'test-key',
            'lavidya.order_model' => LavidyaTestOrder::class,
            'lavidya.ref_column' => 'lavidya_ref',
            'lavidya.heard_column' => 'lavidya_heard',
            'lavidya.heard_sources' => ['facebook', 'instagram', 'tiktok', 'youtube', 'google', 'ai', 'friend', 'other'],
            'lavidya.source_column' => 'lavidya_source',
            'lavidya.source_cookie' => 'lavidya_src',
            'lavidya.source_cookie_days' => 30,
            'lavidya.sources' => $this->packageConfig()['sources'],
            'lavidya.total_column' => 'total',
            'lavidya.total_scale' => 100,
            'lavidya.status_column' => 'status',
            'lavidya.counted_statuses' => [],
        ]);
        $mine = [
            Route::middleware('web')->get('/lavidya-test-landing', fn () => 'ok'),
            Route::middleware('web')->get('/lavidya-test-redirect', fn () => redirect('/lavidya-test-landing')),
            Route::middleware('web')->get('/lavidya-test-json', fn () => ['ok' => true]),
            Route::middleware('web')->get('/lavidya-test-cached', fn () => response('ok')->header('Cache-Control', 'public, max-age=0, s-maxage=300')),
            Route::middleware('web')->post('/lavidya-test-checkout', fn (Request $r) => LavidyaTestOrder::create($r->only('status', 'total'))),
        ];
        // first in line, so the app's own catch-all route (a single-page storefront's, say) can't answer them
        $routes = new RouteCollection;
        foreach ([...$mine, ...array_filter(Route::getRoutes()->getRoutes(), fn ($r) => ! in_array($r, $mine, true))] as $route) {
            $routes->add($route);
        }
        Route::setRoutes($routes);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('lavidya_test_orders');
        parent::tearDown();
    }

    /** The package's own config/lavidya.php, as shipped (the app's published copy may differ). */
    private function packageConfig(): array
    {
        return require dirname((new \ReflectionClass(LavidyaServiceProvider::class))->getFileName()).'/../config/lavidya.php';
    }

    /** Where a page visit to this shop (localhost) came from, by Lavidya's rules. */
    private function arrival(string $uri, ?string $referer = null): ?string
    {
        $request = Request::create('http://localhost'.$uri);
        if ($referer !== null) {
            $request->headers->set('Referer', $referer);
        }

        return Lavidya::arrival($request);
    }

    private function visitsFrom(string $source): int
    {
        return (int) DB::table('lavidya_visits')->where('ref', 'from:'.$source)->sum('visits');
    }

    public function test_a_tagged_visit_and_order_reach_the_feed(): void
    {
        $this->withHeader('User-Agent', self::UA);

        // the visit: cookie kept, counted once per day
        $this->get('/lavidya-test-landing?ref=mk-abc123-ig')->assertOk()->assertPlainCookie('lavidya_ref', 'mk-abc123-ig');
        $seen = now()->toDateString().'|mk-abc123-ig';
        $this->withUnencryptedCookies(['lavidya_ref' => 'mk-abc123-ig', 'lavidya_seen' => $seen])->get('/lavidya-test-landing?ref=mk-abc123-ig')->assertOk();
        $this->assertSame(1, (int) DB::table('lavidya_visits')->where('ref', 'mk-abc123-ig')->sum('visits'));

        // a bot and a link preview are not counted
        $this->withHeader('User-Agent', 'Mozilla/5.0 (compatible; Googlebot/2.1)')->get('/lavidya-test-landing?ref=mk-bot')->assertCookieMissing('lavidya_ref');
        $this->withHeader('User-Agent', 'facebookexternalhit/1.1')->get('/lavidya-test-landing?ref=mk-bot')->assertCookieMissing('lavidya_ref')
            ->assertHeader('X-LiteSpeed-Cache-Control', 'no-cache'); // a link preview's copy is never cached for the shoppers who click next
        $this->assertStringContainsString('no-store', $this->withHeader('User-Agent', self::UA)->get('/lavidya-test-landing?ref=mk-abc123-ig')->headers->get('Cache-Control'));
        $this->assertSame(0, DB::table('lavidya_visits')->where('ref', 'mk-bot')->count());

        // orders: tagged (stamped from the cookie), cancelled (not counted), untagged (only in the whole-shop rows)
        $this->withHeader('User-Agent', self::UA)->withUnencryptedCookies(['lavidya_ref' => 'mk-abc123-ig'])->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '199.99'])->assertJsonPath('lavidya_ref', 'mk-abc123-ig');
        $this->withUnencryptedCookies(['lavidya_ref' => 'mk-abc123-ig'])->post('/lavidya-test-checkout', ['status' => 'Cancelled', 'total' => '80'])->assertCreated();
        $this->unencryptedCookies = []; // a shopper who never clicked a Lavidya link
        $this->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '100'])->assertJsonPath('lavidya_ref', null);

        // the feed
        $this->getJson('/lavidya/results')->assertUnauthorized();
        $this->getJson('/lavidya/results', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $feed = $this->getJson('/lavidya/results', ['Authorization' => 'Bearer test-key'])->assertOk()->json();
        $rows = collect($feed)->keyBy('ref');
        $this->assertSame(['ref' => 'mk-abc123-ig', 'visits' => 1, 'orders' => 1, 'revenue' => 19999], $rows['mk-abc123-ig']);
        $this->assertSame(2, $rows['all:'.now()->format('Y-m')]['orders']);
        $this->assertSame(29999, $rows['all:'.now()->format('Y-m')]['revenue']);
        $this->assertSame(2, $rows['all']['orders']);
        $this->assertCount(13, $rows->keys()->filter(fn ($k) => preg_match('/^all:\d{4}-\d{2}$/', $k)));

        config(['lavidya.key' => null]);
        $this->getJson('/lavidya/results', ['Authorization' => 'Bearer test-key'])->assertNotFound();
    }

    public function test_the_heard_answer_is_asked_kept_and_reported(): void
    {
        // the field: an optional, labelled select in the app's language
        app()->setLocale('en');
        $this->blade('<x-lavidya::heard class="form-select" />')
            ->assertSee('<label for="lavidya_heard"', false)
            ->assertSee('<select id="lavidya_heard" name="lavidya_heard" class="form-select">', false)
            ->assertSee('How did you hear about us?')->assertSee('<option value="">Prefer not to say</option>', false)
            ->assertSee('<option value="instagram" >Instagram</option>', false)
            ->assertDontSee('required');
        app()->setLocale('ar');
        $this->blade('<x-lavidya::heard selected="tiktok" />')->assertSee('كيف عرفت بنا؟')->assertSee('أفضّل عدم الإجابة')
            ->assertSee('<option value="tiktok" selected>تيك توك</option>', false);
        app()->setLocale('en');

        // kept from the checkout's request, lower case; anything else is null
        $this->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '50', 'lavidya_heard' => ' Instagram '])->assertJsonPath('lavidya_heard', 'instagram');
        $this->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '40', 'lavidya_heard' => 'myspace'])->assertJsonPath('lavidya_heard', null);
        $this->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '30'])->assertJsonPath('lavidya_heard', null);
        // a tagged order keeps its answer, but its post has it in the feed already
        $this->withUnencryptedCookies(['lavidya_ref' => 'mk-abc123-ig'])->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '20', 'lavidya_heard' => 'facebook'])
            ->assertJsonPath('lavidya_heard', 'facebook')->assertJsonPath('lavidya_ref', 'mk-abc123-ig');
        $this->unencryptedCookies = [];
        // a cancelled order isn't counted
        $this->post('/lavidya-test-checkout', ['status' => 'cancelled', 'total' => '10', 'lavidya_heard' => 'tiktok'])->assertJsonPath('lavidya_heard', 'tiktok');

        // set by hand: a valid answer wins over the request's, a wrong one is null
        $this->app->instance('request', Request::create('/checkout', 'POST', ['lavidya_heard' => 'google']));
        $this->assertSame('friend', LavidyaTestOrder::create(['status' => 'placed', 'total' => '25.50', 'lavidya_heard' => 'Friend'])->lavidya_heard);
        $this->app->instance('request', Request::create('/'));
        $this->assertNull(LavidyaTestOrder::create(['status' => 'placed', 'total' => '1', 'lavidya_heard' => 'billboard'])->lavidya_heard);
        $lastMonth = now()->startOfMonth()->subMonthNoOverflow()->addDays(3);
        LavidyaTestOrder::create(['status' => 'placed', 'total' => '70', 'lavidya_heard' => 'google', 'created_at' => $lastMonth, 'updated_at' => $lastMonth]);
        $later = LavidyaTestOrder::create(['status' => 'placed', 'total' => '5']);
        $later->update(['lavidya_heard' => 'YouTube']);
        $this->assertSame('youtube', $later->fresh()->lavidya_heard);

        $rows = collect($this->getJson('/lavidya/results', ['Authorization' => 'Bearer test-key'])->assertOk()->json())->keyBy('ref');
        $month = now()->format('Y-m');
        $this->assertSame(['ref' => "all:heard:instagram:{$month}", 'visits' => 0, 'orders' => 1, 'revenue' => 5000], $rows["all:heard:instagram:{$month}"]);
        $this->assertSame(['ref' => "all:heard:friend:{$month}", 'visits' => 0, 'orders' => 1, 'revenue' => 2550], $rows["all:heard:friend:{$month}"]);
        $this->assertSame(['ref' => "all:heard:youtube:{$month}", 'visits' => 0, 'orders' => 1, 'revenue' => 500], $rows["all:heard:youtube:{$month}"]);
        $this->assertSame(7000, $rows['all:heard:google:'.$lastMonth->format('Y-m')]['revenue']);
        $heard = $rows->keys()->filter(fn ($k) => str_starts_with($k, 'all:heard:'))->sort()->values()->all();
        $this->assertSame(['all:heard:friend:'.$month, 'all:heard:google:'.$lastMonth->format('Y-m'), "all:heard:instagram:{$month}", "all:heard:youtube:{$month}"], $heard); // no tagged (facebook), cancelled (tiktok) or empty rows
        $this->assertSame(7, $rows['all:'.$month]['orders']); // the whole-shop month still counts every counted order
        $this->assertCount(13, $rows->keys()->filter(fn ($k) => preg_match('/^all:\d{4}-\d{2}$/', $k)));

        // "ChatGPT, Gemini or another AI assistant" is one of the package's answers, in both languages
        $this->assertContains('ai', $this->packageConfig()['heard_sources']);
        $this->assertSame('ChatGPT, Gemini or another AI assistant', Lavidya::heardOptions('en')['ai']);
        $this->assertSame('ChatGPT أو Gemini أو مساعد ذكاء اصطناعي آخر', Lavidya::heardOptions('ar')['ai']);
    }

    public function test_where_a_visitor_came_from_is_told_by_click_id_then_utm_source_then_referer(): void
    {
        // 1. ad click ids, before anything else
        $this->assertSame('google-ads', $this->arrival('/?gclid=abc', 'https://www.facebook.com/'));
        $this->assertSame('google-ads', $this->arrival('/?gbraid=abc'));
        $this->assertSame('google-ads', $this->arrival('/?wbraid=abc&utm_source=bing'));
        $this->assertSame('facebook', $this->arrival('/?fbclid=abc', 'https://l.instagram.com/'));
        $this->assertSame('tiktok', $this->arrival('/?ttclid=abc'));

        // 2. utm_source, by its host or its name
        foreach ([
            'chatgpt.com' => 'chatgpt', 'openai' => 'chatgpt', 'ChatGPT' => 'chatgpt', 'gemini' => 'gemini', 'gemini.google.com' => 'gemini',
            'perplexity' => 'perplexity', 'perplexity.ai' => 'perplexity', 'copilot' => 'copilot', 'claude' => 'claude', 'claude.ai' => 'claude',
            'google' => 'google', 'bing' => 'bing', 'facebook' => 'facebook', 'fb' => 'facebook', 'l.facebook.com' => 'facebook',
            'instagram' => 'instagram', 'ig' => 'instagram', 'IG_story' => 'instagram', 'tiktok' => 'tiktok', 'youtube' => 'youtube',
        ] as $utm => $source) {
            $this->assertSame($source, $this->arrival('/?utm_source='.urlencode($utm), 'https://example.org/'), "utm_source={$utm}");
        }
        $this->assertSame('google', $this->arrival('/?utm_source=newsletter', 'https://www.google.com/')); // a utm_source it doesn't know: the Referer tells
        $this->assertSame('direct', $this->arrival('/?utm_source=newsletter'));

        // 3. the Referer's host: Gemini before Google, Google's search hosts only, the site itself is no arrival
        foreach ([
            'https://gemini.google.com/app' => 'gemini', 'https://bard.google.com/' => 'gemini',
            'https://www.google.com/' => 'google', 'https://google.com/search?q=x' => 'google', 'https://www.google.com.eg/' => 'google', 'https://www.google.co.uk/' => 'google',
            'android-app://com.google.android.googlequicksearchbox/' => 'google', 'https://mail.google.com/' => 'other', 'https://docs.google.com/' => 'other',
            'https://www.bing.com/' => 'bing', 'https://bing.com/' => 'bing',
            'https://chatgpt.com/' => 'chatgpt', 'https://chat.openai.com/' => 'chatgpt', 'https://www.perplexity.ai/' => 'perplexity', 'https://perplexity.ai/' => 'perplexity',
            'https://copilot.microsoft.com/' => 'copilot', 'https://claude.ai/' => 'claude',
            'https://www.facebook.com/' => 'facebook', 'https://facebook.com/' => 'facebook', 'https://m.facebook.com/' => 'facebook', 'https://l.facebook.com/' => 'facebook', 'https://lm.facebook.com/l.php' => 'facebook',
            'https://www.instagram.com/' => 'instagram', 'https://l.instagram.com/' => 'instagram',
            'https://www.tiktok.com/' => 'tiktok', 'https://www.youtube.com/' => 'youtube', 'https://m.youtube.com/' => 'youtube', 'https://youtu.be/x' => 'youtube',
            'https://example.org/' => 'other', 'https://notgoogle.com/' => 'other', 'https://facebook.com.example.org/' => 'other',
        ] as $referer => $source) {
            $this->assertSame($source, $this->arrival('/', $referer), $referer);
        }
        $this->assertSame('direct', $this->arrival('/'));
        $this->assertNull($this->arrival('/shop', 'http://localhost/cart'));
        $this->assertNull($this->arrival('/shop', 'https://www.localhost/'));

        // a host of the shop's own (config sources), checked in order
        config(['lavidya.sources' => ['news.example.org' => 'newsletter', ...config('lavidya.sources')]]);
        $this->assertSame('newsletter', $this->arrival('/', 'https://news.example.org/issue-3'));
        $this->assertSame('newsletter', $this->arrival('/?utm_source=newsletter'));
        $this->assertContains('newsletter', Lavidya::sources());
    }

    public function test_the_first_source_is_kept_and_each_is_counted_once_a_day(): void
    {
        $this->withHeader('User-Agent', self::UA);
        $today = now()->toDateString();

        // a first visit from Google: kept 30 days, one visit
        $response = $this->get('/lavidya-test-landing', ['Referer' => 'https://www.google.com/'])->assertOk()->assertPlainCookie('lavidya_src', 'google');
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === 'lavidya_src')->getExpiresTime(), 5);
        $this->assertSame(1, $this->visitsFrom('google'));
        // the same day again: not counted twice
        $this->withUnencryptedCookies(['lavidya_src' => 'google', 'lavidya_seen' => "{$today}|from:google"])->get('/lavidya-test-landing', ['Referer' => 'https://www.google.com/'])->assertCookieMissing('lavidya_src');
        $this->assertSame(1, $this->visitsFrom('google'));

        // back from ChatGPT, then typed in: each counted, the first source kept (direct never replaces it)
        $this->get('/lavidya-test-landing?utm_source=chatgpt.com', ['Referer' => 'https://chatgpt.com/'])->assertOk()->assertCookieMissing('lavidya_src');
        $this->get('/lavidya-test-landing')->assertOk()->assertCookieMissing('lavidya_src');
        $this->assertSame([1, 1], [$this->visitsFrom('chatgpt'), $this->visitsFrom('direct')]);

        // moving between the shop's own pages: no visit, the cookie as it is
        $this->get('/lavidya-test-landing', ['Referer' => url('/lavidya-test-landing')])->assertOk()->assertCookieMissing('lavidya_src');
        $this->unencryptedCookies = [];
        $this->get('/lavidya-test-landing', ['Referer' => url('/')])->assertOk()->assertCookieMissing('lavidya_src');
        $this->assertSame(3, (int) DB::table('lavidya_visits')->sum('visits'));

        // no source yet (or one it doesn't know): this one is kept, a direct one too
        $this->withUnencryptedCookies(['lavidya_src' => 'myspace'])->get('/lavidya-test-landing', ['Referer' => 'https://www.bing.com/'])->assertPlainCookie('lavidya_src', 'bing');
        $this->unencryptedCookies = [];
        $this->get('/lavidya-test-landing')->assertPlainCookie('lavidya_src', 'direct');

        // a post's link is its post's alone: no source, no from: visit
        $this->get('/lavidya-test-landing?ref=mk-abc123-ig', ['Referer' => 'https://l.instagram.com/'])->assertPlainCookie('lavidya_ref', 'mk-abc123-ig')->assertCookieMissing('lavidya_src');
        $this->assertSame(0, $this->visitsFrom('instagram'));

        // not a page visit: a bot, a prefetch, a script's request, an image, a redirect, JSON, a POST
        $this->get('/lavidya-test-landing', ['Referer' => 'https://www.youtube.com/', 'User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'])->assertCookieMissing('lavidya_src');
        $this->get('/lavidya-test-landing', ['Referer' => 'https://www.youtube.com/', 'Sec-Purpose' => 'prefetch'])->assertCookieMissing('lavidya_src');
        $this->get('/lavidya-test-landing', ['Referer' => 'https://www.youtube.com/', 'X-Requested-With' => 'XMLHttpRequest'])->assertCookieMissing('lavidya_src');
        $this->get('/lavidya-test-landing', ['Referer' => 'https://www.youtube.com/', 'Sec-Fetch-Dest' => 'image', 'Sec-Fetch-Mode' => 'no-cors'])->assertCookieMissing('lavidya_src');
        $this->get('/lavidya-test-redirect', ['Referer' => 'https://www.youtube.com/'])->assertRedirect()->assertCookieMissing('lavidya_src');
        $this->get('/lavidya-test-json', ['Referer' => 'https://www.youtube.com/'])->assertOk()->assertCookieMissing('lavidya_src');
        // a page a shared cache may keep: no cookie at all (the cache would hand it to every visitor)
        $this->get('/lavidya-test-cached', ['Referer' => 'https://www.youtube.com/'])->assertOk()->assertCookieMissing('lavidya_src')->assertCookieMissing('lavidya_seen');
        $this->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '1'], ['Referer' => 'https://www.youtube.com/'])->assertCookieMissing('lavidya_src');
        $this->assertSame(0, $this->visitsFrom('youtube'));
        // a browser's navigation (Sec-Fetch headers) is one
        $this->get('/lavidya-test-landing', ['Referer' => 'https://www.youtube.com/', 'Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Mode' => 'navigate'])->assertPlainCookie('lavidya_src', 'youtube');
        $this->assertSame(1, $this->visitsFrom('youtube'));
    }

    public function test_a_cached_page_tells_where_its_visitor_came_from(): void
    {
        $this->withHeader('User-Agent', self::UA)->withCredentials();
        $today = now()->toDateString();
        $arrive = fn (string $path, string $referrer = '') => $this->postJson('/lavidya/arrival', ['url' => url($path), 'referrer' => $referrer])->assertNoContent();

        // the page's address and its document.referrer, by the middleware's rules: first source kept, counted once a day
        $this->assertStringContainsString('no-store', $arrive('/shop?utm_source=chatgpt.com')->assertPlainCookie('lavidya_src', 'chatgpt')->headers->get('Cache-Control'));
        $this->assertSame(1, $this->visitsFrom('chatgpt'));
        $this->withUnencryptedCookies(['lavidya_src' => 'chatgpt', 'lavidya_seen' => "{$today}|from:chatgpt"]);
        $arrive('/shop?utm_source=chatgpt.com')->assertCookieMissing('lavidya_src');
        $arrive('/', 'https://www.google.com/')->assertCookieMissing('lavidya_src');
        $arrive('/', 'https://gemini.google.com/app')->assertCookieMissing('lavidya_src');
        $this->assertSame([1, 1, 1], [$this->visitsFrom('chatgpt'), $this->visitsFrom('google'), $this->visitsFrom('gemini')]);
        $this->unencryptedCookies = [];
        $arrive('/', '')->assertPlainCookie('lavidya_src', 'direct');
        $arrive('/?gclid=abc')->assertPlainCookie('lavidya_src', 'google-ads');

        // no arrival: a link from the site itself, a post's link (the middleware counted it), a bot, nothing sent
        $arrive('/shop', url('/'))->assertCookieMissing('lavidya_src');
        $arrive('/shop?ref=mk-abc123-ig', 'https://l.instagram.com/')->assertCookieMissing('lavidya_src');
        $this->postJson('/lavidya/arrival', ['url' => url('/'), 'referrer' => 'https://www.youtube.com/'], ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'])->assertNoContent()->assertCookieMissing('lavidya_src');
        $this->postJson('/lavidya/arrival', [])->assertNoContent()->assertCookieMissing('lavidya_src');
        $this->assertSame([0, 0], [$this->visitsFrom('instagram'), $this->visitsFrom('youtube')]);
        $this->assertSame(0, (int) DB::table('lavidya_visits')->where('ref', 'mk-abc123-ig')->count());
    }

    public function test_the_source_is_stamped_on_orders_without_a_ref_and_reported(): void
    {
        $this->withHeader('User-Agent', self::UA);
        $month = now()->format('Y-m');
        $lastMonth = now()->startOfMonth()->subMonthNoOverflow()->addDays(3);

        // visits: two from ChatGPT today (two shoppers), three from Bing last month
        $this->get('/lavidya-test-landing?utm_source=chatgpt.com')->assertPlainCookie('lavidya_src', 'chatgpt');
        $this->get('/lavidya-test-landing', ['Referer' => 'https://chatgpt.com/'])->assertPlainCookie('lavidya_src', 'chatgpt');
        DB::table('lavidya_visits')->insert(['ref' => 'from:bing', 'day' => $lastMonth->toDateString(), 'visits' => 3]);

        // orders: the source cookie is kept on an order without a ref
        $this->withUnencryptedCookies(['lavidya_src' => 'chatgpt'])->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '120'])
            ->assertJsonPath('lavidya_source', 'chatgpt')->assertJsonPath('lavidya_ref', null);
        // an order with a post's ref is that post's: no source
        $this->withUnencryptedCookies(['lavidya_src' => 'chatgpt', 'lavidya_ref' => 'mk-abc123-ig'])->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '60'])
            ->assertJsonPath('lavidya_source', null)->assertJsonPath('lavidya_ref', 'mk-abc123-ig');
        $this->unencryptedCookies = [];
        // a source it doesn't know is no source; a cancelled order isn't counted
        $this->withUnencryptedCookies(['lavidya_src' => 'myspace'])->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '5'])->assertJsonPath('lavidya_source', null);
        $this->withUnencryptedCookies(['lavidya_src' => 'chatgpt'])->post('/lavidya-test-checkout', ['status' => 'cancelled', 'total' => '999'])->assertJsonPath('lavidya_source', 'chatgpt');
        // with a heard answer: Google's order is Google's, a direct one is the answer's
        $this->withUnencryptedCookies(['lavidya_src' => 'google'])->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '30', 'lavidya_heard' => 'friend'])
            ->assertJsonPath('lavidya_source', 'google')->assertJsonPath('lavidya_heard', 'friend');
        $this->withUnencryptedCookies(['lavidya_src' => 'direct'])->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '40', 'lavidya_heard' => 'instagram'])
            ->assertJsonPath('lavidya_source', 'direct');
        $this->unencryptedCookies = [];
        // set by hand: kept in lower case when known, else null
        $this->app->instance('request', Request::create('/'));
        $this->assertSame('claude', LavidyaTestOrder::create(['status' => 'placed', 'total' => '10', 'lavidya_source' => 'Claude'])->lavidya_source);
        $this->assertNull(LavidyaTestOrder::create(['status' => 'placed', 'total' => '10', 'lavidya_source' => 'myspace'])->lavidya_source);
        LavidyaTestOrder::create(['status' => 'placed', 'total' => '70', 'lavidya_source' => 'bing', 'created_at' => $lastMonth, 'updated_at' => $lastMonth]);

        $rows = collect($this->getJson('/lavidya/results', ['Authorization' => 'Bearer test-key'])->assertOk()->json())->keyBy('ref');
        $this->assertSame(['ref' => "all:from:chatgpt:{$month}", 'visits' => 2, 'orders' => 1, 'revenue' => 12000], $rows["all:from:chatgpt:{$month}"]);
        $this->assertSame(['ref' => "all:from:google:{$month}", 'visits' => 0, 'orders' => 1, 'revenue' => 3000], $rows["all:from:google:{$month}"]);
        $this->assertSame(['ref' => "all:from:direct:{$month}", 'visits' => 0, 'orders' => 1, 'revenue' => 4000], $rows["all:from:direct:{$month}"]);
        $this->assertSame(['ref' => "all:from:claude:{$month}", 'visits' => 0, 'orders' => 1, 'revenue' => 1000], $rows["all:from:claude:{$month}"]);
        $this->assertSame(['ref' => 'all:from:bing:'.$lastMonth->format('Y-m'), 'visits' => 3, 'orders' => 1, 'revenue' => 7000], $rows['all:from:bing:'.$lastMonth->format('Y-m')]);
        $from = $rows->keys()->filter(fn ($k) => str_starts_with($k, 'all:from:'))->sort()->values()->all();
        $this->assertSame(['all:from:bing:'.$lastMonth->format('Y-m'), "all:from:chatgpt:{$month}", "all:from:claude:{$month}", "all:from:direct:{$month}", "all:from:google:{$month}"], $from); // no all-zero rows
        // the heard rows: Google's order isn't counted twice, the direct one is
        $this->assertSame(['ref' => "all:heard:instagram:{$month}", 'visits' => 0, 'orders' => 1, 'revenue' => 4000], $rows["all:heard:instagram:{$month}"]);
        $this->assertArrayNotHasKey("all:heard:friend:{$month}", $rows->all());
        // the post's row has its order only; no from: visit is ever a ref of its own (Lavidya would take it for a post)
        $this->assertSame(['ref' => 'mk-abc123-ig', 'visits' => 0, 'orders' => 1, 'revenue' => 6000], $rows['mk-abc123-ig']);
        $this->assertSame([], $rows->keys()->reject(fn ($k) => str_starts_with($k, 'all') || Lavidya::tag($k) === $k)->values()->all());

        // without the 1.2 column: orders are placed as before, the feed has the visits, the heard rows count every untagged order
        config(['lavidya.source_column' => 'lavidya_source_missing']);
        $this->withUnencryptedCookies(['lavidya_src' => 'chatgpt'])->post('/lavidya-test-checkout', ['status' => 'placed', 'total' => '15'])->assertCreated()->assertJsonMissingPath('lavidya_source_missing');
        $this->unencryptedCookies = [];
        $rows = collect($this->getJson('/lavidya/results', ['Authorization' => 'Bearer test-key'])->assertOk()->json())->keyBy('ref');
        $this->assertSame(['ref' => "all:from:chatgpt:{$month}", 'visits' => 2, 'orders' => 0, 'revenue' => 0], $rows["all:from:chatgpt:{$month}"]);
        $this->assertSame(1, $rows["all:heard:friend:{$month}"]['orders']);
        $this->assertArrayNotHasKey("all:from:google:{$month}", $rows->all());
    }
}

class LavidyaTestOrder extends Model
{
    use TracksLavidyaRef;

    protected $table = 'lavidya_test_orders';

    protected $guarded = [];
}
