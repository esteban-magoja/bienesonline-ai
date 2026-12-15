<?php

namespace App\Listeners;

use App\Events\PropertyRequestCreated;
use App\Models\User;
use App\Models\WhatsAppMessageLog;
use App\Notifications\PropertyMatchAdNotification;
use App\Services\PropertyMatchingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class NotifyMatchingListings implements ShouldQueue
{
    use InteractsWithQueue;

    /** Mínimo de minutos entre mensajes al mismo usuario (igual para solicitudes del sitio y legacy). */
    private const THROTTLE_MINUTES = 60;

    /**
     * Fuera de horario el job se re-encola con release(), lo que consume un intento.
     * Sin esto, el cron de producción (--tries=1) lo da por fallido al abrir el horario
     * con MaxAttemptsExceededException en lugar de enviarlo.
     */
    public int $tries = 3;

    /** Ante una excepción real, falla al primer intento (como con --tries=1). */
    public int $maxExceptions = 1;

    public function __construct(private PropertyMatchingService $matchingService) {}

    public function handle(PropertyRequestCreated $event): void
    {
        if ($this->isOutsideTimeWindow()) {
            return;
        }

        $propertyRequest = $event->propertyRequest;
        $minScore        = config('matching.min_score_to_notify', 70);
        $throttleMinutes = self::THROTTLE_MINUTES;

        try {
            $matches = $this->matchingService->findMatchesForRequest($propertyRequest, 50);

            $qualityMatches = $matches->filter(
                fn ($listing) => ($listing->match_score ?? 0) >= $minScore
            );

            Log::info("PropertyRequest #{$propertyRequest->id} created. Found {$qualityMatches->count()} quality matches (score >= {$minScore})");

            // Agrupar por user_id: solo un mensaje por usuario aunque tenga varios anuncios
            $listingsByOwner = $qualityMatches->groupBy('user_id');
            $totalMatchesForRequest = $qualityMatches->count();

            foreach ($listingsByOwner as $ownerId => $ownerListings) {
                $user = User::find($ownerId);

                if (!$user || !$user->whatsapp_opt_in || !$user->hasVerifiedPhone()) {
                    Log::debug("NotifyMatchingListings: user #{$ownerId} sin móvil, sin opt-in o sin móvil verificado, saltando.");
                    continue;
                }

                // Gate atómico via cache: previene duplicados en jobs concurrentes.
                // Cache::add() es atómica — solo retorna true la primera vez que se llama
                // con esa key, incluso con múltiples workers corriendo en paralelo.
                if (!$this->acquireThrottleLock($user->id, $throttleMinutes)) {
                    Log::debug("NotifyMatchingListings: user #{$ownerId} ya tiene lock de throttle ({$throttleMinutes}min), saltando.");
                    continue;
                }

                // Respaldo DB: cubre el caso de que el cache se haya vaciado (restart, etc.)
                if ($this->wasRecentlyNotified($user, $throttleMinutes)) {
                    Log::debug("NotifyMatchingListings: user #{$ownerId} notificado hace menos de {$throttleMinutes}min (DB check), saltando.");
                    continue;
                }

                // El botón del mensaje lleva a los matches del anuncio con mayor score de este dueño
                $bestListing = $ownerListings->sortByDesc(fn ($listing) => $listing->match_score ?? 0)->first();

                $user->notify(new PropertyMatchAdNotification(
                    propertyRequestId: $propertyRequest->id,
                    propertyListingId: $bestListing?->id,
                ));

                Log::info("Notified listing owner #{$user->id} about new request #{$propertyRequest->id} ({$ownerListings->count()} matching listings)");
            }
        } catch (\Exception $e) {
            Log::error("Error processing listing matches for PropertyRequest #{$propertyRequest->id}: " . $e->getMessage());
        }
    }

    /**
     * Intenta adquirir el lock de throttle para el usuario.
     * Usa Cache::add() que es atómica — solo retorna true la primera vez
     * que se llama con esa key, previniendo duplicados en jobs concurrentes.
     */
    private function acquireThrottleLock(int $userId, int $minutes): bool
    {
        $cacheKey = "wa_notify_throttle_{$userId}_" . now()->format('Y-m-d-H');

        return Cache::add($cacheKey, 1, $minutes * 60);
    }

    /**
     * Devuelve true si el usuario recibió un aviso de match como anunciante
     * en los últimos $minutes minutos (los avisos como solicitante no cuentan).
     */
    private function wasRecentlyNotified(User $user, int $minutes): bool
    {
        return WhatsAppMessageLog::where('notifiable_type', User::class)
            ->where('notifiable_id', $user->id)
            ->where('event_type', 'match_ad')
            ->where('status', 'sent')
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->exists();
    }

    /**
     * Si el job corre fuera del horario (whatsapp.match_notification_hours), lo re-encola
     * hasta la hora de inicio del mismo día o del día siguiente.
     * Devuelve true si se re-encoló (ejecución debe detenerse), false si está en horario.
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

        $nextWindowStart = $now->copy()->setTime($start, 0, 0);
        if ($now->gte($nextWindowStart)) {
            $nextWindowStart->addDay();
        }

        $delaySeconds = max(1, $nextWindowStart->getTimestamp() - $now->getTimestamp());

        Log::info("NotifyMatchingListings: fuera de horario ({$hour}h), reagendando en {$delaySeconds}s hasta las {$start}:00.");

        $this->release($delaySeconds);

        return true;
    }

    public function failed(PropertyRequestCreated $event, \Throwable $exception): void
    {
        Log::error("Failed to notify listing owners for PropertyRequest #{$event->propertyRequest->id}: " . $exception->getMessage());
    }
}
