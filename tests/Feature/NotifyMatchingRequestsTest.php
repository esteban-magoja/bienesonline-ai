<?php

declare(strict_types=1);

use App\Events\PropertyListingCreated;
use App\Jobs\SendRequesterMatchEmailsJob;
use App\Listeners\NotifyMatchingRequests;
use App\Models\EmailMessageLog;
use App\Models\PropertyListing;
use App\Models\PropertyRequest;
use App\Models\User;
use App\Notifications\PropertyMatchFoundNotification;
use App\Services\PropertyMatchingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Address;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

uses(DatabaseTransactions::class);

beforeEach(fn () => config(['import.legacy_requests_user_id' => 1]));

afterEach(fn () => Cache::flush());

function makeRequesterUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'terms_accepted'    => true,
        'email_verified_at' => now(),
    ], $attributes));
}

/** Anuncio activo guardado sin disparar el observer. */
function makeRequesterMatchListing(array $attributes = []): PropertyListing
{
    $attributes['user_id'] ??= User::factory()->create()->id;

    return PropertyListing::factory()->createQuietly(array_merge(['is_active' => true], $attributes));
}

/**
 * Ejecuta el listener con solicitudes (owner => score) devueltas por el matching mockeado.
 * Las solicitudes se guardan (sin observers) porque el log de emails las referencia.
 */
function runRequestsListener(array $requestsByOwner, ?PropertyListing $listing = null): PropertyListing
{
    $requests = collect($requestsByOwner)->map(function (array $item) {
        $ownerId = $item[0] instanceof User ? $item[0]->id : $item[0];

        $request              = PropertyRequest::factory()->createQuietly(['user_id' => $ownerId, 'is_active' => true]);
        $request->match_score = $item[1];

        return $request;
    });

    $matchingService = Mockery::mock(PropertyMatchingService::class);
    $matchingService->shouldReceive('getAllMatchesForListing')->andReturn($requests->values());

    $listing ??= makeRequesterMatchListing();

    (new NotifyMatchingRequests($matchingService))->handle(new PropertyListingCreated($listing));

    return $listing;
}

/** Emails a solicitantes registrados para el usuario. */
function requesterEmailLogs(User $user)
{
    return EmailMessageLog::query()
        ->where('notifiable_id', $user->id)
        ->where('event_type', NotifyMatchingRequests::EVENT_TYPE);
}

/** Deja en cola un email para un solicitante nuevo con solicitud activa. */
function queueRequesterEmail(?PropertyListing $listing = null): EmailMessageLog
{
    $requester = makeRequesterUser();
    $request   = PropertyRequest::factory()->createQuietly(['user_id' => $requester->id, 'is_active' => true]);
    $listing ??= makeRequesterMatchListing();

    return EmailMessageLog::create([
        'notifiable_type'     => User::class,
        'notifiable_id'       => $requester->id,
        'email'               => $requester->email,
        'notification_class'  => PropertyMatchFoundNotification::class,
        'event_type'          => NotifyMatchingRequests::EVENT_TYPE,
        'property_listing_id' => $listing->id,
        'property_request_id' => $request->id,
        'status'              => EmailMessageLog::STATUS_PENDING,
    ]);
}

/**
 * Destinatarios de los emails que salieron por el mailer "array" (MAIL_MAILER en phpunit.xml).
 *
 * @return array<int, string>
 */
function sentMailRecipients(): array
{
    return collect(Mail::mailer('array')->getSymfonyTransport()->messages())
        ->flatMap(fn ($message) => array_map(fn (Address $address) => $address->getAddress(), $message->getOriginalMessage()->getTo()))
        ->values()
        ->all();
}

