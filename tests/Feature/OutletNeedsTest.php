<?php

namespace Tests\Feature;

use App\Jobs\PrepareOutletOpportunity;
use App\Models\Leads;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "What the outlet needs" on the outlet forms: main customers and what the
 * owner wants to improve. Typical drink price, best-selling drinks, segment
 * and seats are no longer asked.
 */
class OutletNeedsTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private User $rep;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->withoutVite();

        $this->admin = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_ADMIN, 'status' => 1]));
        $this->rep   = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_USER, 'status' => 1]));
    }

    private function lead(User $owner): Leads
    {
        return Leads::create(['name' => 'Needs Cafe', 'business_name' => 'Needs Cafe', 'mobile' => '60123456789', 'belong_to' => $owner->id, 'assign_to' => $owner->id]);
    }

    private function webForm(Leads $lead, array $needs): array
    {
        return $needs + [
            'id' => $lead->id, 'receive_date' => now()->toDateString(), 'customer_id' => '', 'name' => 'Needs Cafe',
            'business_name' => 'Needs Cafe', 'mobile' => '60123456789',
        ];
    }

    public function test_the_web_form_saves_the_needs_and_an_empty_answer_clears_it(): void
    {
        $lead = $this->lead($this->admin);

        $this->actingAs($this->admin)->post(route('lead.update'), $this->webForm($lead, [
            'main_customers'    => ['university', 'university'],
            'improvement_goals' => ['expand_menu', 'average_spend'],
            // Fields that are gone are ignored, not saved.
            'typical_drink_price' => '9.5',
            'seats'               => '40',
        ]))->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame(['university'], $lead->main_customers, 'a repeated group is kept once');
        $this->assertSame(['expand_menu', 'average_spend'], $lead->improvement_goals);
        $this->assertArrayNotHasKey('typical_drink_price', $lead->getAttributes());

        $this->actingAs($this->admin)->post(route('lead.update'), $this->webForm($lead, [
            'main_customers' => [], 'improvement_goals' => [],
        ]))->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertNull($lead->main_customers);
        $this->assertNull($lead->improvement_goals);
    }

    public function test_only_known_customer_groups_and_goals_pass(): void
    {
        $lead = $this->lead($this->admin);

        $this->actingAs($this->admin)->post(route('lead.update'), $this->webForm($lead, ['main_customers' => ['aliens']]))
            ->assertSessionHasErrors('main_customers.0');
        $this->actingAs($this->admin)->post(route('lead.update'), $this->webForm($lead, ['improvement_goals' => ['get_rich']]))
            ->assertSessionHasErrors('improvement_goals.0');
    }

    public function test_editing_what_claude_reads_about_an_outlet_queues_a_new_opportunity_profile(): void
    {
        config(['ife.claude.enabled' => true, 'ife.claude.api_key' => 'test-key', 'queue.default' => 'sqs']);
        $lead = $this->lead($this->admin);

        $this->actingAs($this->admin)->post(route('lead.update'), $this->webForm($lead, ['main_customers' => ['office']]))->assertSessionHasNoErrors();

        Bus::assertDispatched(PrepareOutletOpportunity::class, fn (PrepareOutletOpportunity $job) => $job->leadId === $lead->id);
    }

    public function test_the_outlet_page_and_form_get_the_needs_and_their_choices(): void
    {
        $lead = $this->lead($this->admin);
        $lead->update(['improvement_goals' => ['new_customers']]);

        $this->actingAs($this->admin)->get(route('lead.view', $lead->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lead.improvement_goals', ['new_customers'])
                ->missing('lead.typical_drink_price')
                ->missing('lead.seats')
                ->missing('drinkKinds')
                ->missing('segments')
                ->where('goals.0', ['value' => 'expand_menu', 'label' => 'Expand the menu'])
                ->has('goals', 5)
            );

        $this->actingAs($this->admin)->get(route('lead.edit', $lead->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('drinkKinds')->has('goals', 5)->has('customerGroups'));
    }

    public function test_the_phone_saves_the_needs_and_shows_them_by_name(): void
    {
        Sanctum::actingAs($this->rep);

        $id = $this->postJson('/api/mobile/leads/create', [
            'name' => 'Phone Cafe', 'business_name' => 'Phone Cafe', 'mobile' => '60123456789', 'receive_date' => now()->toDateString(),
            'main_customers' => ['office'], 'improvement_goals' => ['ingredient_cost'],
        ])->assertOk()->json('data.lead.id');

        $this->getJson("/api/mobile/leads/get?leadID={$id}")
            ->assertOk()
            ->assertJsonPath('data.improvement_goals', ['ingredient_cost'])
            ->assertJsonMissingPath('data.typical_drink_price')
            ->assertJsonMissingPath('data.segment')
            ->assertJsonPath('data.needs.main_customers', [config('ife.recommendation.customer_groups.office')])
            ->assertJsonPath('data.needs.improvement_goals', ['Reduce ingredient cost']);

        $this->getJson('/api/mobile/leads/filterOptions')
            ->assertOk()
            ->assertJsonMissingPath('data.drink_kinds')
            ->assertJsonMissingPath('data.segments')
            ->assertJsonPath('data.goals.4', ['value' => 'improve_drinks', 'label' => 'Improve existing drinks']);
    }

    public function test_the_demo_seeder_fills_believable_needs_and_keeps_a_reps_own_answers(): void
    {
        $answered = $this->lead($this->admin);
        $answered->update(['improvement_goals' => ['improve_drinks']]);
        $cafes = collect(range(1, 12))->map(fn () => Leads::create(['name' => 'Seed Cafe', 'business_category' => 2, 'belong_to' => $this->admin->id]));

        $this->seed(\Database\Seeders\OutletNeedsSeeder::class);

        $answered->refresh();
        $this->assertSame(['improve_drinks'], $answered->improvement_goals);
        $this->assertNull($answered->main_customers, 'an outlet with any answer is left alone');

        $filled = $cafes->map->fresh()->filter(fn (Leads $lead) => $lead->main_customers || $lead->improvement_goals);
        $this->assertGreaterThan(6, $filled->count(), 'most outlets get answers');
        foreach ($filled as $lead) {
            $this->assertEmpty(array_diff($lead->improvement_goals ?? [], ['new_customers', 'expand_menu', 'improve_drinks', 'average_spend']), 'a cafe owner names cafe goals');
        }
    }

    public function test_an_older_app_that_does_not_send_the_needs_keeps_them(): void
    {
        $lead = $this->lead($this->rep);
        $lead->update(['main_customers' => ['tourist'], 'improvement_goals' => ['improve_drinks']]);

        Sanctum::actingAs($this->rep);
        $this->postJson('/api/mobile/leads/edit', [
            'id' => $lead->id, 'name' => 'Needs Cafe', 'mobile' => '60123456789', 'receive_date' => now()->toDateString(),
        ])->assertOk();

        $lead->refresh();
        $this->assertSame(['tourist'], $lead->main_customers);
        $this->assertSame(['improve_drinks'], $lead->improvement_goals);
    }
}
