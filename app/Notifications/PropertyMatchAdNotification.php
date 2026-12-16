<?php

namespace App\Notifications;

use App\Channels\WhatsAppChannel;
use App\Contracts\ProvidesWhatsAppLogContext;
use App\Models\PropertyRequest;
use App\Models\User;
use App\Services\WhatsAppMatchFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Aviso por WhatsApp al dueño de un anuncio cuando una solicitud nueva coincide con él.
 *
 * Con solicitud y anuncio usa las plantillas con datos del interesado:
 * - match_ad_contact (coincidencia_anuncio / match_contact): dueños con acceso premium, incluye el contacto.
 * - match_ad_notice (coincidencia_aviso / match_notice): dueños sin premium, sin datos de contacto.
 * Ambas llevan un botón al match del anuncio. Sin solicitud o anuncio (o si la solicitud
 * ya no existe) se usa la plantilla general match_ad.
 */
class PropertyMatchAdNotification extends Notification implements ShouldQueue, ProvidesWhatsAppLogContext
{
    use Queueable;

    public function __construct(
        public readonly ?int $propertyRequestId = null,
        public readonly ?int $propertyListingId = null,
    ) {}

    public function via(mixed $notifiable): array
    {
        return [WhatsAppChannel::class];
    }

    /**
     * @return array{template: string, language: string, params: array<string, string>, button_params?: array<int, string>}|array{}
     */
    public function toWhatsApp(mixed $notifiable): array
    {
        $locale = $notifiable->locale ?? app()->getLocale();
        $locale = in_array($locale, ['es', 'en']) ? $locale : 'es';

        $propertyRequest = $this->propertyRequestId && $this->propertyListingId
            ? PropertyRequest::with('user')->find($this->propertyRequestId)
            : null;

        if (! $propertyRequest) {
            return $this->genericMessage($locale);
        }

        $hasPremiumAccess = method_exists($notifiable, 'hasPremiumAccess') && $notifiable->hasPremiumAccess();
        $templateKey      = $hasPremiumAccess ? 'match_ad_contact' : 'match_ad_notice';

        $templateConfig = config("whatsapp.templates.{$templateKey}.{$locale}")
            ?? config("whatsapp.templates.{$templateKey}.es");

        if (empty($templateConfig)) {
            return $this->genericMessage($locale);
        }

        $requester     = $this->requesterUser($propertyRequest);
        $requesterName = $propertyRequest->client_name ?: $requester?->name;

        $params = [
            'owner_name' => $this->ownerName($notifiable, $locale),
            'name'       => $requesterName
                ?: __($hasPremiumAccess ? 'notifications.whatsapp_match.not_provided' : 'notifications.whatsapp_match.unknown_name', [], $locale),
        ];

        if ($hasPremiumAccess) {
            $params['contact'] = $this->contact($propertyRequest, $requester, $locale);
        }

        $params['interest'] = $this->interest($propertyRequest, $locale);

        return [
            'template'      => $templateConfig['name'],
            'language'      => $templateConfig['language'],
            'params'        => array_map(fn (string $value) => app(WhatsAppMatchFormatter::class)->clean($value), $params),
            'button_params' => [0 => (string) $this->propertyListingId],
        ];
    }

    /**
     * Texto de "Interesado en": tipo, operación, ubicación y presupuesto de la solicitud.
     * Ej.: "Casa en venta en Villa Carlos Paz, hasta USD 120.000".
     */
    public function interest(PropertyRequest $propertyRequest, string $locale): string
    {
        return app(WhatsAppMatchFormatter::class)->interest($propertyRequest, $locale);
    }

    /**
     * @return array{template: string, language: string, params: array{}}|array{}
     */
    private function genericMessage(string $locale): array
    {
        $templateConfig = config("whatsapp.templates.match_ad.{$locale}")
            ?? config('whatsapp.templates.match_ad.es');

        if (empty($templateConfig)) {
            return [];
        }

        return [
            'template' => $templateConfig['name'],
            'language' => $templateConfig['language'],
            'params'   => [],
        ];
    }

    private function ownerName(mixed $notifiable, string $locale): string
    {
        return $notifiable->name
            ?: ($notifiable->agency ?: __('notifications.whatsapp_match.owner_fallback', [], $locale));
    }

    /**
     * Usuario dueño de la solicitud, para completar los datos que falten en client_*.
     * Las solicitudes legacy pertenecen al usuario de importación: sus datos no son del interesado.
     */
    private function requesterUser(PropertyRequest $propertyRequest): ?User
    {
        if ((int) $propertyRequest->user_id === (int) config('import.legacy_requests_user_id')) {
            return null;
        }

        return $propertyRequest->user;
    }

    /**
     * Teléfono del interesado y, si no tiene, su email (mismo orden que el panel de matches).
     */
    private function contact(PropertyRequest $propertyRequest, ?User $requester, string $locale): string
    {
        return $propertyRequest->client_phone
            ?: $requester?->movil
            ?: $propertyRequest->client_email
            ?: $requester?->email
            ?: __('notifications.whatsapp_match.not_provided', [], $locale);
    }

    /**
     * @return array{event_type: string, property_listing_id: int|null, property_request_id: int|null}
     */
    public function getWhatsAppLogContext(): array
    {
        return [
            'event_type'          => 'match_ad',
            'property_listing_id' => $this->propertyListingId,
            'property_request_id' => $this->propertyRequestId,
        ];
    }
}
