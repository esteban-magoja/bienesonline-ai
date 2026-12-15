<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use App\Channels\WhatsAppChannel;

class PhoneVerificationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Meta rechaza la variable del nombre de esta plantilla si supera 30 caracteres. */
    public const MAX_NAME_LENGTH = 30;

    public function via(mixed $notifiable): array
    {
        return [WhatsAppChannel::class];
    }

    /**
     * Devuelve el template de verificación con sus parámetros.
     *
     * Estructura del template en Meta Business Suite:
     *   Body {{1}} → nombre del usuario
     *   Body {{2}} → texto descriptivo (ej: "número de teléfono")
     *   Botón URL dinámico {{1}} → URL completa de verificación
     */
    public function toWhatsApp(mixed $notifiable): array
    {
        $locale = $notifiable->locale ?? app()->getLocale();
        $locale = in_array($locale, ['es', 'en']) ? $locale : 'es';

        $templateConfig = config("whatsapp.templates.verify.{$locale}");

        $phoneLabel = $locale === 'en' ? 'phone number' : 'número de teléfono';

        $verificationUrl = $notifiable->movil_verification_token;

        return [
            'template'      => $templateConfig['name'],
            'language'      => $templateConfig['language'],
            'params'        => [
                self::nameParam((string) $notifiable->name),
                $phoneLabel,
            ],
            'button_params' => [
                0 => $verificationUrl,
            ],
        ];
    }

    /**
     * Nombre para la plantilla, sin espacios sobrantes y de hasta 30 caracteres: si no entra
     * completo, las primeras palabras que entren ("Marcia Suyapa Hernandez Aranda" → "Marcia Suyapa Hernandez").
     */
    public static function nameParam(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if (mb_strlen($name) <= self::MAX_NAME_LENGTH) {
            return $name;
        }

        $result = '';

        foreach (explode(' ', $name) as $word) {
            $candidate = $result === '' ? $word : "{$result} {$word}";

            if (mb_strlen($candidate) > self::MAX_NAME_LENGTH) {
                break;
            }

            $result = $candidate;
        }

        // Una sola palabra más larga que el límite
        return $result !== '' ? $result : mb_substr($name, 0, self::MAX_NAME_LENGTH);
    }
}
