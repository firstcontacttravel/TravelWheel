<?php

namespace App\Mail;

use App\Filament\Resources\HomeDeals\HomeDealResource;
use App\Models\HomeDeal;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Internal: a home page deal leaves the page in 7, 3 or 1 days. To the admins. */
class HomeDealExpiringMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public HomeDeal $deal) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Home page deal '.$this->deal->endsInWords().': '.$this->deal->title);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.home-deal-expiring',
            with: [
                'deal' => $this->deal,
                'when' => $this->deal->endsInWords(),
                'lastDay' => $this->deal->ends_on?->format('l, j F Y'),
                'urgent' => ($this->deal->daysLeft() ?? 99) <= 1,
                'adminUrl' => HomeDealResource::getUrl('edit', ['record' => $this->deal], panel: 'admin'),
            ],
        );
    }
}
