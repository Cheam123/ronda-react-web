<?php

namespace Tests\Feature;

use App\Models\Leads;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Behind CloudFront the server is called over plain HTTP. With an https
 * APP_URL the outlet list's page links must still be https://, or the
 * browser blocks them on the https page and changing page fails.
 */
class HttpsBehindProxyTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private string $marker;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin  = User::withoutEvents(fn () => User::factory()->create(['type' => User::TYPE_ADMIN, 'status' => 1]));
        $this->marker = 'PAGETEST' . uniqid();

        // One more than a page, so there is a page 2.
        foreach (range(1, 11) as $i) {
            Leads::create(['name' => 'Page Test Company', 'business_name' => "{$this->marker} {$i}", 'belong_to' => $this->admin->id]);
        }
    }

    public function test_page_links_are_https_when_the_site_is(): void
    {
        config(['app.url' => 'https://ronda.asia']);

        $this->listPage()->assertInertia(fn (Assert $page) => $page
            ->where('leads.path', 'https://ronda.asia/lead')
            ->where('leads.next_page_url', fn ($url) => str_starts_with($url, 'https://ronda.asia/lead?') && str_contains($url, 'page=2')));
    }

    public function test_page_links_stay_http_on_an_http_site(): void
    {
        config(['app.url' => 'http://ronda.asia']);

        $this->listPage()->assertInertia(fn (Assert $page) => $page->where('leads.path', 'http://ronda.asia/lead'));
    }

    /** The outlet list as CloudFront asks for it: plain HTTP, the visitor's host, no X-Forwarded-Proto. */
    private function listPage()
    {
        return $this->actingAs($this->admin)->get('http://ronda.asia/lead?search=' . $this->marker)->assertOk();
    }
}
