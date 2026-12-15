<?php

namespace App\Notifications;

use App\Channels\WhatsAppChannel;
use App\Contracts\ProvidesWhatsAppLogContext;
use App\Models\PropertyListing;
use App\Models\PropertyRequest;
use App\Services\WhatsAppMatchFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Aviso por WhatsApp al dueño de una solicitud cuando se publica un anuncio que coincide con ella.
 *
 * Plantilla new_listing_match (nuevo_inmueble / new_listing_match), variables con nombre
 * name, search, listing, price y dos botones URL: el anuncio (/a/{id}) y la solicitud
 * con sus coincidencias (/dashboard/requests/{id}).
 */
class NewListingMatchWhatsAppNotification extends Notification implements ShouldQueue, ProvidesWhatsAppLogContext
{
    use Queueable;

    /** Valor de event_type en whatsapp_message_logs: lo usan los límites de envío. */
    public const EVENT_TYPE = 'match_request';

    public function __construct(
        public readonly int $propertyRequestId,
        public readonly int $propertyListingId,
    ) {}

    public function via(mixed $notifiable): array
    {
        return [WhatsAppChannel::class];
    }

    /**
     * @return array{template: string, language: string, params: array<string, string>, button_params: array<int, string>}|array{}
     */
    public function toWhatsApp(mixed $notifiable): array
    {
        $locale = in_array($notifiable->locale ?? null, ['es', 'en'], true) ? $notifiable->locale : 'es';

        $propertyRequest = PropertyRequest::find($this->propertyRequestId);
        $listing         = PropertyListing::find($this->propertyListingId);
        $templateConfig  = config("whatsapp.templates.new_listing_match.{$locale}");

        if (! $propertyRequest || ! $listing || empty($templateConfig)) {
            return [];
        }

        $formatter = app(WhatsAppMatchFormatter::class);

        $params = [
            'name'    => $notifiable->name ?: __('notifications.whatsapp_match.requester_fallback', [], $locale),
            'search'  => $formatter->interest($propertyRequest, $locale),
            'listing' => $formatter->listingSummary($listing, $locale),
            'price'   => $formatter->price($listing, $locale),
        ];

        return [
            'template'      => $templateConfig['name'],
            'language'      => $templateConfig['language'],
            'params'        => array_map(fn (string $value) => $formatter->clean($value), $params),
            'button_params' => [
                0 => (string) $listing->id,
                1 => (string) $propertyRequest->id,
            ],
        ];
    }

    /**
     * @return array{event_type: string, property_listing_id: int, property_request_id: int}
     */
    public function getWhatsAppLogContext(): array
    {
        return [
            'event_type'          => self::EVENT_TYPE,
            'property_listing_id' => $this->propertyListingId,
            'property_request_id' => $this->propertyRequestId,
        ];
    }
}
