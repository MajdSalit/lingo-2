<?php

namespace App\Services\External;

use App\Interfaces\SmsProviderInterface;
use Illuminate\Support\Facades\Http;

class SyriaTelSmsService implements SmsProviderInterface
{
    public function sendSms(string $phoneNumber, string $message): bool
    {
        // The actual API call to the specific provider
        $response = Http::post('https://api.syriatel.com/send', [
            'to' => $phoneNumber,
            'body' => $message,
        ]);

        return $response->successful();
    }
}
