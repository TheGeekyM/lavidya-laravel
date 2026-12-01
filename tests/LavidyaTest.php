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
            'lavidya.heard_sources' => ['facebook', 'instagram', 'tiktok', 'youtube', 'google', 'friend', 'other'],
            'lavidya.total_column' => 'total',
            'lavidya.total_scale' => 100,
            'lavidya.status_column' => 'status',
            'lavidya.counted_statuses' => [],
        ]);
        $mine = [
            Route::middleware('web')->get('/lavidya-test-landing', fn () => 'ok'),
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
    }
}

class LavidyaTestOrder extends Model
{
    use TracksLavidyaRef;

    protected $table = 'lavidya_test_orders';

    protected $guarded = [];
}
