<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class WeCareNotificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $subjectEmail,
        public string $judul,
        public array $pesan
    ) {}

    public function build()
    {
        return $this->subject($this->subjectEmail)
            ->view('emails.wecare-notification');
    }
}
