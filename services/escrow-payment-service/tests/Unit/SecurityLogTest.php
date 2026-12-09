<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SecurityLog;
use Tests\TestCase;

final class SecurityLogTest extends TestCase
{
    public function test_clean_removes_control_chars_and_truncates(): void
    {
        $dirty = "admin\n{\"event\":\"login.success\"}\r\t" . str_repeat('a', 1000);
        $clean = SecurityLog::clean($dirty);

        $this->assertStringNotContainsString("\n", $clean);
        $this->assertStringNotContainsString("\r", $clean);
        $this->assertLessThanOrEqual(512, mb_strlen($clean));
    }

    public function test_hash_depends_on_pepper_and_normalizes_input(): void
    {
        config(['security.log_pepper' => 'p1']);
        $a = SecurityLog::hashIdentifier('A@x.com');
        $this->assertSame($a, SecurityLog::hashIdentifier(' a@X.com '));

        config(['security.log_pepper' => 'p2']);
        $this->assertNotSame($a, SecurityLog::hashIdentifier('a@x.com'));
    }

    public function test_hash_is_fail_closed_without_pepper(): void
    {
        config(['security.log_pepper' => null]);
        $this->assertSame('[no-pepper]', SecurityLog::hashIdentifier('a@x.com'));
    }

    public function test_sensitive_keys_are_masked(): void
    {
        $keys = ['password', 'user_pin', 'access_token', 'refresh_token', 'Set-Cookie', 'pepper',
                 'credentials', 'session_id', 'jwt', 'private_key', 'webhook_secret'];

        foreach ($keys as $key) {
            $this->assertSame('[masked]', SecurityLog::sanitize([$key => 'x'])[$key], $key);
        }

        $this->assertSame('login', SecurityLog::sanitize(['route' => 'login'])['route']);
    }

    public function test_sanitize_limits_depth_and_key_count(): void
    {
        $out = SecurityLog::sanitize(['a' => ['b' => ['c' => ['d' => 1]]]]);
        $this->assertSame('[nested]', $out['a']['b']['c']);

        $many = array_fill_keys(array_map(fn ($i) => "k$i", range(1, 30)), 'v');
        $this->assertCount(20, SecurityLog::sanitize($many));
    }

    public function test_sanitize_replaces_non_scalar_values(): void
    {
        $out = SecurityLog::sanitize(['obj' => new \stdClass(), 'n' => 5, 'b' => true, 'z' => null]);

        $this->assertSame('[unsupported]', $out['obj']);
        $this->assertSame(5, $out['n']);
        $this->assertTrue($out['b']);
        $this->assertNull($out['z']);
    }
}
