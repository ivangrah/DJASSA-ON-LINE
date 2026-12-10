<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\SecurityTelemetry;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SecurityTelemetryTest extends TestCase
{
    private object $logger;

    protected function setUp(): void
    {
        parent::setUp();

        // Faux canal : capture tout ce qui est écrit dans le canal "security"
        $this->logger = new class {
            public array $calls = [];

            public function log($level, $message, $context = []): void
            {
                $this->calls[] = compact('level', 'message', 'context');
            }
        };

        config(['logging.channels.security' => ['driver' => 'single', 'path' => '/dev/null']]);
        Log::partialMock()->shouldReceive('channel')->with('security')->andReturn($this->logger);

        Route::middleware(SecurityTelemetry::class)->group(function () {
            Route::get('/_t/ok', fn () => 'ok');
            Route::get('/_t/401', fn () => abort(401));
            Route::get('/_t/403', fn () => abort(403));
            Route::get('/_t/429', fn () => abort(429));
            Route::get('/_t/event', function () {
                SecurityLog::event('login.failed', ['password' => 'hunter2', 'identifier_hash' => 'abc']);

                return 'ok';
            });
        });
    }

    private function appel(string $message): ?array
    {
        foreach ($this->logger->calls as $call) {
            if ($call['message'] === $message) {
                return $call;
            }
        }

        return null;
    }

    public function test_response_carries_a_request_id(): void
    {
        $id = $this->get('/_t/ok')->assertOk()->headers->get('X-Request-Id');

        $this->assertTrue(Str::isUuid((string) $id));
    }

    public function test_401_403_429_are_logged(): void
    {
        foreach ([401 => 'auth.unauthorized', 403 => 'access.denied', 429 => 'rate_limit.hit'] as $status => $event) {
            $this->get("/_t/$status")->assertStatus($status);
            $this->assertNotNull($this->appel($event), $event);
        }
    }

    public function test_suspicious_input_is_logged_but_not_blocked(): void
    {
        $this->get('/_t/ok?q=../etc/passwd')->assertOk();

        $call = $this->appel('input.suspicious');
        $this->assertNotNull($call);
        $this->assertSame('path_traversal', $call['context']['data']['category']);
        $this->assertSame('query.q', $call['context']['data']['source']);
        $this->assertSame('../', $call['context']['data']['match']);
    }

    public function test_svg_onload_payload_is_logged_as_xss_but_not_blocked(): void
    {
        $this->get('/_t/ok?q='.urlencode('<svg onload=alert(1)>'))->assertOk();

        $call = $this->appel('input.suspicious');
        $this->assertNotNull($call);
        $this->assertSame('xss', $call['context']['data']['category']);
        $this->assertSame('<svg', $call['context']['data']['match']);
    }

    public function test_iframe_payload_is_logged_as_xss(): void
    {
        $this->get('/_t/ok?q='.urlencode('<iframe src=x>'))->assertOk();
        $this->assertSame('xss', $this->appel('input.suspicious')['context']['data']['category']);
        $this->assertSame('<iframe', $this->appel('input.suspicious')['context']['data']['match']);
    }

    public function test_generic_event_handler_alone_is_logged_as_xss(): void
    {
        $this->get('/_t/ok?q='.urlencode('onload=alert(1)'))->assertOk();

        $call = $this->appel('input.suspicious');
        $this->assertNotNull($call);
        $this->assertSame('xss', $call['context']['data']['category']);
        $this->assertSame('onload=', $call['context']['data']['match']);
    }

    public function test_legitimate_prose_is_not_logged_as_suspicious(): void
    {
        $this->get('/_t/ok?q='.urlencode('Je vends un vélo en bon état, onload'))->assertOk();

        $this->assertNull($this->appel('input.suspicious'));
    }

    public function test_secret_query_values_are_never_logged(): void
    {
        $this->get('/_t/ok?token=SECRET123&q=%3Cscript%3E')->assertOk();

        $this->assertNotNull($this->appel('input.suspicious'));
        $this->assertStringNotContainsString('SECRET123', json_encode($this->logger->calls));
    }

    public function test_event_payload_shape_and_masking(): void
    {
        $this->get('/_t/event?foo=1')->assertOk();

        $ctx = $this->appel('login.failed')['context'];

        $this->assertSame(1, $ctx['schema_version']);
        $this->assertSame('login.failed', $ctx['event']);
        $this->assertIsString($ctx['service']);
        $this->assertTrue(Str::isUuid((string) $ctx['request_id']));
        $this->assertSame('_t/event', $ctx['route']); // sans query string
        $this->assertSame('[masked]', $ctx['data']['password']);
        $this->assertSame('abc', $ctx['data']['identifier_hash']);
    }

    public function test_incoming_request_id_is_ignored_by_default(): void
    {
        $id = (string) Str::uuid();

        $response = $this->withHeader('X-Request-Id', $id)->get('/_t/ok');

        $this->assertNotSame($id, $response->headers->get('X-Request-Id'));
    }

    public function test_incoming_request_id_is_trusted_from_listed_peer_only(): void
    {
        $id = (string) Str::uuid();
        config(['security.trusted_request_id_sources' => ['10.0.0.0/8']]);

        $trusted = $this->withHeader('X-Request-Id', $id)
            ->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->get('/_t/ok');
        $this->assertSame($id, $trusted->headers->get('X-Request-Id'));

        $untrusted = $this->withHeader('X-Request-Id', $id)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('/_t/ok');
        $this->assertNotSame($id, $untrusted->headers->get('X-Request-Id'));
    }

    public function test_event_falls_back_to_default_logger_when_channel_is_missing(): void
    {
        config(['logging.channels.security' => null]);

        Log::shouldReceive('log')->once()->with('info', '[security] login.failed', \Mockery::type('array'));

        SecurityLog::event('login.failed');
    }
}
