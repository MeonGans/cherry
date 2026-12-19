<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class StarsTelegramTest extends TestCase
{
    private const URL = 'https://alpha.example.org/stars/bot/alpha/webhook';

    private const QUESTION = 'testing · @AlphaBot → '.self::URL.'?';

    private const ME = ['ok' => true, 'result' => ['username' => 'AlphaBot', 'is_bot' => true]];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['app.url' => 'https://alpha.example.org', 'stars.bot' => 'alpha',
            'stars.token' => '123:'.bin2hex(random_bytes(24)), 'stars.webhook' => bin2hex(random_bytes(24)),
            'stars.enabled' => true, 'stars.username' => 'AlphaBot']);
        url()->forceRootUrl(config('app.url'));
        url()->forceScheme('https');
    }

    private function info(string $url = '', int $pending = 0): array
    {
        return ['ok' => true, 'result' => ['url' => $url, 'pending_update_count' => $pending,
            'last_error_date' => 1700000000, 'last_error_message' => 'SSL '.config('stars.webhook')]];
    }

    public function test_private_status_dry_run_and_refusals(): void
    {
        $other = $this->info('https://old.example.org/'.config('stars.token').'?secret='.config('stars.webhook'));
        $seq = Http::fakeSequence();
        foreach ([$other, $this->info(), $other, $this->info('', 3), $this->info(), $this->info()] as $info) {
            $seq->push(self::ME)->push($info);
        }
        $cmd = 'stars:telegram:webhook';
        $this->assertSame(0, Artisan::call('stars:telegram:status'));
        $this->assertStringContainsString('TLS', Artisan::output());
        $this->assertStringNotContainsString(config('stars.token'), Artisan::output());
        $this->assertStringNotContainsString(config('stars.webhook'), Artisan::output());
        $this->artisan($cmd)->assertFailed();
        $this->artisan($cmd, ['--apply' => true, '--dry-run' => true])->assertFailed();
        $this->artisan($cmd, ['--dry-run' => true])->assertSuccessful();
        $this->artisan($cmd, ['--apply' => true])->assertFailed();
        $this->artisan($cmd, ['--apply' => true])->assertFailed();
        $this->artisan($cmd, ['--apply' => true])->expectsConfirmation(self::QUESTION, 'no')->assertFailed();
        config(['stars.username' => 'DifferentBot']);
        $this->artisan($cmd, ['--apply' => true])->assertFailed();
        Http::assertSentCount(12);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/setWebhook'));
    }

    public function test_apply_only_after_confirmation_and_verify_result(): void
    {
        $seq = Http::fakeSequence();
        foreach (['', self::URL] as $final) {
            $seq->push(self::ME)->push($this->info())->push($this->info())
                ->push(['ok' => true, 'result' => true])->push($this->info($final));
            $this->artisan('stars:telegram:webhook', ['--apply' => true])
                ->expectsConfirmation(self::QUESTION, 'yes')->assertExitCode($final === '' ? 1 : 0);
        }
        Http::assertSentCount(10);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/setWebhook') && $r->data() === [
            'url' => self::URL, 'secret_token' => config('stars.webhook'), 'allowed_updates' => ['message'], 'drop_pending_updates' => false,
        ]);
    }

    public function test_rejected_welcome_photo_falls_back_to_text_then_pin(): void
    {
        config(['stars.outbound' => true]);
        Http::fakeSequence()->push(['ok' => false, 'error_code' => 400], 400)
            ->push(['ok' => true])->push(['ok' => true]);
        app(\App\Services\Stars\TelegramClient::class)->reply(101, [null, null, 'start']);
        Http::assertSentCount(3);
        $this->assertStringContainsString('Ласкаво просимо', Http::recorded()[1][0]['text']);
        $this->assertStringContainsString('PIN-код', Http::recorded()[2][0]['text']);
    }

    public function test_timeout_is_sanitized_and_delivery_is_unknown(): void
    {
        Http::fake(fn ($r) => throw new ConnectionException($r->url()));
        $this->assertSame(1, Artisan::call('stars:telegram:status'));
        $this->assertStringNotContainsString(config('stars.token'), Artisan::output());
        $this->assertSame('unknown', app(\App\Services\Stars\TelegramClient::class)->deliver(['chat_id' => 1])['status']);
    }
}
