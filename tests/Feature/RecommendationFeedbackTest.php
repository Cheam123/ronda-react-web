<?php

namespace Tests\Feature;

use App\Models\Leads;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\ProductSuggestion;
use App\Models\RecommendationFeedback;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Recommendation\ProductSuggestions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A rep's answers on a product suggestion, and order lines that came from one, through the real routes. */
class RecommendationFeedbackTest extends TestCase
{
    use DatabaseTransactions;

    private User $rep;
    private User $otherRep;
    private Leads $lead;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        config(['ife.claude.enabled' => false]);

        $this->rep      = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_USER, 'status' => 1]));
        $this->otherRep = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_USER, 'status' => 1]));

        $this->lead = Leads::create([
            'name' => 'Cafe Sdn Bhd', 'business_name' => 'Cafe', 'belong_to' => $this->rep->id, 'assign_to' => $this->rep->id,
            'business_category' => 2, 'segment' => 'premium', 'area_types' => ['office'],
        ]);

        $this->product = Product::create([
            'sku' => 'OAT', 'name' => 'Oat Milk', 'unit' => 'litre', 'unit_price' => 14, 'is_active' => true,
            'outlet_types' => [2],
        ]);
    }

    private function send(array $body)
    {
        return $this->postJson('/api/mobile/leads/recommendations/feedback', ['lead_id' => $this->lead->id, 'product_id' => $this->product->id] + $body);
    }

    private function answer(string $status, array $more = []): void
    {
        app(ProductSuggestions::class)->answer($this->lead, $this->rep, ['product_id' => $this->product->id, 'status' => $status] + $more);
    }

    public function test_the_mobile_endpoint_records_who_answered_what(): void
    {
        Sanctum::actingAs($this->rep);

        $this->send(['status' => 'interested', 'note' => 'Wants a sample'])
            ->assertOk()
            ->assertJsonPath('data.product_feedback.' . $this->product->id, 'interested')
            ->assertJsonPath('data.product_notes.' . $this->product->id, 'Wants a sample');

        $row = RecommendationFeedback::where('lead_id', $this->lead->id)->firstOrFail();

        $this->assertSame($this->product->id, $row->product_id);
        $this->assertNull($row->recipe_id);
        $this->assertSame($this->rep->id, $row->user_id);
        $this->assertSame('interested', $row->status);
    }

    public function test_a_rep_cannot_answer_for_someone_elses_outlet(): void
    {
        Sanctum::actingAs($this->otherRep);

        $this->send(['status' => 'not_interested']);

        $this->assertSame(0, RecommendationFeedback::where('lead_id', $this->lead->id)->count());
    }

    public function test_an_unknown_answer_or_a_missing_product_is_refused(): void
    {
        Sanctum::actingAs($this->rep);

        $this->send(['status' => 'maybe'])->assertStatus(422);
        $this->send(['status' => 'pitched'])->assertStatus(422);
        $this->postJson('/api/mobile/leads/recommendations/feedback', ['lead_id' => $this->lead->id, 'status' => 'interested'])->assertStatus(422);
    }

    public function test_not_interested_takes_a_reason_and_an_answer_can_be_taken_back(): void
    {
        Sanctum::actingAs($this->rep);

        $this->send(['status' => 'not_interested', 'reason' => 'too_expensive'])
            ->assertOk()
            ->assertJsonPath('data.product_feedback.' . $this->product->id, 'not_interested')
            ->assertJsonPath('data.product_reasons.' . $this->product->id, 'too_expensive');

        // A reason only goes with "not interested".
        $this->send(['status' => 'interested', 'reason' => 'too_expensive'])->assertOk();
        $this->assertNull(RecommendationFeedback::where('product_id', $this->product->id)->latest('id')->value('reason'));

        $this->send(['status' => 'cleared'])->assertOk();
        $this->assertArrayNotHasKey($this->product->id, RecommendationFeedback::answersFor($this->lead)['product_feedback']);

        $this->send(['status' => 'not_interested', 'reason' => 'the moon'])->assertStatus(422);
    }

    public function test_answers_are_added_never_replaced_and_the_newest_one_counts(): void
    {
        $this->answer('follow_up');
        $this->answer('interested');

        $this->assertSame(['follow_up', 'interested'], RecommendationFeedback::where('lead_id', $this->lead->id)->orderBy('id')->pluck('status')->all());
        $this->assertSame('interested', RecommendationFeedback::answersFor($this->lead)['product_feedback'][$this->product->id]);
    }

    public function test_an_answer_names_the_newest_suggestion_of_the_product_at_the_outlet(): void
    {
        $suggestion = $this->showSuggestion();

        $this->answer('interested');

        $this->assertSame($suggestion->id, RecommendationFeedback::where('product_id', $this->product->id)->value('product_suggestion_id'));
    }

    /** A saved showing of the product at the outlet, as the outlet page would make. */
    private function showSuggestion(): ProductSuggestion
    {
        return ProductSuggestion::create([
            'lead_id' => $this->lead->id, 'product_id' => $this->product->id, 'suggestion_version_id' => \App\Models\SuggestionVersion::current()->id,
            'score' => 0.8, 'rank' => 1, 'parts' => ['type' => 1], 'reasons' => [], 'inputs' => [],
            'first_shown_at' => now(), 'last_shown_at' => now(),
        ]);
    }

    public function test_an_order_line_started_from_a_suggestion_keeps_it(): void
    {
        $suggestion = $this->showSuggestion();
        $elsewhere  = ProductSuggestion::create(['lead_id' => Leads::create(['name' => 'Other', 'belong_to' => $this->rep->id])->id] + $suggestion->only([
            'product_id', 'suggestion_version_id', 'score', 'rank', 'parts', 'reasons', 'inputs', 'first_shown_at', 'last_shown_at',
        ]));

        $order = app(OrderService::class)->record($this->lead, $this->rep, [
            ['product_id' => $this->product->id, 'quantity' => 2, 'suggested' => true, 'suggestion_id' => $suggestion->id],
        ]);
        $this->assertSame($suggestion->id, OrderLine::where('order_id', $order->id)->value('product_suggestion_id'));

        // Another outlet's suggestion is not kept.
        $order = app(OrderService::class)->record($this->lead, $this->rep, [
            ['product_id' => $this->product->id, 'quantity' => 2, 'suggested' => true, 'suggestion_id' => $elsewhere->id],
        ]);
        $this->assertNull(OrderLine::where('order_id', $order->id)->value('product_suggestion_id'));
        $this->assertTrue((bool) OrderLine::where('order_id', $order->id)->value('suggested'));
    }
    public function test_a_saved_order_keeps_which_lines_came_from_a_suggestion(): void
    {
        $other = Product::create(['sku' => 'BEAN', 'name' => 'Beans', 'unit' => 'kg', 'unit_price' => 80, 'is_active' => true]);

        $order = app(OrderService::class)->record($this->lead, $this->rep, [
            ['product_id' => $this->product->id, 'quantity' => 2, 'suggested' => true],
            ['product_id' => $other->id, 'quantity' => 1],
        ]);

        $lines = OrderLine::where('order_id', $order->id)->get()->keyBy('product_id');

        $this->assertTrue($lines[$this->product->id]->suggested);
        $this->assertFalse($lines[$other->id]->suggested);
    }

    public function test_the_mobile_order_route_keeps_the_marker_too(): void
    {
        Sanctum::actingAs($this->rep);

        $this->postJson('/api/mobile/leads/orders/create', [
            'lead_id' => $this->lead->id,
            'lines'   => [['product_id' => $this->product->id, 'quantity' => 2, 'suggested' => true]],
        ])->assertOk();

        $this->assertTrue((bool) OrderLine::where('product_id', $this->product->id)->latest('id')->value('suggested'));
    }

    public function test_area_profile_and_halal_reach_the_app(): void
    {
        $this->lead->update(['is_halal' => true, 'nearby_counts' => ['office_building' => 5], 'area_source' => 'seeded', 'area_profiled_at' => now()]);

        $area = $this->lead->fresh()->areaProfile();

        $this->assertSame(5, $area['nearby_total']);
        $this->assertSame(['office'], $area['area_types']);
        $this->assertSame('seeded', $area['source']);
    }

    public function test_saving_a_product_stores_halal_and_has_its_knowledge_worked_out_only_when_its_details_change(): void
    {
        config(['ife.claude.enabled' => true, 'ife.claude.api_key' => 'test-key', 'queue.default' => 'sqs']);
        $admin = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_ADMIN, 'status' => 1]));
        $form  = ['sku' => 'OAT', 'name' => 'Oat Milk', 'unit' => 'litre', 'unit_price' => 14, 'is_active' => true, 'is_halal' => '1', 'description' => 'Barista oat drink'];

        // The old suggestion tags are no longer part of the form: they are ignored.
        $this->actingAs($admin)->post(route('product.update', $this->product->id), $form + ['base_monthly_qty' => 8, 'outlet_types' => [2]])->assertRedirect();

        $product = $this->product->fresh();
        $this->assertTrue($product->is_halal);
        $this->assertArrayNotHasKey('base_monthly_qty', $product->getAttributes());
        Bus::assertDispatched(\App\Jobs\PrepareProductKnowledge::class, fn ($job) => $job->productId === $product->id);

        // Knowledge written for these details: saving them again (or only switching it off) asks for nothing.
        \App\Models\ProductKnowledge::updateOrCreate(['product_id' => $product->id], ['source' => 'claude', 'knowledge' => [], 'input_hash' => \App\Models\ProductKnowledge::inputHash($product)]);
        Bus::fake();
        $this->actingAs($admin)->post(route('product.update', $this->product->id), ['is_active' => false] + $form)->assertRedirect();
        Bus::assertNotDispatched(\App\Jobs\PrepareProductKnowledge::class);

        $this->actingAs($admin)->post(route('product.update', $this->product->id), ['description' => 'Oat drink that steams well'] + $form)->assertRedirect();
        Bus::assertDispatched(\App\Jobs\PrepareProductKnowledge::class);
    }

    public function test_the_outlet_page_carries_halal_and_the_area(): void
    {
        $manager = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_MANAGER, 'status' => 1]));

        $this->lead->update(['is_halal' => true, 'nearby_counts' => ['office_building' => 5], 'area_source' => 'seeded', 'area_profiled_at' => now()]);

        $this->withoutVite()->actingAs($manager)->get(route('lead.view', $this->lead->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Leads/Show')
                ->where('lead.is_halal', true)
                ->where('lead.area.nearby_total', 5));
    }

    public function test_the_web_feedback_route_answers_only_for_visible_outlets(): void
    {
        $this->actingAs($this->otherRep)
            ->postJson(route('lead.recommendations.feedback', $this->lead->id), ['product_id' => $this->product->id, 'status' => 'interested'])
            ->assertNotFound();

        $this->actingAs($this->rep)
            ->postJson(route('lead.recommendations.feedback', $this->lead->id), ['product_id' => $this->product->id, 'status' => 'interested'])
            ->assertOk()
            ->assertJsonPath('data.product_feedback.' . $this->product->id, 'interested');

        $this->assertSame(1, RecommendationFeedback::where('lead_id', $this->lead->id)->count());
    }
}
