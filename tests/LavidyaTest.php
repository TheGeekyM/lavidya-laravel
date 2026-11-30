<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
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
            'lavidya.total_column' => 'total',
            'lavidya.status_column' => 'status',
            'lavidya.counted_statuses' => [],
        ]);
        Route::middleware('web')->get('/lavidya-test-landing', fn () => 'ok');
        Route::middleware('web')->post('/lavidya-test-checkout', fn (Request $r) => LavidyaTestOrder::create($r->only('status', 'total')));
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
        $this->assertCount(13, $rows->keys()->filter(fn ($k) => str_starts_with($k, 'all:')));

        config(['lavidya.key' => null]);
        $this->getJson('/lavidya/results', ['Authorization' => 'Bearer test-key'])->assertNotFound();
    }
}

class LavidyaTestOrder extends Model
{
    use TracksLavidyaRef;

    protected $table = 'lavidya_test_orders';

    protected $guarded = [];
}
