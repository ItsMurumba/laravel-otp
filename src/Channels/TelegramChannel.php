<?php

namespace Itsmurumba\Otp\Channels;

use Itsmurumba\Otp\Contracts\ChannelInterface;
use Itsmurumba\Otp\Support\SafeError;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramChannel implements ChannelInterface
{
    /**
     * Send the OTP via Telegram
     *
     * @param string $recipient Telegram chat ID
     * @param string $otp
     * @param array $data
     * @return bool
     */
    public function send(string $recipient, string $otp, array $data = []): bool
    {
        try {
            $botToken = config('otp.channels.telegram.bot_token');

            if (empty($botToken)) {
                Log::error('Failed to send OTP to Telegram: Telegram bot token is not configured');
                return false;
            }

            $message = $data['message'] ?? "Your OTP code is: {$otp}";
            $message = str_replace('{otp}', $otp, $message);

            $response = Http::post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                'chat_id' => $recipient,
                'text' => $message,
            ]);

            if (!$response->successful()) {
                Log::error('Failed to send Telegram OTP', [
                    'status' => $response->status(),
                ]);
                return false;
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to send OTP to Telegram: ' . SafeError::describe($e));
            return false;
        }
    }

    /**
     * Get the channel name
     *
     * @return string
     */
    public function getName(): string
    {
        return 'telegram';
    }
}
