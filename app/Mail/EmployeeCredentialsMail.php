<?php

namespace App\Mail;

use App\Modules\Employee\Models\Employee;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EmployeeCredentialsMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Employee $employee,
        public readonly string $nikLogin,
        public readonly string $plainPassword,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Akses Login EPMS — PT YoungHyun Star ('.$this->nikLogin.')',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.employee-credentials',
        );
    }
}
