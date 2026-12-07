<?php

declare(strict_types=1);

namespace App\Http\Livewire\Profile;

use App\Services\Notification\NotificationChannelService;
use Livewire\Attributes\Layout;
use Livewire\Component;

class NotificationSettings extends Component
{
    public string $telegramChatId = '';

    public bool $notifyEmail = true;

    public bool $notifyTelegram = false;

    public function mount(): void
    {
        $user = auth()->user();

        $this->telegramChatId = (string) ($user->telegram_chat_id ?? '');
        $this->notifyEmail = (bool) $user->notify_email;
        $this->notifyTelegram = (bool) $user->notify_telegram;
    }

    public function save(): void
    {
        $this->validate([
            'telegramChatId' => 'nullable|string|max:64',
            'notifyEmail' => 'boolean',
            'notifyTelegram' => 'boolean',
        ]);

        if ($this->notifyTelegram && blank($this->telegramChatId)) {
            $this->addError('telegramChatId', 'Укажите chat_id, чтобы получать уведомления в Telegram.');

            return;
        }

        auth()->user()->update([
            'telegram_chat_id' => $this->telegramChatId ?: null,
            'notify_email' => $this->notifyEmail,
            'notify_telegram' => $this->notifyTelegram,
        ]);

        session()->flash('message', 'Настройки уведомлений сохранены.');
    }

    public function sendTest(NotificationChannelService $channels): void
    {
        $user = auth()->user();
        $title = 'Проверка уведомлений';
        $message = 'Тестовое сообщение из системы управления учебным процессом.';

        $result = $channels->dispatch($user, $title, $message);

        if ($result['email'] || $result['telegram']) {
            session()->flash('message', 'Тестовое уведомление отправлено: '.implode(', ', array_keys(array_filter($result))).'.');
        } else {
            session()->flash('error', 'Ни один канал не отправлен — проверьте настройки и доступность каналов.');
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.profile.notification-settings', [
            'telegramConfigured' => filled(config('services.telegram.bot_token')),
        ]);
    }
}
