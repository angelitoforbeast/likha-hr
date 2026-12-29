<?php

namespace Tests\Feature\ExcelCheck;

use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\PayrollService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * S-023.5, once more and wider: whatever address HR opens, no pay the site computed is in the
 * page, the JSON, a header (a file name), an error or the log. New payroll addresses are
 * refused for HR unless they are added to the list here on purpose.
 */
class NoPayAnywhereTest extends ExcelCheckTestCase
{
    /** The payroll addresses HR may use; every other one must answer 403. */
    private const FOR_HR = ['GET payroll', 'GET payroll/create', 'POST payroll', 'GET payroll/{run}/check-excel', 'POST payroll/{run}/check-excel',
        'GET payroll/{run}/additions', 'POST payroll/{run}/additions'];

    private Employee $lito;

    /** @var array<int, float|string> the net pay of each person after a recompute */
    private static array $recomputed = [];

    /** @var string[] everything written to the log */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->permission('admin', 'nav_payroll', false);
        $this->permission('hr_staff', 'nav_payroll', false);
        // Odd rates, so every computed amount is one no page would show by chance.
        $this->lito = $this->worker('Lito Ramos', ['2026-11-12' => 443, '2026-11-13' => null], 437.0);
        $nena = $this->worker('Nena Santos', ['2026-11-17' => 401], 453.0);
        $this->approveOvertime($this->lito, '2026-11-19', 95);
        $this->benefit($this->lito, 'SSS Premium', 317);
        $this->benefit($this->lito, 'PhilHealth Premium', 211);
        $this->adjustment($nena, 731, 'Transpo Allowance');
        // Two people without an employment status on some days (spec 024): one not paid for them,
        // one the run still pays, whom a recompute would pay less.
        $cora = $this->worker('Cora Diaz', ['2026-11-16' => 467], 461.0);
        $dante = $this->worker('Dante Lim', ['2026-11-18' => 459], 463.0);
        $end = fn (Employee $employee) => DB::table('employee_status_history')->where('employee_id', $employee->id)->update(['effective_until' => '2026-11-19']);
        $end($cora);
        $this->computeRun();
        $end($dante);
        // What a recompute would pay is a computed amount too.
        self::$recomputed = array_column((new PayrollService())->calculateRun($this->nov), 'final_pay');
        $this->assertNotEquals((float) $this->itemOf($dante)->final_pay, (float) (new PayrollService())->calculateRun($this->nov)[$dante->id]['final_pay']);
        $this->ask($this->lito, '2026-11-13', 'time_out', '17:00:00');
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logged[] = $event->message . ' ' . print_r(array_map(fn ($value) => $value instanceof \Throwable ? (string) $value : $value, $event->context), true);
        });
        Http::preventStrayRequests();
    }

    public function test_s_023_5_2_the_payroll_addresses_hr_may_use(): void
    {
        $item = $this->itemOf($this->lito);
        foreach ([$this->h, $this->m] as $user) {
            $open = [];
            foreach (Route::getRoutes() as $route) {
                if (!str_starts_with($route->uri(), 'payroll')) {
                    continue;
                }
                $address = '/' . strtr($route->uri(), ['{run}' => $this->nov->id, '{item}' => $item->id]);
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $response = $this->actingAs($user)->call($method, $address);
                    $this->assertClean($response, "{$method} {$route->uri()}");
                    if ($response->status() !== 403) {
                        $open[] = "{$method} {$route->uri()}";
                    }
                }
            }
            $this->assertEqualsCanonicalizing(self::FOR_HR, $open);
        }
    }

    public function test_s_023_5_3_every_address_of_the_site(): void
    {
        $values = ['run' => $this->nov->id, 'item' => $this->itemOf($this->lito)->id, 'employee' => $this->lito->id, 'user' => $this->h->id];
        $query = http_build_query(['date_from' => '2026-11-11', 'date_to' => '2026-11-25', 'cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25',
            'month' => '2026-11', 'filter_type' => 'employee', 'employee_id' => $this->lito->id, 'run_id' => $this->nov->id]);
        $seen = [];
        foreach ([$this->h, $this->m] as $user) {
            foreach (Route::getRoutes()->getRoutesByMethod()['GET'] as $route) {
                $address = '/' . ltrim(preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $values[$m[1]] ?? 1, $route->uri()), '/');
                foreach (['text/html', 'application/json'] as $accept) {
                    $response = $this->actingAs($user)->get("{$address}?{$query}", ['Accept' => $accept]);
                    $this->assertClean($response, "{$user->role} {$accept} {$route->uri()}");
                    $seen["{$user->role} {$route->uri()}"] = $response->baseResponse->getStatusCode();
                }
            }
        }
        $this->assertGreaterThan(80, count($seen));
        // The sweep is worth something only if pages really opened.
        foreach (['dashboard', 'employees', 'employees/{employee}/edit', 'attendance', 'attendance-calendar', 'payroll', 'payroll/{run}/check-excel', 'payroll/{run}/additions'] as $page) {
            $this->assertSame(200, $seen["hr_staff {$page}"], $page);
        }
        $this->assertSame([], array_keys(array_filter($seen, fn ($status) => $status >= 500)), 'pages that broke were not checked');
    }

    public function test_s_023_5_3_every_answer_of_the_check(): void
    {
        $file = (new PayrollXlsx())->person('Ramos, Lito', ['ot' => 3])->person('Santos, Nena')->person('Velasco, Pia')->person('Diaz, Cora')->person('Lim, Dante');
        $other = (new PayrollXlsx())->person('Ramos, Lito');
        $other->cutoff = 'October 1, 2026 - October 15, 2026';
        $unsaved = (new PayrollXlsx())->person('Ramos, Lito');
        $unsaved->savedValues = false;
        foreach ([$this->h, $this->m] as $user) {
            $answer = $this->upload($file, $user);
            $this->assertClean($answer->assertStatus(200), 'check');
            $this->assertStringContainsString('No employment status for these days: Nov 20', $this->text($answer->getContent()));
            $this->assertStringContainsString('A recompute will not pay them.', $this->text($answer->getContent()));
            $read = $this->readBack($answer);
            $this->assertClean($this->again($read, ['who' => ['p3' => (string) $this->lito->id]], $user), 'pick');
            $this->assertClean($this->upload($other, $user), 'other cutoff');
            foreach ([$unsaved, 'nonsense', ''] as $bad) {
                $this->assertClean($this->upload($bad, $user), 'refused file');
                $this->assertClean($this->get("/payroll/{$this->nov->id}/check-excel"), 'refusal page');
            }
            foreach ([$answer, $this->upload($unsaved, $user)] as $any) {
                $this->assertNull($any->headers->get('Content-Disposition'));
            }
            $this->assertClean($this->actingAs($user)->postJson("/payroll/{$this->nov->id}/check-excel", ['read' => $read]), 'JSON');
        }
    }

    public function test_s_023_5_3_creating_a_run_and_an_error_while_creating(): void
    {
        config(['app.debug' => false]);
        foreach ([$this->h, $this->m] as $user) {
            foreach (['text/html', 'application/json'] as $accept) {
                $response = $this->actingAs($user)->post('/payroll', ['cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25', 'another' => '1'], ['Accept' => $accept]);
                $this->assertClean($response, 'create');
                $this->assertClean($this->get($response->headers->get('Location')), 'after create');
            }
        }

        // The database gives up while the items are stored: the error page says nothing of them.
        DB::statement("CREATE TRIGGER full BEFORE INSERT ON payroll_items BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        foreach (['text/html', 'application/json'] as $accept) {
            $response = $this->actingAs($this->h)->post('/payroll', ['cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25', 'another' => '1'], ['Accept' => $accept]);
            $response->assertStatus(500);
            $this->assertClean($response, 'error while creating');
        }
        $this->assertStringContainsString('A payroll statement failed in the database', implode($this->logged));
        $this->assertStringContainsString('PayrollService.php', implode($this->logged));
    }

    /** S-025.2.1: every answer of the page where HR adds lines, for people with and without lines of the CEO. */
    public function test_s_025_2_1_additions_and_deductions(): void
    {
        config(['app.debug' => false]);
        $nena = Employee::where('actual_name', 'Nena Santos')->first(); // has a line of the CEO: Transpo Allowance, 731
        $address = "/payroll/{$this->nov->id}/additions";
        $line = ['name' => 'Double pay', 'kind' => 'add', 'amount' => '12.34'];
        $save = fn (User $user, int $employee, array $lines, string $version, string $accept = 'application/json') => $this->actingAs($user)->from($address)
            ->post($address, ['employee_id' => $employee, 'version' => $version, 'lines' => $lines], ['Accept' => $accept]);
        foreach ([$this->h, $this->m] as $user) {
            foreach ([$this->lito, $nena] as $employee) {
                $stale = $save($user, $employee->id, [$line], 'stale')->assertStatus(409);
                $saved = $save($user, $employee->id, [$line], $stale->json('person.version'))->assertStatus(200);
                $version = $saved->json('version');
                foreach ([
                    'stale' => fn () => $stale,
                    'saved' => fn () => $saved,
                    'not valid' => fn () => $save($user, $employee->id, [['name' => '', 'kind' => 'add', 'amount' => '0']], $version)->assertStatus(422),
                    'not valid, as a page' => fn () => $save($user, $employee->id, [['name' => '', 'kind' => 'add', 'amount' => '0']], $version, 'text/html')->assertStatus(302),
                    'not theirs' => fn () => $save($user, $employee->id, [['id' => DB::table('payroll_adjustments')->where('name', 'Transpo Allowance')->value('id')] + $line], $version)->assertStatus(422),
                    'nobody' => fn () => $save($user, 999999, [], 'x')->assertStatus(422),
                    'the page' => fn () => $this->get($address)->assertStatus(200),
                    'the page as JSON' => fn () => $this->get($address, ['Accept' => 'application/json'])->assertStatus(200),
                    'the list' => fn () => $this->get('/payroll')->assertStatus(200),
                ] as $where => $open) {
                    $response = $open();
                    $this->assertClean($response, "{$user->role} {$where}");
                    $all = $response->getContent() . json_encode(session()->all());
                    $this->assertDoesNotMatchRegularExpression('/Transpo|(?<![\d.])731(?!\d)/', $all, $where);
                }
            }
        }

        // The database gives up while the draft is saved: nothing is kept, and nothing is said of the pay.
        preg_match('/id="person-' . $nena->id . '"[^>]*data-person="([^"]*)"/s', $this->get($address)->getContent(), $m);
        $version = json_decode(html_entity_decode($m[1], ENT_QUOTES), true)['version'];
        DB::statement("CREATE TRIGGER full BEFORE UPDATE ON payroll_items BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        $before = $this->wholeDatabase();
        foreach (['text/html', 'application/json'] as $accept) {
            $this->assertClean($save($this->h, $nena->id, [$line, $line], $version, $accept)->assertStatus(500), 'error while saving');
        }
        $this->assertSame($before, $this->wholeDatabase());
        $this->assertStringContainsString('A payroll statement failed in the database', implode($this->logged));
    }

    /** No computed amount in the body, a header, the messages for the next page, or the log. */
    private function assertClean(TestResponse $response, string $where): void
    {
        $content = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
        // Encrypted text cannot be read, and could hold the digits of an amount by chance.
        $content = preg_replace('/name="(read|_token)" value="[^"]+"/', '', $content);
        $headers = clone $response->headers;
        $headers->remove('Set-Cookie');
        $flashed = json_encode(session()->only(['success', 'error', 'warning', '_old_input'])) . json_encode(session('errors')?->all() ?? []);
        $all = ['answer' => $content, 'headers' => (string) $headers, 'messages' => $flashed, 'log' => implode("\n", $this->logged)];
        foreach ($all as $part => $text) {
            foreach (self::amounts() as $written) {
                $this->assertDoesNotMatchRegularExpression('/(?<![\d.,])' . preg_quote($written, '/') . '(?!\d)/', $text, "{$where}: {$part} has an amount of the site");
            }
        }
    }

    /** Every pay amount the site computed for anyone, in each way it could be written. @return string[] */
    private static function amounts(): array
    {
        $values = array_map('floatval', self::$recomputed);
        $items = PayrollItem::all();
        $fields = ['base_pay', 'late_deduction', 'early_deduction', 'absence_deduction', 'ot_pay', 'total_earnings', 'total_deductions', 'gross_pay', 'final_pay'];
        foreach ($items as $item) {
            foreach ($fields as $field) {
                $values[] = (float) $item->{$field};
            }
        }
        foreach (PayrollRun::all() as $run) {
            foreach ($fields as $field) {
                $values[] = (float) $items->where('payroll_run_id', $run->id)->sum($field);
            }
        }
        // A daily rate is not computed pay: HR reads and sets it on the employee page.
        $values = array_filter(array_unique(array_map(fn ($value) => (string) round($value, 2), $values)), fn ($value) => (float) $value >= 20 && !in_array((float) $value, [437.0, 453.0, 461.0, 463.0], true));
        self::assertGreaterThan(8, count($values));

        return array_values(array_unique(array_merge(...array_map(fn ($value) => [number_format((float) $value, 2), number_format((float) $value, 2, '.', ''), $value], array_values($values)))));
    }
}
