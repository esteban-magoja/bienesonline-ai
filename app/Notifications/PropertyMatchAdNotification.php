<?php

namespace App\Notifications;

use App\Channels\WhatsAppChannel;
use App\Contracts\ProvidesWhatsAppLogContext;
use App\Models\PropertyRequest;
use App\Models\PropertyType;
use App\Models\TransactionType;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Aviso por WhatsApp al dueño de un anuncio cuando una solicitud nueva coincide con él.
 *
 * Con solicitud y anuncio usa las plantillas con datos del interesado:
 * - match_ad_contact (match_consulta / match_contact): dueños con acceso premium, incluye el contacto.
 * - match_ad_notice (match_aviso / match_notice): dueños sin premium, sin datos de contacto.
 * Ambas llevan un botón al match del anuncio. Sin solicitud o anuncio (o si la solicitud
 * ya no existe) se usa la plantilla general match_ad.
 */
class PropertyMatchAdNotification extends Notification implements ShouldQueue, ProvidesWhatsAppLogContext
{
    use Queueable;

    /** Largo máximo de cada variable de la plantilla. */
    private const MAX_PARAM_LENGTH = 120;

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
            'params'        => array_map(fn (string $value) => $this->cleanParam($value), $params),
            'button_params' => [0 => (string) $this->propertyListingId],
        ];
    }

    /**
     * Texto de "Interesado en": tipo, operación, ubicación y presupuesto de la solicitud.
     * Ej.: "Casa en venta en Villa Carlos Paz, hasta USD 120.000".
     */
    public function interest(PropertyRequest $propertyRequest, string $locale): string
    {
        $type        = PropertyType::getLabel((string) $propertyRequest->property_type, $locale);
        $transaction = TransactionType::getLabel((string) $propertyRequest->transaction_type, $locale);

        $text = __('notifications.whatsapp_match.interest', [
            'type'        => Str::ucfirst(mb_strtolower($type)),
            'transaction' => mb_strtolower($transaction),
        ], $locale);

        $location = $propertyRequest->city ?: ($propertyRequest->state ?: $propertyRequest->country);

        if ($location) {
            $text .= ' ' . __('notifications.whatsapp_match.location', ['location' => $location], $locale);
        }

        $budget = $this->budget($propertyRequest, $locale);

        return $budget ? "{$text}, {$budget}" : $text;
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

    private function budget(PropertyRequest $propertyRequest, string $locale): ?string
    {
        $currency = $propertyRequest->currency ?: 'USD';
        $format   = fn ($amount) => $currency . ' ' . ($locale === 'en'
            ? number_format((float) $amount, 0, '.', ',')
            : number_format((float) $amount, 0, ',', '.'));

        $min = (float) $propertyRequest->min_budget > 0 ? $propertyRequest->min_budget : null;
        $max = (float) $propertyRequest->max_budget > 0 ? $propertyRequest->max_budget : null;

        return match (true) {
            $min !== null && $max !== null => __('notifications.whatsapp_match.budget_range', ['min' => $format($min), 'max' => $format($max)], $locale),
            $max !== null                  => __('notifications.whatsapp_match.budget_max', ['amount' => $format($max)], $locale),
            $min !== null                  => __('notifications.whatsapp_match.budget_min', ['amount' => $format($min)], $locale),
            default                        => null,
        };
    }

    /**
     * Meta rechaza variables con saltos de línea, tabulaciones o más de 4 espacios seguidos.
     */
    private function cleanParam(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return Str::limit($value, self::MAX_PARAM_LENGTH, '…');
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
