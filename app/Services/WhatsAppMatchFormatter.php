<?php

namespace App\Services;

use App\Models\PropertyListing;
use App\Models\PropertyRequest;
use App\Models\PropertyType;
use App\Models\TransactionType;
use Illuminate\Support\Str;

/**
 * Textos de las variables de las plantillas de WhatsApp de matches
 * (resumen de una solicitud, de un anuncio y su precio).
 */
class WhatsAppMatchFormatter
{
    /** Largo máximo de cada variable de la plantilla. */
    public const MAX_PARAM_LENGTH = 120;

    /**
     * Resumen de una solicitud: tipo, operación, ubicación y presupuesto.
     * Ej.: "Casa en venta en Villa Carlos Paz, hasta USD 120.000".
     */
    public function interest(PropertyRequest $propertyRequest, string $locale): string
    {
        $text = $this->typeAndLocation(
            (string) $propertyRequest->property_type,
            (string) $propertyRequest->transaction_type,
            $propertyRequest->city ?: ($propertyRequest->state ?: $propertyRequest->country),
            $locale,
        );

        $budget = $this->budget($propertyRequest, $locale);

        return $budget ? "{$text}, {$budget}" : $text;
    }

    /**
     * Resumen de un anuncio: tipo, operación y ubicación. Ej.: "Casa en venta en Villa Carlos Paz".
     */
    public function listingSummary(PropertyListing $listing, string $locale): string
    {
        return $this->typeAndLocation(
            (string) $listing->property_type,
            (string) $listing->transaction_type,
            $listing->city ?: ($listing->state ?: $listing->country),
            $locale,
        );
    }

    /**
     * Precio del anuncio ("USD 350.000") o "Consultar" si no tiene.
     */
    public function price(PropertyListing $listing, string $locale): string
    {
        if ((float) $listing->price <= 0) {
            return __('notifications.whatsapp_match.price_on_request', [], $locale);
        }

        return $this->money($listing->currency, $listing->price, $locale);
    }

    /**
     * Meta rechaza variables con saltos de línea, tabulaciones o más de 4 espacios seguidos.
     */
    public function clean(string $value): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return Str::limit($value, self::MAX_PARAM_LENGTH, '…');
    }

    private function typeAndLocation(string $propertyType, string $transactionType, ?string $location, string $locale): string
    {
        $type        = PropertyType::getLabel($propertyType, $locale);
        $transaction = TransactionType::getLabel($transactionType, $locale);

        $text = __('notifications.whatsapp_match.interest', [
            'type'        => Str::ucfirst(mb_strtolower($type)),
            'transaction' => mb_strtolower($transaction),
        ], $locale);

        if ($location) {
            $text .= ' ' . __('notifications.whatsapp_match.location', ['location' => $location], $locale);
        }

        return $text;
    }

    private function budget(PropertyRequest $propertyRequest, string $locale): ?string
    {
        $currency = $propertyRequest->currency;
        $min      = (float) $propertyRequest->min_budget > 0 ? $propertyRequest->min_budget : null;
        $max      = (float) $propertyRequest->max_budget > 0 ? $propertyRequest->max_budget : null;

        return match (true) {
            $min !== null && $max !== null => __('notifications.whatsapp_match.budget_range', [
                'min' => $this->money($currency, $min, $locale),
                'max' => $this->money($currency, $max, $locale),
            ], $locale),
            $max !== null => __('notifications.whatsapp_match.budget_max', ['amount' => $this->money($currency, $max, $locale)], $locale),
            $min !== null => __('notifications.whatsapp_match.budget_min', ['amount' => $this->money($currency, $min, $locale)], $locale),
            default       => null,
        };
    }

    private function money(?string $currency, mixed $amount, string $locale): string
    {
        $number = $locale === 'en'
            ? number_format((float) $amount, 0, '.', ',')
            : number_format((float) $amount, 0, ',', '.');

        return ($currency ?: 'USD') . ' ' . $number;
    }
}
