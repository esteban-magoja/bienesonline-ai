<?php

namespace App\Listeners;

use App\Events\PropertyListingCreated;
use App\Models\PropertyListing;
use App\Models\User;
use App\Models\WhatsAppMessageLog;
use App\Notifications\NewListingMatchWhatsAppNotification;
use App\Services\PropertyMatchingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Avisa por WhatsApp a los dueños de solicitudes cuando se publica, importa o reactiva
 * un anuncio que coincide (el email lo envía NotifyMatchingRequests).
 *
 * Límites para no saturar: score >= matching.whatsapp_requesters.min_score, nunca el mismo
 * anuncio dos veces al mismo usuario, máximo max_per_day por día y max_per_week en 7 días,
 * solo en el horario whatsapp.match_notification_hours y sin anuncios reactivados creados hace más de max_listing_age_days.
 * Excluye solicitudes legacy y las del propio dueño del anuncio. Requiere opt-in y móvil verificado.
 */
class NotifyMatchingRequestsByWhatsApp implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * Fuera de horario el job se re-encola con release(), lo que consume un intento
     * (el cron de producción corre con --tries=1).
     */
    public int $tries = 3;

    /** Ante una excepción real, falla al primer intento. */
    public int $maxExceptions = 1;

    public function __construct(private PropertyMatchingService $matchingService) {}

    public function handle(PropertyListingCreated $event): void
    {
        if (! config('whatsapp.enabled')) {
            return;
        }

        if ($this->isOutsideTimeWindow()) {
            return;
        }

        $listing = $event->listing;

        if (! $this->isNotifiable($listing)) {
            return;
        }

        $settings     = config('matching.whatsapp_requesters');
        $legacyUserId = (int) config('import.legacy_requests_user_id', 1);

        try {
            // Un aviso por usuario: su solicitud de mayor score
            $bestRequestByUser = $this->matchingService->getAllMatchesForListing($listing)
                ->filter(fn ($request) => ($request->match_score ?? 0) >= $settings['min_score'])
                ->reject(fn ($request) => (int) $request->user_id === $legacyUserId)
                ->reject(fn ($request) => (int) $request->user_id === (int) $listing->user_id)
                ->sortByDesc('match_score')
                ->unique('user_id');

            Log::info("NotifyMatchingRequestsByWhatsApp: PropertyListing #{$listing->id} con {$bestRequestByUser->count()} solicitantes (score >= {$settings['min_score']}).");

            foreach ($bestRequestByUser as $request) {
                $this->notifyRequester($request, $listing, $settings);
            }
        } catch (\Exception $e) {
            Log::error("NotifyMatchingRequestsByWhatsApp: error con PropertyListing #{$listing->id}: {$e->getMessage()}");
        }
    }

    /**
     * @param  array{min_score: int, max_per_day: int, max_per_week: int, max_listing_age_days: int}  $settings
     */
    private function notifyRequester(object $request, PropertyListing $listing, array $settings): void
    {
        $user = User::find($request->user_id);

        if (! $user || ! $user->whatsapp_opt_in || ! $user->hasVerifiedPhone()) {
            return;
        }

        // Lock atómico para jobs concurrentes: los límites se leen del log, que se escribe al enviar,
        // así que se verifican recién con el lock tomado.
        $lockKey = "wa_new_listing_notify_{$user->id}";

        if (! Cache::add($lockKey, 1, 120)) {
            return;
        }

        try {
            if ($this->wasNotifiedAboutListing($user, $listing) || $this->reachedLimits($user, $settings)) {
                Log::debug("NotifyMatchingRequestsByWhatsApp: user #{$user->id} ya avisado de este anuncio o sin cupo, saltando.");

                return;
            }

            $user->notifyNow(new NewListingMatchWhatsAppNotification($request->id, $listing->id));

            Log::info("NotifyMatchingRequestsByWhatsApp: user #{$user->id} avisado: PropertyRequest #{$request->id} ↔ PropertyListing #{$listing->id} (score: {$request->match_score}).");
        } catch (\Throwable $e) {
            Log::warning("NotifyMatchingRequestsByWhatsApp: falló el envío a user #{$user->id}: {$e->getMessage()}");
        } finally {
            Cache::forget($lockKey);
        }
    }

    /**
     * Anuncio activo y, si se reactivó, creado hace menos de max_listing_age_days.
     */
    private function isNotifiable(PropertyListing $listing): bool
    {
        if (! $listing->is_active) {
            return false;
        }

        $maxAgeDays = (int) config('matching.whatsapp_requesters.max_listing_age_days', 30);

        return $listing->created_at === null || $listing->created_at->gte(now()->subDays($maxAgeDays));
    }

    private function wasNotifiedAboutListing(User $user, PropertyListing $listing): bool
    {
        return $this->sentLogs($user)
            ->where('property_listing_id', $listing->id)
            ->exists();
    }

    /**
     * @param  array{max_per_day: int, max_per_week: int}  $settings
     */
    private function reachedLimits(User $user, array $settings): bool
    {
        return $this->sentLogs($user)->where('created_at', '>=', now()->startOfDay())->count() >= $settings['max_per_day']
            || $this->sentLogs($user)->where('created_at', '>=', now()->subDays(7))->count() >= $settings['max_per_week'];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<WhatsAppMessageLog>
     */
    private function sentLogs(User $user)
    {
        return WhatsAppMessageLog::query()
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $user->id)
            ->where('event_type', NewListingMatchWhatsAppNotification::EVENT_TYPE)
            ->where('status', 'sent');
    }

    /**
     * Fuera del horario (whatsapp.match_notification_hours) re-encola el job hasta la hora
     * de inicio del mismo día o del siguiente.
     */
    private function isOutsideTimeWindow(): bool
    {
        $now   = Carbon::now();
        $hour  = (int) $now->format('H');
        $start = (int) config('whatsapp.match_notification_hours.start', 13);
        $end   = (int) config('whatsapp.match_notification_hours.end', 24);

        if ($hour >= $start && $hour < $end) {
            return false;
        }

        $nextWindowStart = $now->copy()->setTime($start, 0);

        if ($now->gte($nextWindowStart)) {
            $nextWindowStart->addDay();
        }

        $this->release(max(1, $nextWindowStart->getTimestamp() - $now->getTimestamp()));

        return true;
    }

    public function failed(PropertyListingCreated $event, \Throwable $exception): void
    {
        Log::error("NotifyMatchingRequestsByWhatsApp: falló con PropertyListing #{$event->listing->id}: {$exception->getMessage()}");
    }
}
