<?php

namespace Tests\Feature;

use App\Bot\BotFactory;
use App\Http\Middleware\StartRequestBudget;
use App\Support\RequestBudget;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A Telegram call made inside a web request is held to the time that request has left.
 *
 * Seen in production: Telegram answered «Bad Gateway» and timed out for nine minutes.
 * The client's timeout was thirty seconds and so is the limit PHP puts on a web request, so a
 * webhook whose reply hung never reached the exception its controller answers 200 to — it was
 * killed with «Maximum execution time of 30 seconds exceeded», and Telegram delivered the same
 * update again: seven fatals, thirty seconds apart.
 */
class RequestBudgetTest extends TestCase
{
    /** A web request that started `$ago` seconds back, with a thirty-second limit. */
    private function requestStarted(float $ago, ?int $limit = 30): void
    {
        config(['services.telegram.request_limit' => $limit]);
        $request = Request::create('/bot/webhook/x', 'POST');
        $request->attributes->set(RequestBudget::ATTRIBUTE, microtime(true) - $ago);
        $this->app->instance('request', $request);
    }

    /** Send one call through the bot's Guzzle stack and return the options the transport was given. */
    private function send(array $options): array
    {
        $mock = new MockHandler([new PsrResponse(200, [], '{"ok":true}')]);
        $stack = BotFactory::handlerStack($mock);
        $stack(new PsrRequest('POST', 'https://api.telegram.org/bot1:x/sendMessage'), $options)->wait();

        return $mock->getLastOptions();
    }

    public function test_nothing_bounds_a_call_made_outside_a_web_request(): void
    {
        // A queue worker and a console command: no stamp, and PHP gives them no time limit.
        $this->assertNull(RequestBudget::remaining());
        $this->assertSame(['timeout' => 30], array_intersect_key($this->send(['timeout' => 30]), ['timeout' => 1, 'connect_timeout' => 1]));
    }

    public function test_a_fresh_request_leaves_the_limit_less_the_reserve(): void
    {
        $this->requestStarted(0);

        $this->assertEqualsWithDelta(25.0, RequestBudget::remaining(), 0.5);

        $sent = $this->send(['timeout' => 30]);
        $this->assertEqualsWithDelta(25.0, $sent['timeout'], 0.5, 'thirty would outlive the request');
        $this->assertEqualsWithDelta(8.0, $sent['connect_timeout'], 0.01, 'and a connect that hangs is given up on first');
    }

    public function test_a_later_call_gets_only_what_is_left(): void
    {
        $this->requestStarted(21);

        $sent = $this->send(['timeout' => 30]);

        $this->assertEqualsWithDelta(4.0, $sent['timeout'], 0.5);
        $this->assertLessThanOrEqual($sent['timeout'], $sent['connect_timeout']);
    }

    public function test_a_shorter_timeout_of_the_callers_own_is_kept(): void
    {
        $this->requestStarted(0);

        $sent = $this->send(['timeout' => 5, 'connect_timeout' => 2]);

        $this->assertEqualsWithDelta(5.0, $sent['timeout'], 0.01);
        $this->assertEqualsWithDelta(2.0, $sent['connect_timeout'], 0.01);
    }

    public function test_a_long_upload_timeout_is_cut_to_the_request_too(): void
    {
        // TelegramUpload asks for up to fifteen minutes; inside a web request that is fiction.
        $this->requestStarted(0);

        $this->assertEqualsWithDelta(25.0, $this->send(['timeout' => 900])['timeout'], 0.5);
    }

    public function test_with_no_time_left_the_call_is_refused_as_a_connection_failure(): void
    {
        // The exception a dead Telegram gives, which every caller already handles — and which the
        // webhook controller answers 200 to, instead of the request dying at PHP's own limit.
        $this->requestStarted(24.5);
        $mock = new MockHandler([new PsrResponse(200)]);
        $stack = BotFactory::handlerStack($mock);

        try {
            $stack(new PsrRequest('POST', 'https://api.telegram.org/bot1:x/sendMessage'), ['timeout' => 30])->wait();
            $this->fail('the call was started with half a second left');
        } catch (ConnectException $e) {
            $this->assertStringContainsString('no time left', $e->getMessage());
        }
        $this->assertSame(1, $mock->count(), 'the transport was never reached');
    }

    public function test_a_request_far_past_its_limit_has_zero_left_not_a_negative(): void
    {
        $this->requestStarted(90);

        $this->assertSame(0.0, RequestBudget::remaining());
    }

    public function test_no_limit_means_no_budget(): void
    {
        // max_execution_time = 0 is «no limit», and that is what a CLI process reports.
        $this->requestStarted(10, limit: 0);

        $this->assertNull(RequestBudget::remaining());
    }

    public function test_every_web_request_is_stamped_before_anything_else_runs(): void
    {
        config(['services.telegram.request_limit' => 30]);
        Route::get('/_budget-probe', fn () => response()->json(['remaining' => RequestBudget::remaining()]));

        $remaining = $this->get('/_budget-probe')->assertOk()->json('remaining');

        $this->assertEqualsWithDelta(25.0, $remaining, 1.0);
        $this->assertContains(StartRequestBudget::class, app(Kernel::class)->getGlobalMiddleware());
    }
}
