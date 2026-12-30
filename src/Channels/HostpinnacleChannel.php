<?php

namespace Itsmurumba\Otp\Channels;

use Itsmurumba\Otp\Contracts\ChannelInterface;
use Itsmurumba\Otp\Support\SafeError;
use Illuminate\Support\Facades\Log;

class HostpinnacleChannel implements ChannelInterface
{
    /**
     * Send the OTP via Hostpinnacle SMS
     *
     * @param string $recipient Phone number with country code
     * @param string $otp
     * @param array $data
     * @return bool
     */
    public function send(string $recipient, string $otp, array $data = []): bool
    {
        try {
            $mobile = ltrim($recipient, '+');

            // Hostpinnacle takes a comma-separated list, which would send the code to several people
            if (!ctype_digit($mobile)) {
                Log::error('Failed to send OTP via Hostpinnacle: the recipient is not one phone number');
                return false;
            }

            $message = $data['message'] ?? "Your OTP code is: {$otp}";
            $message = str_replace('{otp}', $otp, $message);

            $response = app('hostpinnacle')->sendQuickSMS([
                'mobile' => $mobile,
                'msg' => $message,
            ]);

            // Hostpinnacle can refuse a message with HTTP 200
            if (!$response->successful() || $response->json('status') !== 'success') {
                Log::error('Failed to send Hostpinnacle OTP', [
                    'status' => $response->status(),
                ]);
                return false;
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to send OTP via Hostpinnacle: ' . SafeError::describe($e));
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
        return 'hostpinnacle';
    }
}
