<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The public endpoints are rate limited per IP (kept apart from MarketplaceTest, which switches the limiters off). */
class MarketplaceThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_and_lookup_requests_are_rate_limited_per_ip(): void
    {
        $body = ['reference' => 'BK-AAAAAAAA', 'phone' => '08031234567'];
        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->postJson('/api/v1/public/booking-requests/lookup', $body)->status();
        }
        $this->assertSame(array_merge(array_fill(0, 10, 404), [429, 429]), $statuses, 'Ten lookups a minute, then refused.');
    }

    public function test_lookups_and_booking_attempts_use_separate_buckets(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => 'BK-AAAAAAAA', 'phone' => '08031234567']);
        }
        // Exhausting lookups must not stop someone booking (this reaches validation/404, not the limiter).
        $this->assertNotSame(429, $this->postJson('/api/v1/public/facilities/none/booking-requests', [])->status());
    }

    public function test_public_search_is_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/v1/public/meta')->assertOk();
        }
        $this->getJson('/api/v1/public/meta')->assertStatus(429);
    }

    public function test_typing_in_the_search_box_does_not_use_up_real_searches(): void
    {
        for ($i = 0; $i < 70; $i++) {
            $this->getJson('/api/v1/public/suggest?q=ab')->assertOk();
        }
        $this->getJson('/api/v1/public/meta')->assertOk();
    }
}
