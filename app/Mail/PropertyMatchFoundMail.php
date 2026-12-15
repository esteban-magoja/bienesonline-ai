<?php

namespace App\Mail;

use App\Models\PropertyListing;
use App\Models\PropertyRequest;
use App\Models\User;
use App\Services\SeoService;
use App\Services\WhatsAppMatchFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class PropertyMatchFoundMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * Create a new message instance.
     */
    public function __construct(
        public User $user,
        public PropertyRequest $request,
        public PropertyListing $property,
        public ?int $matchScore = null,
        public ?array $matchReasons = null
    ) {
        //
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $locale = in_array($this->user->locale, ['es', 'en'], true) ? $this->user->locale : 'es';
        app()->setLocale($locale);

        return new Envelope(
            subject: __('emails.property_match.subject'),
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        $locale = in_array($this->user->locale, ['es', 'en'], true) ? $this->user->locale : 'es';
        app()->setLocale($locale);

        $formatter = app(WhatsAppMatchFormatter::class);

        return new Content(
            markdown: "emails.{$locale}.property-match-found",
            with: [
                'user'        => $this->user,
                'request'     => $this->request,
                'property'    => $this->property,
                'matchScore'  => $this->matchScore,
                'summary'     => $formatter->listingSummary($this->property, $locale),
                'price'       => $formatter->price($this->property, $locale),
                'features'    => $this->features($locale),
                'imageUrl'    => $this->imageUrl(),
                'propertyUrl' => app(SeoService::class)->generatePropertyUrl($this->property, $locale) . '?' . http_build_query([
                    'utm_source'   => 'email',
                    'utm_medium'   => 'notification',
                    'utm_campaign' => 'new_listing_match',
                ]),
                'reasons'     => $this->reasons($locale),
            ]
        );
    }

    /**
     * Superficie, dormitorios y baños del anuncio. Ej.: "180 m² · 3 dormitorios · 2 baños".
     */
    private function features(string $locale): string
    {
        $features = [];

        if ((float) $this->property->area > 0) {
            $features[] = number_format((float) $this->property->area, 0, $locale === 'en' ? '.' : ',', $locale === 'en' ? ',' : '.') . ' m²';
        }

        if ((int) $this->property->bedrooms > 0) {
            $features[] = trans_choice('emails.property_match.bedrooms', (int) $this->property->bedrooms, [], $locale);
        }

        if ((int) $this->property->bathrooms > 0) {
            $features[] = trans_choice('emails.property_match.bathrooms', (int) $this->property->bathrooms, [], $locale);
        }

        return implode(' · ', $features);
    }

    /**
     * URL absoluta de la imagen principal (o la primera) del anuncio.
     */
    private function imageUrl(): ?string
    {
        $image = $this->property->primaryImage ?? $this->property->firstImage;

        if (! $image?->image_path) {
            return null;
        }

        return str_starts_with($image->image_path, 'http')
            ? $image->image_path
            : Storage::disk('public')->url($image->image_path);
    }

    /**
     * Motivos del match traducidos. PropertyMatchingService los devuelve como textos fijos
     * en español; la similitud semántica se omite (es un dato técnico).
     *
     * @return array<int, string>
     */
    private function reasons(string $locale): array
    {
        $keys = [
            'Tipo de propiedad coincide'    => 'property_type',
            'Tipo de operación coincide'    => 'transaction_type',
            'Precio dentro del presupuesto' => 'price',
            'Ciudad coincide'               => 'city',
            'Provincia coincide'            => 'state',
            'Habitaciones suficientes'      => 'bedrooms',
            'Baños suficientes'             => 'bathrooms',
            'Área suficiente'               => 'area',
        ];

        return collect($this->matchReasons ?? [])
            ->map(fn ($reason) => $keys[$reason] ?? null)
            ->filter()
            ->map(fn (string $key) => __("emails.property_match.reasons.{$key}", [], $locale))
            ->values()
            ->all();
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
