<?php

namespace Itsmurumba\Otp\Channels;

use Itsmurumba\Otp\Contracts\ChannelInterface;
use Itsmurumba\Otp\Support\SafeError;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsChannel implements ChannelInterface
{
    /**
     * Send the OTP via SMS
     *
     * @param string $recipient
     * @param string $otp
     * @param array $data
     * @return bool
     */
    public function send(string $recipient, string $otp, array $data = []): bool
    {
        try {
            $apiKey = config('otp.channels.sms.api_key');
            $apiUrl = config('otp.channels.sms.api_url');

            if (empty($apiKey) || empty($apiUrl)) {
                Log::error('Failed to send OTP via SMS: SMS API credentials are not configured');
                return false;
            }

            $message = $data['message'] ?? "Your OTP code is: {$otp}";
            $message = str_replace('{otp}', $otp, $message);

            $response = Http::post($apiUrl, [
                'to' => $recipient,
                'message' => $message,
                'api_key' => $apiKey,
            ]);

            if (!$response->successful()) {
                Log::error('Failed to send SMS OTP', [
                    'status' => $response->status(),
                ]);
                return false;
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to send OTP via SMS: ' . SafeError::describe($e));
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
        return 'sms';
    }
} 