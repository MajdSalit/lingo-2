<?php

namespace App\Interfaces;

interface SmsProviderInterface
{
    public function sendSms(string $phoneNumber, string $message): bool;
}
