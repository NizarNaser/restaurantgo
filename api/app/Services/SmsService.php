<?php

namespace App\Services;

use App\Exceptions\SmsSendFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The only place that talks to an SMS provider — swapping Twilio for
 * Plivo/Sinch later means changing this class alone.
 *
 * SMS_MODE=dev (the default) never sends anything: the message is written
 * to the log. SMS_MODE=live sends through a Twilio Messaging Service, whose
 * sender pool holds the Alphanumeric Sender ID (no purchased number).
 */
class SmsService
{
    public function mode(): string
    {
        return config('services.sms.mode') === 'live' ? 'live' : 'dev';
    }

    /**
     * Sends one text message to an E.164 phone number.
     *
     * @return string|null the provider's message id (null in dev mode)
     *
     * @throws SmsSendFailed with a message safe to show staff (never credentials)
     */
    public function sendSms(string $phone, string $message): ?string
    {
        if ($this->mode() === 'dev') {
            Log::info('SMS (dev mode, not sent)', ['to' => $phone, 'message' => $message]);

            return null;
        }

        return $this->sendViaTwilio($phone, $message);
    }

    private function sendViaTwilio(string $phone, string $message): string
    {
        $accountSid = config('services.sms.twilio_account_sid');
        $authToken = config('services.sms.twilio_auth_token');
        $serviceSid = config('services.sms.twilio_messaging_service_sid');

        if (! $accountSid || ! $authToken || ! $serviceSid) {
            throw new SmsSendFailed('SMS sending is not configured (Twilio account or Messaging Service missing).');
        }

        try {
            $response = Http::asForm()
                ->withBasicAuth($accountSid, $authToken)
                ->timeout(15)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json", [
                    'To' => $phone,
                    'MessagingServiceSid' => $serviceSid,
                    'Body' => $message,
                ]);
        } catch (ConnectionException) {
            throw new SmsSendFailed('Could not reach the SMS provider. Try again in a moment.');
        }

        if ($response->failed() || ! $response->json('sid')) {
            // Twilio's own error code + text (e.g. 21211 invalid "To") — the
            // response body never contains the auth token.
            $code = $response->json('code');
            $text = $response->json('message') ?? "HTTP {$response->status()}";

            throw new SmsSendFailed(trim(($code ? "Twilio {$code}: " : '').$text));
        }

        return (string) $response->json('sid');
    }
}
