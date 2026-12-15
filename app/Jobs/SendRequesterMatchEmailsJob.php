<?php

namespace App\Jobs;

use App\Listeners\NotifyMatchingRequests;
use App\Models\EmailMessageLog;
use App\Models\PropertyListing;
use App\Models\PropertyRequest;
use App\Models\User;
use App\Notifications\PropertyMatchFoundNotification;
use App\Services\PropertyMatchingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Envía los emails de "nuevo anuncio para tu solicitud" que NotifyMatchingRequests dejó en cola
 * (email_message_logs con estado pending), como máximo matching.requester_emails_per_hour por hora.
 * Si quedan pendientes se vuelve a encolar: en 1 minuto si queda cupo, o cuando se libere.
 */
class SendRequesterMatchEmailsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Máximo de emails por ejecución del job. */
    public const BATCH_SIZE = 25;

    public int $tries = 1;

    public int $timeout = 300;

    public function handle(PropertyMatchingService $matchingService): void
    {
        $perHour  = max(1, (int) config('matching.requester_emails_per_hour', 100));
        $capacity = $perHour - $this->sentInLastHour()->count();

        if ($capacity > 0) {
            foreach ($this->claimBatch(min($capacity, self::BATCH_SIZE)) as $log) {
                $this->send($log, $matchingService);
            }
        }

        if ($this->pending()->exists()) {
            static::dispatch()->delay($this->nextRunAt($perHour));
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('SendRequesterMatchEmailsJob: falló', ['error' => $exception?->getMessage()]);
    }

    private function send(EmailMessageLog $log, PropertyMatchingService $matchingService): void
    {
        $user    = User::find($log->notifiable_id);
        $request = $log->property_request_id ? PropertyRequest::active()->find($log->property_request_id) : null;
        $listing = $log->property_listing_id ? PropertyListing::find($log->property_listing_id) : null;

        // Mientras esperaba en la cola pudo desactivarse el anuncio o la solicitud
        if (! $user || ! $request || ! $listing || ! $listing->is_active) {
            $log->update([
                'status'        => EmailMessageLog::STATUS_SKIPPED,
                'error_message' => 'El anuncio, la solicitud o el usuario ya no están activos.',
            ]);

            return;
        }

        try {
            $match = $matchingService->scoreRequestForListing($request, $listing);

            $user->notifyNow(new PropertyMatchFoundNotification($request, $listing, $match['score'], $match['details']));

            $log->update(['status' => EmailMessageLog::STATUS_SENT, 'error_message' => null]);
        } catch (Throwable $exception) {
            Log::warning("SendRequesterMatchEmailsJob: falló el envío a user #{$user->id}: {$exception->getMessage()}");

            $log->update([
                'status'        => EmailMessageLog::STATUS_FAILED,
                'error_message' => Str::limit($exception->getMessage(), 1000),
            ]);
        }
    }

    /**
     * Toma los siguientes pendientes y los marca como 'sending' (evita envíos dobles con dos workers).
     *
     * @return Collection<int, EmailMessageLog>
     */
    private function claimBatch(int $size): Collection
    {
        return DB::transaction(function () use ($size): Collection {
            $logs = $this->pending()
                ->orderBy('id')
                ->limit($size)
                ->lock('for update skip locked')
                ->get();

            if ($logs->isNotEmpty()) {
                EmailMessageLog::whereKey($logs->modelKeys())
                    ->update(['status' => EmailMessageLog::STATUS_SENDING, 'updated_at' => now()]);
            }

            return $logs;
        });
    }

    /**
     * Con cupo, en 1 minuto; sin cupo, cuando el envío más viejo de la última hora salga de la ventana.
     */
    private function nextRunAt(int $perHour): Carbon
    {
        if ($this->sentInLastHour()->count() < $perHour) {
            return now()->addMinute();
        }

        $oldest = $this->sentInLastHour()->min('updated_at');

        return $oldest
            ? max(now()->addMinute(), Carbon::parse($oldest)->addHour()->addSecond())
            : now()->addMinute();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<EmailMessageLog>
     */
    private function pending()
    {
        return EmailMessageLog::query()
            ->where('event_type', NotifyMatchingRequests::EVENT_TYPE)
            ->where('status', EmailMessageLog::STATUS_PENDING);
    }

    /**
     * Enviados (o en envío) en los últimos 60 minutos: updated_at es el momento del envío.
     *
     * @return \Illuminate\Database\Eloquent\Builder<EmailMessageLog>
     */
    private function sentInLastHour()
    {
        return EmailMessageLog::query()
            ->where('event_type', NotifyMatchingRequests::EVENT_TYPE)
            ->whereIn('status', [EmailMessageLog::STATUS_SENT, EmailMessageLog::STATUS_SENDING])
            ->where('updated_at', '>=', now()->subHour());
    }
}
