<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sends a plain-text SMS. `SMS_DRIVER=twilio` sends through Twilio's REST
 * API; the default `log` driver only writes the message to the log, so
 * local/dev environments never send real texts.
 */
class SmsService
{
    public function send(string $phoneNumber, string $message): void
    {
        $driver = config('services.sms.driver', 'log');

        if ($driver === 'twilio') {
            $this->sendViaTwilio($phoneNumber, $message);

            return;
        }

        Log::info('SMS (log driver)', ['to' => $phoneNumber, 'message' => $message]);
    }

    private function sendViaTwilio(string $phoneNumber, string $message): void
    {
        $sid = config('services.sms.twilio_sid');
        $token = config('services.sms.twilio_token');
        $from = config('services.sms.twilio_from');

        if (! $sid || ! $token || ! $from) {
            throw new RuntimeException('Twilio SMS is not configured.');
        }

        Http::asForm()
            ->withBasicAuth($sid, $token)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", [
                'To' => $phoneNumber,
                'From' => $from,
                'Body' => $message,
            ])
            ->throw();
    }
}
