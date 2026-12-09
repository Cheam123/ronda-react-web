<?php

namespace Tests\Feature;

use App\Models\Leads;
use App\Models\Product;
use App\Models\ProductKnowledge;
use App\Models\ProductSuggestion;
use App\Models\RecommendationFeedback;
use App\Models\SuggestionVersion;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Recommendation\ProductCheck;
use App\Services\Recommendation\ProductSuggestions;
use App\Services\Recommendation\SuggestionPerformance;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/** Admin > Product suggestions, view only: the funnel, purchases, versions recorded by themselves and the offline check. */
class ProductSuggestionAdminTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private User $rep;
    private Leads $lead;
    private Product $milk;
    private Product $syrup;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Product::query()->update(['is_active' => false]);
        SuggestionVersion::forget();

        $this->admin = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_ADMIN, 'status' => 1]));
        $this->rep   = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_USER, 'status' => 1]));
        $this->lead  = Leads::create(['name' => 'Kopi Co', 'business_name' => 'Kopi Co', 'belong_to' => $this->rep->id, 'assign_to' => $this->rep->id, 'business_category' => 2]);

        $product     = fn (string $name) => tap(Product::create([
            'sku' => 'ADM-' . strtoupper(substr(md5($name . uniqid()), 0, 8)), 'name' => $name, 'category' => 'Dairy & Alt', 'unit' => 'litre',
            'unit_price' => 10, 'is_halal' => true, 'is_active' => true,
        ]), fn (Product $made) => ProductKnowledge::create([
            'product_id' => $made->id, 'source' => 'catalogue',
            'knowledge'  => ['drinks' => [], 'other_uses' => [], 'outlet_types' => [2], 'customer_groups' => ['office']],
        ]));
        $this->milk  = $product('Admin Milk');
        $this->syrup = $product('Admin Syrup');
    }

    private function show(Product $product, ?Carbon $at = null): ProductSuggestion
    {
        $at ??= Carbon::now();

        return ProductSuggestion::create([
            'lead_id' => $this->lead->id, 'product_id' => $product->id, 'suggestion_version_id' => SuggestionVersion::current()->id,
            'score' => 0.8, 'rank' => 1, 'parts' => ['type' => 1], 'reasons' => [], 'inputs' => [],
            'first_shown_at' => $at, 'last_shown_at' => $at,
        ]);
    }

    private function answer(Product $product, string $status, ?string $reason = null, ?Carbon $at = null): void
    {
        Carbon::setTestNow($at);
        app(ProductSuggestions::class)->answer($this->lead, $this->rep, ['product_id' => $product->id, 'status' => $status, 'reason' => $reason]);
        Carbon::setTestNow();
    }

    public function test_the_funnel_counts_pitches_interest_and_both_kinds_of_purchase(): void
    {
        $milkShown  = $this->show($this->milk, Carbon::now()->subDays(40));
        $this->show($this->syrup, Carbon::now()->subDays(40));

        // Milk: interested, then ordered from the card's button.
        $this->answer($this->milk, 'interested', at: Carbon::now()->subDays(40));
        app(OrderService::class)->record($this->lead, $this->rep, [['product_id' => $this->milk->id, 'quantity' => 4, 'suggested' => true, 'suggestion_id' => $milkShown->id]], Carbon::now()->subDays(35)->toDateString());

        // Syrup: not interested, but ordered anyway 10 days after the pitch: inside the 30-day window.
        $this->answer($this->syrup, 'not_interested', 'too_expensive', Carbon::now()->subDays(40));
        app(OrderService::class)->record($this->lead, $this->rep, [['product_id' => $this->syrup->id, 'quantity' => 1]], Carbon::now()->subDays(30)->toDateString());

        $totals = app(SuggestionPerformance::class)->report()['totals'];

        $this->assertSame(2, $totals['suggested']);
        $this->assertSame(2, $totals['pitched']);
        $this->assertSame(1, $totals['interested']);
        $this->assertSame(2, $totals['purchased']);
        $this->assertSame(1, $totals['direct'], 'one from the order button, one inside the window');
        $this->assertSame(1.0, $totals['pitch_rate']);
        $this->assertSame(0.5, $totals['interest_rate']);
        $this->assertSame(1.0, $totals['conversion']);
    }

    public function test_a_recent_pitch_is_not_yet_a_miss_and_follow_up_or_not_applicable_is_not_a_pitch(): void
    {
        $third = Product::create(['sku' => 'ADM-THIRD-' . uniqid(), 'name' => 'Admin Third', 'unit' => 'kg', 'unit_price' => 5, 'is_active' => true]);
        $this->show($this->milk);
        $this->show($this->syrup);
        $this->show($third);

        $this->answer($this->milk, 'interested');
        $this->answer($this->syrup, 'follow_up');
        $this->answer($third, 'not_applicable');

        $totals = app(SuggestionPerformance::class)->report()['totals'];

        $this->assertSame(3, $totals['answered']);
        $this->assertSame(1, $totals['pitched']);
        $this->assertSame(1, $totals['follow_up']);
        $this->assertSame(1, $totals['not_applicable']);
        $this->assertSame(0.333, $totals['not_applicable_rate']);
        $this->assertSame(1, $totals['waiting']);
        $this->assertNull($totals['conversion'], 'no pitch has had its 30 days yet');
    }

    public function test_repeated_price_turn_downs_are_flagged_for_the_admin(): void
    {
        foreach (range(1, 5) as $i) {
            $this->lead = Leads::create(['name' => "Outlet {$i}", 'belong_to' => $this->rep->id, 'business_category' => 2]);
            $this->show($this->syrup);
            $this->answer($this->syrup, 'not_interested', 'too_expensive');
        }

        $improve = app(SuggestionPerformance::class)->report()['improve'];

        $this->assertSame('Often too expensive', $improve[0]['title']);
        $this->assertSame('Admin Syrup', $improve[0]['name']);
        $this->assertStringContainsString('100% of turn-downs say it is too expensive', $improve[0]['detail']);
    }

    public function test_a_new_version_is_recorded_by_itself_when_the_settings_in_config_change(): void
    {
        $first = SuggestionVersion::current();
        $this->assertSame($first->id, SuggestionVersion::current()->id, 'the same settings keep the same version');
        $this->assertSame($first->id, $this->show($this->milk)->suggestion_version_id);

        config(['ife.recommendation.products.weights' => ['match' => 50, 'type' => 10, 'customers' => 15, 'area' => 15]]);
        SuggestionVersion::forget();
        $second = SuggestionVersion::current();

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('The settings in config changed', $second->note);
        $this->assertSame(50.0, (float) $second->setting('weights')['match']);
        // New suggestions name the new version; the old ones keep theirs.
        $this->assertSame($second->id, $this->show($this->syrup)->suggestion_version_id);
    }

    public function test_the_admin_pages_open_and_the_check_runs(): void
    {
        config(['ife.recommendation.products.check_path' => sys_get_temp_dir() . '/ronda-products-check-' . uniqid() . '.json']);

        $this->withoutVite()->actingAs($this->admin)->get(route('product.suggestions'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Products/Suggestions')->where('check', null)->has('report.totals')->has('report.by_category'));

        $this->actingAs($this->admin)->post(route('product.suggestions.check'))->assertRedirect();

        $this->withoutVite()->actingAs($this->admin)->get(route('product.suggestions'))
            ->assertInertia(fn ($page) => $page->has('check.engine.precision')->has('check.popularity.recall'));

        // View only: the settings page and its routes are gone, and so are the drinks pages.
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('product.suggestions.settings'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('product.suggestions.save'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('recipe.index'));
        $this->actingAs($this->admin)->get('/recipe')->assertNotFound();

        @unlink(config('ife.recommendation.products.check_path'));
    }

    public function test_the_check_scores_suggestions_against_popular_and_random_picks(): void
    {
        // Three outlets that each order milk, syrup and a third product; the check hides a quarter (one) of each.
        $beans = Product::create(['sku' => 'ADM-BEANS-' . uniqid(), 'name' => 'Admin Beans', 'category' => 'Coffee Beans', 'unit' => 'kg', 'unit_price' => 90, 'is_halal' => true, 'is_active' => true]);
        ProductKnowledge::create(['product_id' => $beans->id, 'source' => 'catalogue', 'knowledge' => ['outlet_types' => [2]]]);
        $leads = [];
        foreach (range(1, 3) as $i) {
            $lead    = Leads::create(['name' => "Check {$i}", 'belong_to' => $this->rep->id, 'business_category' => 2, 'main_customers' => ['office']]);
            $leads[] = $lead;
            app(OrderService::class)->record($lead, $this->rep, [
                ['product_id' => $this->milk->id, 'quantity' => 1], ['product_id' => $this->syrup->id, 'quantity' => 1], ['product_id' => $beans->id, 'quantity' => 1],
            ]);
        }

        $result = app(ProductCheck::class)->run($leads);

        $this->assertSame(3, $result['outlets']);
        $this->assertSame(5, $result['k']);
        foreach (['engine', 'no_match', 'popularity', 'random'] as $picks) {
            $this->assertGreaterThanOrEqual(0, $result[$picks]['precision']);
            $this->assertLessThanOrEqual(1, $result[$picks]['recall']);
        }
        // Every outlet orders the same three, so the most popular pick always holds the hidden one.
        $this->assertSame(1.0, $result['popularity']['recall']);
        // The same products are hidden every run.
        $this->assertSame(ProductCheck::hide($leads[0]->id, [1, 2, 3, 4]), ProductCheck::hide($leads[0]->id, [1, 2, 3, 4]));
    }
}
