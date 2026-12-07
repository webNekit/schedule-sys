<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Notification\NotificationChannelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('services.telegram.bot_token', 'test-token');
    config()->set('services.telegram.api_url', 'https://api.telegram.org');

    $this->service = app(NotificationChannelService::class);
});

it('sends an email when the user opted in', function () {
    // Mail::fake() не отслеживает Mail::raw(), поэтому подменяем сам мейлер.
    Mail::spy();

    $user = User::factory()->create(['notify_email' => true]);

    expect($this->service->sendEmail($user, 'Тема', 'Текст'))->toBeTrue();

    Mail::shouldHaveReceived('raw')->once();
});

it('skips email when the user did not opt in', function () {
    Mail::spy();

    $user = User::factory()->create(['notify_email' => false]);

    expect($this->service->sendEmail($user, 'Тема', 'Текст'))->toBeFalse();

    Mail::shouldNotHaveReceived('raw');
});

it('sends a telegram message when chat id and opt-in are present', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);

    $user = User::factory()->create([
        'notify_telegram' => true,
        'telegram_chat_id' => '123456',
    ]);

    expect($this->service->sendTelegram($user, 'Заголовок', 'Сообщение'))->toBeTrue();

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/bottest-token/sendMessage')
            && $request['chat_id'] === '123456'
            && str_contains($request['text'], 'Заголовок')
            && str_contains($request['text'], 'Сообщение');
    });
});

it('skips telegram without opt-in, chat id or bot token', function () {
    Http::fake();

    $noOptIn = User::factory()->create(['notify_telegram' => false, 'telegram_chat_id' => '123']);
    $noChat = User::factory()->create(['notify_telegram' => true, 'telegram_chat_id' => null]);

    expect($this->service->sendTelegram($noOptIn, 'Т', 'С'))->toBeFalse()
        ->and($this->service->sendTelegram($noChat, 'Т', 'С'))->toBeFalse();

    config()->set('services.telegram.bot_token', null);
    $noToken = User::factory()->create(['notify_telegram' => true, 'telegram_chat_id' => '123']);
    expect($this->service->sendTelegram($noToken, 'Т', 'С'))->toBeFalse();

    Http::assertNothingSent();
});

it('reports telegram failure when the api returns an error', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 400)]);

    $user = User::factory()->create(['notify_telegram' => true, 'telegram_chat_id' => '123']);

    expect($this->service->sendTelegram($user, 'Т', 'С'))->toBeFalse();
});

it('sends telegram to a raw chat id', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);

    expect($this->service->sendTelegramToChat('777', 'Т', 'С'))->toBeTrue()
        ->and($this->service->sendTelegramToChat('', 'Т', 'С'))->toBeFalse();

    Http::assertSent(fn ($request) => $request['chat_id'] === '777');
});

it('dispatches to both channels and reports per-channel results', function () {
    Mail::spy();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true], 200)]);

    $user = User::factory()->create([
        'notify_email' => true,
        'notify_telegram' => true,
        'telegram_chat_id' => '42',
    ]);

    $result = $this->service->dispatch($user, 'Тема', 'Текст');

    expect($result)->toBe(['email' => true, 'telegram' => true]);

    Mail::shouldHaveReceived('raw')->once();
    Http::assertSentCount(1);
});