describe('NotifyMatchingRequests listener', function () {
    it('queues one email per requester for their best request and dispatches the sender job', function () {
        Queue::fake();

        $requester = makeRequesterUser();
        $listing   = runRequestsListener([[$requester, 75], [$requester, 92], [$requester, 80]]);

        $log = requesterEmailLogs($requester)->sole();

        expect($log->status)->toBe(EmailMessageLog::STATUS_PENDING)
            ->and($log->property_listing_id)->toBe($listing->id)
            ->and($log->email)->toBe($requester->email);

        Queue::assertPushed(SendRequesterMatchEmailsJob::class);
    });

    it('skips legacy requests owned by the import user', function () {
        Queue::fake();

        $requester = makeRequesterUser();

        runRequestsListener([[1, 95], [$requester, 85]]);

        expect(EmailMessageLog::where('notifiable_id', 1)->where('event_type', NotifyMatchingRequests::EVENT_TYPE)->where('created_at', '>=', now()->subMinute())->exists())->toBeFalse()
            ->and(requesterEmailLogs($requester)->count())->toBe(1);
    });

    it('does not notify requesters without a verified email', function () {
        Queue::fake();

        $unverified = makeRequesterUser(['email_verified_at' => null]);
        $verified   = makeRequesterUser();

        runRequestsListener([[$unverified, 95], [$verified, 85]]);

        expect(requesterEmailLogs($unverified)->exists())->toBeFalse()
            ->and(requesterEmailLogs($verified)->exists())->toBeTrue();
    });

    it('notifies verified requesters without premium access', function () {
        Queue::fake();

        $requester = makeRequesterUser();
        expect($requester->hasPremiumAccess())->toBeFalse();

        runRequestsListener([[$requester, 85]]);

        expect(requesterEmailLogs($requester)->exists())->toBeTrue();
    });

    it('does not notify matches below the threshold', function () {
        Queue::fake();

        $requester = makeRequesterUser();

        runRequestsListener([[$requester, 60]]);

        expect(requesterEmailLogs($requester)->exists())->toBeFalse();
        Queue::assertNotPushed(SendRequesterMatchEmailsJob::class);
    });

    it('does not notify requesters about their own listing', function () {
        Queue::fake();

        $owner = makeRequesterUser();

        runRequestsListener([[$owner, 95]], makeRequesterMatchListing(['user_id' => $owner->id]));

        expect(requesterEmailLogs($owner)->exists())->toBeFalse();
    });

    it('queues at most one email per user per day', function () {
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2025-01-01 09:00:00'));

        $requester = makeRequesterUser();

        runRequestsListener([[$requester, 90]]);
        runRequestsListener([[$requester, 90]]);

        expect(requesterEmailLogs($requester)->count())->toBe(1);

        Carbon::setTestNow(Carbon::parse('2025-01-02 09:00:00'));
        runRequestsListener([[$requester, 90]]);

        expect(requesterEmailLogs($requester)->count())->toBe(2);

        Carbon::setTestNow();
    });

    it('uses the email log as a fallback when the cache was cleared', function () {
        Queue::fake();

        $requester = makeRequesterUser();

        runRequestsListener([[$requester, 90]]);
        Cache::flush();
        runRequestsListener([[$requester, 90]]);

        expect(requesterEmailLogs($requester)->count())->toBe(1);
    });
});

