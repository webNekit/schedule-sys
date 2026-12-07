<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Доставка уведомлений во внешние каналы: Telegram и Email.
 *
 * Сервис отвязан от модели Notification — принимает уже сформированные
 * заголовок и текст. Каналы выбираются по персональным настройкам пользователя
 * (notify_telegram / notify_email, telegram_chat_id), поэтому отсутствие
 * согласия или идентификатора молча пропускается.
 */
class NotificationChannelService
{
    /**
     * Отправляет уведомление во все включённые пользователем каналы.
     *
     * @return array{email: bool, telegram: bool}
     */
    public function dispatch(User $user, string $title, string $message): array
    {
        return [
            'email' => $this->sendEmail($user, $title, $message),
            'telegram' => $this->sendTelegram($user, $title, $message),
        ];
    }

    public function sendEmail(User $user, string $title, string $message): bool
    {
        if (! $user->notify_email || blank($user->email)) {
            return false;
        }

        try {
            Mail::raw($message, function ($mail) use ($user, $title): void {
                $mail->to($user->email)->subject($title);
            });

            return true;
        } catch (\Throwable $e) {
            Log::warning('Не удалось отправить email-уведомление', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function sendTelegram(User $user, string $title, string $message): bool
    {
        if (! $user->notify_telegram || blank($user->telegram_chat_id)) {
            return false;
        }

        $token = config('services.telegram.bot_token');
        if (blank($token)) {
            return false;
        }

        $apiUrl = rtrim((string) config('services.telegram.api_url'), '/');
        $text = "*{$title}*\n\n{$message}";

        try {
            $response = Http::timeout(10)->post("{$apiUrl}/bot{$token}/sendMessage", [
                'chat_id' => $user->telegram_chat_id,
                'text' => $text,
                'parse_mode' => 'Markdown',
                'disable_web_page_preview' => true,
            ]);

            if ($response->failed()) {
                Log::warning('Telegram API вернул ошибку', [
                    'user_id' => $user->id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('Не удалось отправить Telegram-уведомление', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Отправляет сообщение в Telegram по прямому chat_id (без привязки к User).
     */
    public function sendTelegramToChat(string $chatId, string $title, string $message): bool
    {
        $token = config('services.telegram.bot_token');
        if (blank($token) || blank($chatId)) {
            return false;
        }

        $apiUrl = rtrim((string) config('services.telegram.api_url'), '/');

        try {
            return Http::timeout(10)->post("{$apiUrl}/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => "*{$title}*\n\n{$message}",
                'parse_mode' => 'Markdown',
                'disable_web_page_preview' => true,
            ])->successful();
        } catch (\Throwable $e) {
            Log::warning('Не удалось отправить Telegram-сообщение в чат', [
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
