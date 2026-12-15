<?php

namespace App\Listeners;

use App\Events\PropertyListingCreated;
use App\Jobs\SendRequesterMatchEmailsJob;
use App\Models\EmailMessageLog;
use App\Models\PropertyListing;
use App\Models\User;
use App\Notifications\PropertyMatchFoundNotification;
use App\Services\PropertyMatchingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Avisa a los dueños de solicitudes que coinciden con un anuncio nuevo o reactivado.
 * Excluye las solicitudes legacy (asociadas al usuario de import:legacy-requests) y las del dueño del anuncio,
 * envía un solo aviso por usuario aunque tenga varias solicitudes compatibles
 * y como máximo 1 aviso por usuario y día. Sin requisito de premium, solo a emails verificados.
 *
 * No envía en el momento: deja cada email en email_message_logs (estado pending, evento
 * match_request) y SendRequesterMatchEmailsJob los envía respetando el tope por hora.
 */
class NotifyMatchingRequests implements ShouldQueue
{
    use InteractsWithQueue;

    /** Valor de event_type en email_message_logs ("Match Solicitud" en Logs Email). */
    public const EVENT_TYPE = 'match_request';

    public function __construct(protected PropertyMatchingService $matchingService) {}

    public function handle(PropertyListingCreated $event): void
    {
        $listing      = $event->listing;
        $minScore     = config('matching.min_score_to_notify', 70);
        $legacyUserId = (int) config('import.legacy_requests_user_id', 1);

        try {
            // Sin límite: las solicitudes legacy son mayoría y un take() previo dejaría afuera a las reales.
            $qualityMatches = $this->matchingService->getAllMatchesForListing($listing)
                ->filter(fn ($request) => $request->match_score >= $minScore)
                ->reject(fn ($request) => (int) $request->user_id === $legacyUserId)
                ->reject(fn ($request) => (int) $request->user_id === (int) $listing->user_id);

            Log::info("PropertyListing #{$listing->id} created. Found {$qualityMatches->count()} quality matches (score >= {$minScore}, sin legacy)");

            // Un aviso por usuario: la solicitud de mayor score
            $bestRequestByUser = $qualityMatches
                ->sortByDesc('match_score')
                ->unique('user_id');

            $queued = 0;

            foreach ($bestRequestByUser as $request) {
                $user = User::find($request->user_id);

                if (!$user || empty($user->email) || $user->email_verified_at === null) {
                    Log::debug("NotifyMatchingRequests: user #{$request->user_id} sin email verificado, saltando.");
                    continue;
                }

                // Gate atómico (jobs concurrentes) + respaldo en DB (cache vaciado).
                if (!$this->acquireDailyLock($user->id) || $this->wasNotifiedToday($user)) {
                    Log::debug("NotifyMatchingRequests: user #{$user->id} ya recibió el aviso de hoy, saltando.");
                    continue;
                }

                $this->queueEmail($user, $request->id, $listing);
                $queued++;
            }

            if ($queued > 0) {
                SendRequesterMatchEmailsJob::dispatch();

                Log::info("NotifyMatchingRequests: {$queued} emails en cola por PropertyListing #{$listing->id}.");
            }
        } catch (\Exception $e) {
            Log::error("Error processing matches for PropertyListing #{$listing->id}: " . $e->getMessage());
            // No lanzar excepción para no bloquear la creación del anuncio
        }
    }

    private function queueEmail(User $user, int $propertyRequestId, PropertyListing $listing): void
    {
        $locale = $user->preferredLocale();

        EmailMessageLog::create([
            'notifiable_type'     => User::class,
            'notifiable_id'       => $user->id,
            'email'               => $user->email,
            'notification_class'  => PropertyMatchFoundNotification::class,
            'event_type'          => self::EVENT_TYPE,
            'subject'             => __('emails.property_match.subject', [], $locale),
            'language_code'       => $locale,
            'property_listing_id' => $listing->id,
            'property_request_id' => $propertyRequestId,
            'status'              => EmailMessageLog::STATUS_PENDING,
        ]);
    }

    /**
     * Cache::add() es atómica: solo retorna true la primera vez en el día para ese usuario.
     */
    private function acquireDailyLock(int $userId): bool
    {
        return Cache::add($this->lockKey($userId), 1, now()->secondsUntilEndOfDay() + 1);
    }

    private function lockKey(int $userId): string
    {
        return "match_found_notify_throttle_{$userId}_" . now()->format('Y-m-d');
    }

    /**
     * Respaldo del lock de cache: un email del día en cola, en envío o enviado.
     */
    private function wasNotifiedToday(User $user): bool
    {
        return EmailMessageLog::where('notifiable_type', User::class)
            ->where('notifiable_id', $user->id)
            ->where('event_type', self::EVENT_TYPE)
            ->whereIn('status', [EmailMessageLog::STATUS_PENDING, EmailMessageLog::STATUS_SENDING, EmailMessageLog::STATUS_SENT])
            ->where('created_at', '>=', now()->startOfDay())
            ->exists();
    }

    public function failed(PropertyListingCreated $event, \Throwable $exception): void
    {
        Log::error("Failed to process matches for PropertyListing #{$event->listing->id}: " . $exception->getMessage());
    }
}