describe('SendRequesterMatchEmailsJob', function () {
    beforeEach(function () {
        // Pendientes reales de la BD de desarrollo no deben contar en estos tests
        EmailMessageLog::where('event_type', NotifyMatchingRequests::EVENT_TYPE)
            ->whereIn('status', [EmailMessageLog::STATUS_PENDING, EmailMessageLog::STATUS_SENDING, EmailMessageLog::STATUS_SENT])
            ->update(['status' => EmailMessageLog::STATUS_SKIPPED, 'updated_at' => now()->subDay()]);
    });

    it('sends the match email to the requester address', function () {
        $log = queueRequesterEmail();

        app()->call([new SendRequesterMatchEmailsJob, 'handle']);

        expect(sentMailRecipients())->toBe([$log->email])
            ->and($log->fresh()->status)->toBe(EmailMessageLog::STATUS_SENT);
    });

    it('sends no more than the hourly limit and schedules the rest', function () {
        Queue::fake();
        config(['matching.requester_emails_per_hour' => 2]);

        $logs = collect(range(1, 3))->map(fn () => queueRequesterEmail());

        app()->call([new SendRequesterMatchEmailsJob, 'handle']);

        expect($logs->map(fn ($log) => $log->fresh()->status)->all())
            ->toBe([EmailMessageLog::STATUS_SENT, EmailMessageLog::STATUS_SENT, EmailMessageLog::STATUS_PENDING]);

        expect(sentMailRecipients())->toHaveCount(2);
        Queue::assertPushed(SendRequesterMatchEmailsJob::class, fn ($job) => $job->delay->greaterThan(now()->addMinutes(59)));
    });

    it('skips emails whose listing is no longer active', function () {
        $log = queueRequesterEmail(makeRequesterMatchListing(['is_active' => false]));

        app()->call([new SendRequesterMatchEmailsJob, 'handle']);

        expect(sentMailRecipients())->toBe([])
            ->and($log->fresh()->status)->toBe(EmailMessageLog::STATUS_SKIPPED);
    });
});

it('addresses the match email to the notifiable user', function () {
    $requester = makeRequesterUser();
    $request   = PropertyRequest::factory()->createQuietly(['user_id' => $requester->id]);

    $mail = (new PropertyMatchFoundNotification($request, makeRequesterMatchListing()))->toMail($requester);

    expect($mail->hasTo($requester->email))->toBeTrue();
});

describe('PropertyMatchFoundMail content', function () {
    it('shows the listing summary, price, features and translated reasons', function (string $locale, array $expected, array $missing) {
        $requester = makeRequesterUser(['name' => 'Laura', 'locale' => $locale]);
        $request   = PropertyRequest::factory()->createQuietly(['user_id' => $requester->id, 'title' => 'Busco casa en Carlos Paz']);
        $listing   = makeRequesterMatchListing([
            'title'            => 'Casa con jardín',
            'property_type'    => 'casa',
            'transaction_type' => 'venta',
            'price'            => 350000,
            'currency'         => 'USD',
            'area'             => 180,
            'bedrooms'         => 3,
            'bathrooms'        => 1,
            'city'             => 'Villa Carlos Paz',
            'country'          => 'Argentina',
        ]);

        $html = (new PropertyMatchFoundNotification($request, $listing, 98, ['Precio dentro del presupuesto', 'Similitud semántica: 91%']))
            ->toMail($requester)
            ->render();
        $visibleText = html_entity_decode(strip_tags($html));

        foreach ($expected as $text) {
            expect($html . $visibleText)->toContain($text);
        }

        foreach ($missing as $text) {
            expect($html)->not->toContain($text);
        }
    })->with([
        'spanish' => ['es', ['Casa en venta en Villa Carlos Paz', 'USD 350.000 · 180 m² · 3 dormitorios · 1 baño', 'El precio está dentro de tu presupuesto', '/es/argentina/villa-carlos-paz/propiedad/', 'Todos los derechos reservados'], ['Similitud', 'properties.stats']],
        'english' => ['en', ['House for sale in Villa Carlos Paz', 'USD 350,000 · 180 m² · 3 bedrooms · 1 bathroom', 'The price is within your budget', '/en/argentina/villa-carlos-paz/propiedad/'], ['Similitud', 'Precio dentro']],
    ]);

    it('shows price on request when the listing has no price', function () {
        $requester = makeRequesterUser(['locale' => 'es']);
        $request   = PropertyRequest::factory()->createQuietly(['user_id' => $requester->id]);
        $listing   = makeRequesterMatchListing(['price' => 0, 'area' => 0, 'bedrooms' => 0, 'bathrooms' => 0]);

        $html = (new PropertyMatchFoundNotification($request, $listing))->toMail($requester)->render();

        expect(html_entity_decode(strip_tags($html)))->toContain('Consultar')->not->toContain('m²');
    });
});
