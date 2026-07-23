<?php
namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

// Notice the "implements ShouldQueue" - This is the enterprise secret to fast APIs
class NewDeviceLoginAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $deviceName,
        private readonly string $time
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // We will pass a URL to the frontend where they can click a "Secure My Account" button.
        // The frontend will then hit a backend API to freeze the account.
        $lockdownUrl = config('app.frontend_url') . '/security/freeze-account';

        return (new MailMessage)
            ->subject('Security Alert: New Login to your Lingo Account')
            ->greeting('Hello ' . $notifiable->first_name . ',')
            ->line('We noticed a new login to your Linguaphone Institute account.')
            ->line('Device: ' . $this->deviceName)
            ->line('Time: ' . $this->time)
            ->line('If this was you, you can safely ignore this email.')
            ->line('If you do not recognize this activity, please lock your account immediately to prevent unauthorized access.')
            ->action('Secure My Account', $lockdownUrl)
            ->error(); // Styles the button red to indicate a security warning
    }
}