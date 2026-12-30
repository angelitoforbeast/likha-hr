<?php

namespace Tests\Feature\PayrollCostFeed;

use Carbon\Carbon;

/** Who may read the payroll costs, how often, and which dates are accepted. */
class CostAccessTest extends PayrollCostFeedTestCase
{
    public function test_401_and_an_empty_answer_without_the_right_key(): void
    {
        foreach ([null, '', 'test-only-cost-key-0123456789abcdeX'] as $key) {
            $this->assertSame('', $this->feed(self::RANGE, $key)->assertStatus(401)->getContent());
        }
        // Refused before the dates are looked at, and the key is read from the header only.
        $this->assertSame('', $this->feed('', null)->assertStatus(401)->getContent());
        $this->feed(self::RANGE . '&X-PAYROLL-COST-KEY=' . self::KEY . '&key=' . self::KEY, null)->assertStatus(401);
    }

    public function test_401_for_every_call_when_no_key_is_configured(): void
    {
        foreach (['', null] as $configured) {
            config(['services.payroll_cost_feed.key' => $configured]);
            foreach ([self::KEY, '', null] as $key) {
                $this->assertSame('', $this->feed(self::RANGE, $key)->assertStatus(401)->getContent());
            }
        }
    }

    public function test_the_keys_of_the_other_feeds_do_not_open_it_nor_its_key_the_others(): void
    {
        config(['services.schedule_feed.key' => 'test-only-schedule-key', 'services.biometrics_feed.key' => 'test-only-biometrics-key']);

        foreach (['test-only-schedule-key', 'test-only-biometrics-key'] as $key) {
            $this->feed(self::RANGE, $key)->assertStatus(401);
        }
        $this->get('/api/payroll-costs?' . self::RANGE, [
            'X-SCHEDULE-FEED-KEY' => 'test-only-schedule-key', 'X-BIOMETRICS-FEED-KEY' => 'test-only-biometrics-key',
        ])->assertStatus(401);
        $this->get('/api/staff-schedule', ['X-SCHEDULE-FEED-KEY' => self::KEY])->assertStatus(401);
        $this->get('/api/biometrics/status', ['X-BIOMETRICS-FEED-KEY' => self::KEY])->assertStatus(401);
    }

    public function test_a_signed_in_user_without_the_key_is_refused(): void
    {
        $this->actingAs($this->user)->feed(self::RANGE, null)->assertStatus(401);
    }

    public function test_it_is_read_only(): void
    {
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->{$method}('/api/payroll-costs?' . self::RANGE, [], ['X-PAYROLL-COST-KEY' => self::KEY])->assertStatus(405);
        }
    }

    public function test_200_with_the_right_key_and_no_session_cookie(): void
    {
        $response = $this->feed()->assertStatus(200);

        $this->assertSame('{"cutoffs":[]}', $response->getContent());
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_422_for_a_bad_or_missing_date(): void
    {
        foreach (['', 'from=2026-12-01', 'to=2026-12-01', 'from=&to=', 'from=2026-02-30&to=2026-03-05', 'from=abc&to=2026-12-05',
                  'from=01-12-2026&to=05-12-2026', 'from=2026-12-05&to=2026-12-01', 'from[]=2026-12-01&to=2026-12-05',
                  'from=2026-12-01&to[]=2026-12-05'] as $query) {
            $this->feed($query)->assertStatus(422);
        }
    }

    public function test_100_days_are_accepted_and_101_are_not(): void
    {
        $this->feed('from=2026-01-01&to=2026-04-10')->assertStatus(200);
        $this->feed('from=2026-01-01&to=2026-04-11')->assertStatus(422);
    }

    public function test_429_on_the_61st_call_in_an_hour_and_refused_calls_do_not_count(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 08:00:00'));
        try {
            for ($i = 1; $i <= 20; $i++) {
                $this->feed(self::RANGE, 'wrong')->assertStatus(401);
            }
            // The next minute, as the general api limit per address counts the refused calls.
            Carbon::setTestNow(Carbon::parse('2026-12-16 08:02:00'));
            for ($i = 1; $i <= 60; $i++) {
                $this->feed()->assertStatus(200);
            }
            // Past the minute of the general api limit, still inside the hour.
            Carbon::setTestNow(Carbon::parse('2026-12-16 08:05:00'));
            $this->feed()->assertStatus(429);

            Carbon::setTestNow(Carbon::parse('2026-12-16 09:03:00'));
            $this->feed()->assertStatus(200);
        } finally {
            Carbon::setTestNow();
        }
    }
}
