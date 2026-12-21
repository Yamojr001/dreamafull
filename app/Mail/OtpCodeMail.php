<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class OtpCodeMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $code,
        public readonly string $language = 'en',
        public readonly int $expiresMinutes = 10,
    ) {}

    public function envelope(): Envelope
    {
        $subject = $this->language === 'ha'
            ? "Lambar tabbatarwa ta Dreama: {$this->code}"
            : "Your Dreama verification code: {$this->code}";

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.otp-code-html',
            text: 'emails.otp-code',
            with: [
                'code' => $this->code,
                'language' => $this->language,
                'expiresMinutes' => $this->expiresMinutes,
            ],
        );
    }
}
