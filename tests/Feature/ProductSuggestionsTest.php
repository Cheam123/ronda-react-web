<?php

namespace Tests\Feature;

use App\Models\Leads;
use App\Models\OutletOpportunity;
use App\Models\Product;
use App\Models\ProductKnowledge;
use App\Models\ProductSuggestion;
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

    /** @var array<string, Product> */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        SuggestionVersion::forget();
        config(['ife.recommendation.embeddings.model' => 'test-model']);

        // Only this test's products count, whatever the test database already holds.
        Product::query()->update(['is_active' => false]);

        $this->rep      = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_USER, 'status' => 1]));
        $this->otherRep = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_USER, 'status' => 1]));

        $this->lead = Leads::create([
            'name' => 'Kopi Corner Sdn Bhd', 'business_name' => 'Kopi Corner', 'belong_to' => $this->rep->id, 'assign_to' => $this->rep->id,
            'business_category' => 2, 'main_customers' => ['university'],
        ]);

        foreach ([
            ['Test Espresso', 75, ['Latte', 'Cappuccino'], [2], ['university', 'office'], [1.0, 0.0]],
            ['Test Vanilla Syrup', 30, ['Iced Vanilla Latte'], [2], ['university'], [0.8, 0.6]],
            ['Test Green Tea', 40, ['Iced Peach Green Tea'], [2, 14], ['university'], [0.0, 1.0]],
        ] as [$name, $price, $drinks, $types, $groups, $vector]) {
            $product = Product::create([
                'sku' => 'TEST-' . strtoupper(substr(md5($name . uniqid()), 0, 10)), 'name' => $name, 'unit' => 'kg', 'unit_price' => $price,
                'is_halal' => true, 'is_active' => true,
            ]);
            ProductKnowledge::create([
                'product_id' => $product->id,
                'source'     => ProductKnowledge::SOURCE_CATALOGUE,
                'knowledge'  => ['drinks' => array_map(fn ($drink) => ['name' => $drink, 'non_halal' => false], $drinks), 'other_uses' => [], 'outlet_types' => $types, 'customer_groups' => $groups],
                'embedding'  => $vector,
                'embedding_model' => 'test-model',
            ]);
            $this->products[$name] = $product;
        }

        // A product admin just added: Ronda hasn't worked out what it is for yet.
        $this->products['Test New Syrup'] = Product::create([
            'sku' => 'TEST-NEW-' . uniqid(), 'name' => 'Test New Syrup', 'unit' => 'bottle', 'unit_price' => 30, 'is_halal' => true, 'is_active' => true,
        ]);
    }

    /** Students around the outlet, from a (seeded) area lookup. */
    private function giveArea(): void
    {
        Leads::whereKey($this->lead->id)->update(Leads::areaColumns([
            'area_types'    => ['university'],
            'nearby_counts' => ['university' => 3, 'office' => 1],
            'area_source'   => 'seeded',
            'area_details'  => ['radius' => 1000, 'weighted' => false, 'scores' => ['university' => 0.75, 'office' => 0.25], 'evidence' => ['university' => ['count' => 3, 'nearest' => 300]], 'competitors' => ['count' => 0, 'nearest' => null], 'places' => []],
        ]));
        $this->lead->refresh();
    }

    /** The outlet's suggestions as the app gets them. */
    private function suggestions(): array
    {
        return $this->getJson('/api/mobile/leads/product-suggestions?lead_id=' . $this->lead->id)->assertOk()->json('data.suggestions');
    }

    public function test_the_outlet_page_suggests_on_what_is_known_and_the_area_adds_to_it(): void
    {
        $list = fn () => $this->withoutVite()->actingAs($this->rep)->get(route('lead.view', $this->lead->id))
            ->assertOk()
            ->viewData('page')['props']['productSuggestions'];

        // A cafe for students, nothing else known: the list is filled from the outlet type and customers.
        $before = $list();
        $this->assertSame(['their outlet type', 'their main customers'], $before['based_on']);
        $this->assertSame(['Test Espresso', 'Test Green Tea', 'Test Vanilla Syrup'], array_column($before['suggestions'], 'name'));
        $this->assertSame(['type' => 1.0, 'customers' => 1.0], $before['suggestions'][0]['parts']);
        $this->assertContains('Put the outlet on the map to see who is around it.', $before['missing']);
        $this->assertNull($before['opportunity']);

        $this->giveArea();

        $after = $list()['suggestions'];
        $names = array_column($after, 'name');
        $this->assertSame(['Test Espresso', 'Test Green Tea', 'Test Vanilla Syrup'], $names);
        $this->assertNotContains('Test New Syrup', $names, 'a product without knowledge is not suggested');
        $this->assertSame(['type' => 1.0, 'customers' => 1.0, 'area' => 1.0], $after[0]['parts']);
        $this->assertSame(['Latte', 'Cappuccino'], $after[0]['uses']['drinks']);
        $this->assertArrayNotHasKey('quantity', $after[0]);
    }

    public function test_claudes_reading_of_the_outlet_adds_the_match_and_reps_see_it(): void
    {
        $this->giveArea();
        OutletOpportunity::create([
            'lead_id'         => $this->lead->id,
            'input_hash'      => OutletOpportunity::inputHash($this->lead),
            'profile'         => ['summary' => 'A student cafe near a campus.', 'characteristics' => [], 'opportunities' => ['more coffee for students between classes'], 'needs' => []],
            'embeddings'      => [[1.0, 0.0]],
            'embedding_model' => 'test-model',
            'generated_at'    => now(),
        ]);

        $list = $this->withoutVite()->actingAs($this->rep)->get(route('lead.view', $this->lead->id))
            ->assertOk()
            ->viewData('page')['props']['productSuggestions'];

        $this->assertSame("Claude's reading of the outlet", $list['based_on'][0]);
        $this->assertSame('A student cafe near a campus.', $list['opportunity']['summary']);
        $this->assertSame(['more coffee for students between classes'], $list['opportunity']['opportunities']);

        $espresso = $list['suggestions'][0];
        $this->assertSame('Test Espresso', $espresso['name']);
        $this->assertSame(1.0, $espresso['parts']['match']);
        $this->assertSame('Fits what Ronda sees: More coffee for students between classes', $espresso['reasons'][0]);
        // The green tea is furthest from the reading: its match is 0, so it comes last.
        $this->assertSame('Test Green Tea', end($list['suggestions'])['name']);
        $this->assertSame(0.0, end($list['suggestions'])['parts']['match']);

        // The first list is saved as shown, with the rep who saw it and what it was based on.
        $saved = ProductSuggestion::where('lead_id', $this->lead->id)->where('product_id', $this->products['Test Espresso']->id)->firstOrFail();
        $this->assertSame($this->rep->id, $saved->user_id);
        $this->assertTrue($saved->inputs['matched']);
        $this->assertSame('catalogue', $saved->inputs['knowledge_source']);
    }

    public function test_the_app_gets_the_same_live_suggestions_and_only_for_its_own_outlets(): void
    {
        Sanctum::actingAs($this->otherRep);
        $this->getJson('/api/mobile/leads/product-suggestions?lead_id=' . $this->lead->id)->assertJsonPath('status', 'error');

        Sanctum::actingAs($this->rep);
        $this->giveArea();

        $this->getJson('/api/mobile/leads/product-suggestions?lead_id=' . $this->lead->id)
            ->assertOk()
            ->assertJsonPath('data.suggestions.suggestions.0.name', 'Test Espresso')
            ->assertJsonPath('data.suggestions.based_on', ['their outlet type', 'their main customers', 'the places around them'])
            ->assertJsonPath('data.suggestions.opportunity', null)
            ->assertJsonPath('data.suggestions.statuses.not_applicable', 'Not applicable to this outlet')
            ->assertJsonPath('data.suggestions.statuses.follow_up', 'Follow up later')
            ->assertJsonPath('data.suggestions.reasons.too_expensive', 'Too expensive');
    }

    public function test_follow_up_keeps_a_product_and_not_applicable_or_a_turn_down_takes_it_off(): void
    {
        Sanctum::actingAs($this->rep);
        $this->giveArea();

        $vanilla = $this->products['Test Vanilla Syrup'];
        $tea     = $this->products['Test Green Tea'];
        $shown   = collect($this->suggestions()['suggestions'])->firstWhere('product_id', $vanilla->id);
        $this->assertNotNull($shown['suggestion_id'], 'the first list is saved as shown');

        // Follow up later: not put to the outlet yet, so it stays.
        $this->postJson('/api/mobile/leads/recommendations/feedback', ['lead_id' => $this->lead->id, 'product_id' => $vanilla->id, 'status' => 'follow_up'])->assertOk();
        $this->assertContains($vanilla->id, array_column($this->suggestions()['suggestions'], 'product_id'));

        // An old app's "Not pitched" is refused now.
        $this->postJson('/api/mobile/leads/recommendations/feedback', ['lead_id' => $this->lead->id, 'product_id' => $vanilla->id, 'status' => 'not_pitched'])->assertStatus(422);

        $this->postJson('/api/mobile/leads/recommendations/feedback', [
            'lead_id' => $this->lead->id, 'product_id' => $vanilla->id, 'status' => 'not_interested', 'reason' => 'too_expensive', 'note' => 'Owner says syrups cost too much',
        ])->assertOk()->assertJsonPath('data.product_feedback.' . $vanilla->id, 'not_interested');
        $this->postJson('/api/mobile/leads/recommendations/feedback', ['lead_id' => $this->lead->id, 'product_id' => $tea->id, 'status' => 'not_applicable', 'reason' => 'too_expensive'])->assertOk();

        $answer = RecommendationFeedback::where('product_id', $vanilla->id)->latest('id')->firstOrFail();
        $this->assertSame($shown['suggestion_id'], $answer->product_suggestion_id);
        $this->assertSame('too_expensive', $answer->reason);
        $this->assertSame('Owner says syrups cost too much', $answer->note);
        // A reason only goes with Not interested.
        $this->assertNull(RecommendationFeedback::where('product_id', $tea->id)->latest('id')->firstOrFail()->reason);

        $list = $this->suggestions();
        $ids  = array_column(array_merge($list['suggestions'], $list['more']), 'product_id');
        $this->assertNotContains($vanilla->id, $ids);
        $this->assertNotContains($tea->id, $ids);
        $this->assertSame('not_applicable', $list['answers']['product_feedback'][$tea->id]);
    }
}
