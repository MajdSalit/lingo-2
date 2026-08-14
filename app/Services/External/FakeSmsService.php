<?php

namespace App\Services\External;

use App\Interfaces\SmsProviderInterface;
use Illuminate\Support\Facades\Log;

class FakeSmsService implements SmsProviderInterface
{
    public function sendSms(string $phoneNumber, string $message): bool
    {
        Log::info("FAKE SMS SENT TO: {$phoneNumber}. Message: {$message}");

        return true;
    }
}
