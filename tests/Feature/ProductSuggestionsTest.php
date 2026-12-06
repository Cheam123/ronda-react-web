<?php

namespace Tests\Feature;

use App\Models\Leads;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\RecommendationFeedback;
use App\Models\SuggestionVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Product suggestions through the real web and app routes: what they read, who sees them and what an answer does. */
class ProductSuggestionsTest extends TestCase
{
    use DatabaseTransactions;

    private User $rep;
    private User $otherRep;
    private Leads $lead;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        SuggestionVersion::forget();

        // Only this test's drinks and products count, whatever the test database already holds.
        Recipe::query()->update(['is_active' => false]);
        Product::query()->update(['is_active' => false]);

        $this->rep      = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_USER, 'status' => 1]));
        $this->otherRep = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_USER, 'status' => 1]));

        $this->lead = Leads::create([
            'name' => 'Kopi Corner Sdn Bhd', 'business_name' => 'Kopi Corner', 'belong_to' => $this->rep->id, 'assign_to' => $this->rep->id,
            'business_category' => 2, 'seats' => 50, 'main_customers' => ['university'],
        ]);

        $product = fn (string $name, float $price) => Product::create([
            'sku' => 'TEST-' . strtoupper(substr(md5($name . uniqid()), 0, 10)), 'name' => $name, 'unit' => 'kg', 'unit_price' => $price,
            'is_halal' => true, 'base_monthly_qty' => 4, 'is_active' => true,
        ]);
        $espresso = $product('Test Espresso', 75);
        $milk     = $product('Test Milk', 8);
        $vanilla  = $product('Test Vanilla Syrup', 30);
        $tea      = $product('Test Green Tea', 40);
        $peach    = $product('Test Peach Syrup', 30);

        $this->drink('Latte', 'coffee', [$espresso, $milk]);
        $this->drink('Iced Vanilla Latte', 'flavoured_coffee', [$espresso, $milk, $vanilla]);
        $this->drink('Iced Peach Green Tea', 'fruit_tea', [$tea, $peach]);
    }

    private function drink(string $name, string $category, array $products): void
    {
        $recipe = Recipe::create([
            'name' => $name, 'slug' => 'test-' . strtolower(str_replace(' ', '-', $name)) . '-' . uniqid(), 'category' => $category,
            'serve' => 'either', 'outlet_types' => [2], 'customer_groups' => ['university'], 'price_tier' => 'mid_range', 'is_active' => true,
        ]);

        foreach ($products as $sort => $product) {
            RecipeIngredient::create(['recipe_id' => $recipe->id, 'product_id' => $product->id, 'quantity' => 0.02, 'amount_label' => '20 g', 'sort' => $sort]);
        }
    }

    /** The outlet's suggestions as the app gets them. */
    private function suggestions(): array
    {
        return $this->getJson('/api/mobile/leads/product-suggestions?lead_id=' . $this->lead->id)->assertOk()->json('data.suggestions');
    }

    public function test_the_outlet_page_suggests_nothing_on_type_and_customers_alone_and_the_needs_change_that(): void
    {
        $list = fn () => $this->withoutVite()->actingAs($this->rep)->get(route('lead.view', $this->lead->id))
            ->assertOk()
            ->viewData('page')['props']['productSuggestions'];

        // A cafe for students, nothing else known: the outlet type and customers alone are too little.
        $before = $list();
        $this->assertSame(['their main customers'], $before['based_on']);
        $this->assertSame([], $before['suggestions']);
        $this->assertContains('Record what the owner needs.', $before['missing']);

        // The owner says fruit tea sells best and wants to raise spend; the typical drink is RM 9.
        $this->lead->update(['best_selling_kinds' => ['fruit_tea'], 'improvement_goals' => ['average_spend'], 'typical_drink_price' => 9]);

        $after = $list()['suggestions'];
        $this->assertSame(['Test Green Tea', 'Test Peach Syrup'], array_column(array_slice($after, 0, 2), 'name'));
        $this->assertSame('Goes into their best sellers: fruit tea', $after[0]['reasons'][0]);
        $this->assertSame(1.0, $after[0]['parts']['needs']);
        $this->assertSame(['Iced Peach Green Tea'], $after[0]['uses']['drinks']);
        // Espresso goes into no fruit tea, so it meets no need and comes after.
        $this->assertSame(0.0, collect($after)->firstWhere('name', 'Test Espresso')['parts']['needs']);
    }

    public function test_the_app_gets_the_same_live_suggestions_and_only_for_its_own_outlets(): void
    {
        Sanctum::actingAs($this->otherRep);
        $this->getJson('/api/mobile/leads/product-suggestions?lead_id=' . $this->lead->id)->assertJsonPath('status', 'error');

        Sanctum::actingAs($this->rep);
        $this->lead->update(['best_selling_kinds' => ['fruit_tea']]);

        $this->getJson('/api/mobile/leads/product-suggestions?lead_id=' . $this->lead->id)
            ->assertOk()
            ->assertJsonMissingPath('data.suggestions.menu_scan_id')
            ->assertJsonPath('data.suggestions.suggestions.0.name', 'Test Green Tea')
            ->assertJsonPath('data.suggestions.based_on', ['what the owner told you', 'their main customers'])
            ->assertJsonPath('data.suggestions.missing.0', 'Put the outlet on the map to see who is around it.')
            ->assertJsonPath('data.suggestions.reasons.too_expensive', 'Too expensive');
    }

    public function test_a_product_turned_down_stays_off_the_list_and_the_answer_names_its_suggestion(): void
    {
        Sanctum::actingAs($this->rep);
        $this->lead->update(['best_selling_kinds' => ['flavoured_coffee']]);

        $vanilla = Product::where('name', 'Test Vanilla Syrup')->firstOrFail();
        $shown   = collect($this->suggestions()['suggestions'])->firstWhere('product_id', $vanilla->id);
        $this->assertNotNull($shown['suggestion_id'], 'the first list is saved as shown');

        // Not pitched yet: that is no answer from the customer, so it stays.
        $this->postJson('/api/mobile/leads/recommendations/feedback', ['lead_id' => $this->lead->id, 'product_id' => $vanilla->id, 'status' => 'not_pitched'])->assertOk();
        $this->assertContains($vanilla->id, array_column($this->suggestions()['suggestions'], 'product_id'));

        $this->postJson('/api/mobile/leads/recommendations/feedback', [
            'lead_id' => $this->lead->id, 'product_id' => $vanilla->id, 'status' => 'not_interested', 'reason' => 'too_expensive', 'note' => 'Owner says syrups cost too much',
        ])->assertOk()->assertJsonPath('data.product_feedback.' . $vanilla->id, 'not_interested');

        $answer = RecommendationFeedback::where('product_id', $vanilla->id)->latest('id')->firstOrFail();
        $this->assertSame($shown['suggestion_id'], $answer->product_suggestion_id);
        $this->assertSame('too_expensive', $answer->reason);
        $this->assertSame('Owner says syrups cost too much', $answer->note);

        $list = $this->suggestions();
        $this->assertNotContains($vanilla->id, array_column(array_merge($list['suggestions'], $list['more']), 'product_id'));
        $this->assertSame('not_interested', $list['answers']['product_feedback'][$vanilla->id]);
    }
}
