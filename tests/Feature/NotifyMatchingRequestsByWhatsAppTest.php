<?php

declare(strict_types=1);

use App\Events\PropertyListingCreated;
use App\Events\PropertyRequestCreated;
use App\Listeners\NotifyMatchingListings;
use App\Listeners\NotifyMatchingRequests;
use App\Listeners\NotifyMatchingRequestsByWhatsApp;
use App\Models\PropertyListing;
use App\Models\PropertyRequest;
use App\Models\User;
use App\Models\WhatsAppMessageLog;
use App\Notifications\NewListingMatchWhatsAppNotification;
use App\Notifications\PropertyMatchAdNotification;
use App\Notifications\PropertyMatchFoundNotification;
use App\Services\PropertyMatchingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

uses(DatabaseTransactions::class);

beforeEach(function () {
    config([
        'whatsapp.enabled'                => true,
        'import.legacy_requests_user_id'  => 1,
        'matching.whatsapp_requesters'    => [
            'min_score'            => 80,
            'max_per_day'          => 1,
            'max_per_week'         => 3,
            'max_listing_age_days' => 30,
        ],
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-15 15:00:00'));
});

afterEach(fn () => Cache::flush());

/** Solicitante con WhatsApp habilitado y móvil verificado. */
function makeWhatsAppRequester(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'name'              => 'Laura',
        'locale'            => 'es',
        'terms_accepted'    => true,
        'movil'             => '+5491112345678',
        'whatsapp_opt_in'   => true,
        'movil_verified_at' => now(),
    ], $attributes));
}

/** Anuncio activo guardado sin disparar el observer (sin embeddings ni eventos). */
function makeNewMatchListing(array $attributes = []): PropertyListing
{
    $attributes['user_id'] ??= User::factory()->create()->id;

    return PropertyListing::factory()->createQuietly(array_merge([
        'property_type'    => 'casa',
        'transaction_type' => 'venta',
        'price'            => 350000,
        'currency'         => 'USD',
        'city'             => 'Villa Carlos Paz',
        'state'            => 'Córdoba',
        'is_active'        => true,
    ], $attributes));
}

/** Solicitud en memoria con score, como las devuelve el matching. */
function scoredMatchRequest(User|int $owner, int $score): PropertyRequest
{
    $request              = new PropertyRequest(['user_id' => $owner instanceof User ? $owner->id : $owner]);
    $request->id          = random_int(1_000_000, 9_000_000);
    $request->match_score = $score;

    return $request;
}

/** Ejecuta el listener con las solicitudes que devuelve el matching mockeado. */
function runWhatsAppRequestsListener(PropertyListing $listing, array $requests): void
{
    $matchingService = Mockery::mock(PropertyMatchingService::class);
    $matchingService->shouldReceive('getAllMatchesForListing')->andReturn(collect($requests));

    (new NotifyMatchingRequestsByWhatsApp($matchingService))->handle(new PropertyListingCreated($listing));
}

/** Registra un aviso de anuncio nuevo ya enviado al usuario. */
function logNewListingWhatsApp(User $user, ?int $listingId, Carbon $sentAt, string $eventType = NewListingMatchWhatsAppNotification::EVENT_TYPE): void
{
    WhatsAppMessageLog::query()->insert([
        'notifiable_type'     => User::class,
        'notifiable_id'       => $user->id,
        'phone'               => $user->movil,
        'notification_class'  => NewListingMatchWhatsAppNotification::class,
        'event_type'          => $eventType,
        'property_listing_id' => $listingId,
        'status'              => 'sent',
        'created_at'          => $sentAt,
        'updated_at'          => $sentAt,
    ]);
}

describe('NotifyMatchingRequestsByWhatsApp listener', function () {
    it('sends one WhatsApp per requester for their best matching request', function () {
        Notification::fake();

        $requester = makeWhatsAppRequester();
        $listing   = makeNewMatchListing();
        $best      = scoredMatchRequest($requester, 95);

        runWhatsAppRequestsListener($listing, [scoredMatchRequest($requester, 82), $best]);

        Notification::assertSentToTimes($requester, NewListingMatchWhatsAppNotification::class, 1);
        Notification::assertSentTo(
            $requester,
            NewListingMatchWhatsAppNotification::class,
            fn (NewListingMatchWhatsAppNotification $notification) => $notification->propertyRequestId === $best->id
                && $notification->propertyListingId === $listing->id
        );
    });

    it('skips matches below the WhatsApp minimum score', function () {
        Notification::fake();

        runWhatsAppRequestsListener(makeNewMatchListing(), [scoredMatchRequest(makeWhatsAppRequester(), 79)]);

        Notification::assertNothingSent();
    });

    it('skips legacy requests and requests from the listing owner', function () {
        Notification::fake();

        $owner   = makeWhatsAppRequester();
        $listing = makeNewMatchListing(['user_id' => $owner->id]);

        runWhatsAppRequestsListener($listing, [scoredMatchRequest(1, 95), scoredMatchRequest($owner, 95)]);

        Notification::assertNothingSent();
    });

    it('skips requesters without opt-in or without a verified phone', function () {
        Notification::fake();

        runWhatsAppRequestsListener(makeNewMatchListing(), [
            scoredMatchRequest(makeWhatsAppRequester(['whatsapp_opt_in' => false]), 95),
            scoredMatchRequest(makeWhatsAppRequester(['movil_verified_at' => null]), 95),
        ]);

        Notification::assertNothingSent();
    });

    it('never notifies the same listing twice to the same user', function () {
        Notification::fake();

        $requester = makeWhatsAppRequester();
        $listing   = makeNewMatchListing();
        logNewListingWhatsApp($requester, $listing->id, now()->subDays(10));

        runWhatsAppRequestsListener($listing, [scoredMatchRequest($requester, 95)]);

        Notification::assertNothingSent();
    });

    it('sends at most one message per day', function () {
        Notification::fake();

        $requester = makeWhatsAppRequester();
        logNewListingWhatsApp($requester, null, now()->startOfDay()->addHour());

        runWhatsAppRequestsListener(makeNewMatchListing(), [scoredMatchRequest($requester, 95)]);

        Notification::assertNothingSent();
    });

    it('sends at most three messages in seven days', function () {
        Notification::fake();

        $requester = makeWhatsAppRequester();
        foreach ([1, 3, 5] as $daysAgo) {
            logNewListingWhatsApp($requester, null, now()->subDays($daysAgo));
        }

        runWhatsAppRequestsListener(makeNewMatchListing(), [scoredMatchRequest($requester, 95)]);

        Notification::assertNothingSent();
    });

    it('sends again when the weekly limit has room and the user was not notified today', function () {
        Notification::fake();

        $requester = makeWhatsAppRequester();
        logNewListingWhatsApp($requester, null, now()->subDays(1));
        logNewListingWhatsApp($requester, null, now()->subDays(8));
        // Los avisos como anunciante no cuentan para estos límites
        logNewListingWhatsApp($requester, null, now()->subHour(), 'match_ad');

        runWhatsAppRequestsListener(makeNewMatchListing(), [scoredMatchRequest($requester, 95)]);

        Notification::assertSentTo($requester, NewListingMatchWhatsAppNotification::class);
    });

    it('does not notify reactivated listings created more than 30 days ago', function () {
        Notification::fake();

        $listing = makeNewMatchListing(['created_at' => now()->subDays(31)]);

        runWhatsAppRequestsListener($listing, [scoredMatchRequest(makeWhatsAppRequester(), 95)]);

        Notification::assertNothingSent();
    });

    it('does not notify inactive listings', function () {
        Notification::fake();

        runWhatsAppRequestsListener(makeNewMatchListing(['is_active' => false]), [scoredMatchRequest(makeWhatsAppRequester(), 95)]);

        Notification::assertNothingSent();
    });

    it('does not run the matching while WhatsApp is disabled', function () {
        config(['whatsapp.enabled' => false]);

        $matchingService = Mockery::mock(PropertyMatchingService::class);
        $matchingService->shouldNotReceive('getAllMatchesForListing');

        (new NotifyMatchingRequestsByWhatsApp($matchingService))->handle(new PropertyListingCreated(makeNewMatchListing()));

        expect(true)->toBeTrue();
    });

    it('sends until midnight', function () {
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-15 23:30:00'));

        $requester = makeWhatsAppRequester();

        runWhatsAppRequestsListener(makeNewMatchListing(), [scoredMatchRequest($requester, 95)]);

        Notification::assertSentTo($requester, NewListingMatchWhatsAppNotification::class);
    });

    it('re-queues the job until 13:00 when executed before the allowed hours', function () {
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:30:00'));

        $matchingService = Mockery::mock(PropertyMatchingService::class);
        $matchingService->shouldNotReceive('getAllMatchesForListing');

        $job = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $job->shouldReceive('release')->once()->with(30 * 60);
        $job->shouldReceive('isReleased')->andReturn(false)->byDefault();

        $listener = new NotifyMatchingRequestsByWhatsApp($matchingService);
        $listener->setJob($job);
        $listener->handle(new PropertyListingCreated(makeNewMatchListing()));

        expect(true)->toBeTrue();
    });
});

describe('NewListingMatchWhatsAppNotification', function () {
    it('fills the Spanish template variables and both buttons', function () {
        $requester = makeWhatsAppRequester();
        $listing   = makeNewMatchListing();
        $request   = PropertyRequest::factory()->createQuietly([
            'user_id'          => $requester->id,
            'property_type'    => 'casa',
            'transaction_type' => 'venta',
            'city'             => 'Villa Carlos Paz',
            'min_budget'       => null,
            'max_budget'       => 400000,
            'currency'         => 'USD',
        ]);

        $message = (new NewListingMatchWhatsAppNotification($request->id, $listing->id))->toWhatsApp($requester);

        expect($message)->toMatchArray([
            'template'      => 'nuevo_inmueble',
            'language'      => 'es',
            'params'        => [
                'name'    => 'Laura',
                'search'  => 'Casa en venta en Villa Carlos Paz, hasta USD 400.000',
                'listing' => 'Casa en venta en Villa Carlos Paz',
                'price'   => 'USD 350.000',
            ],
            'button_params' => [0 => (string) $listing->id, 1 => (string) $request->id],
        ]);
    });

    it('uses the English template and shows price on request without a price', function () {
        $requester = makeWhatsAppRequester(['locale' => 'en']);
        $listing   = makeNewMatchListing(['price' => 0]);
        $request   = PropertyRequest::factory()->createQuietly(['user_id' => $requester->id]);

        $message = (new NewListingMatchWhatsAppNotification($request->id, $listing->id))->toWhatsApp($requester);

        expect($message['template'])->toBe('new_listing_match')
            ->and($message['language'])->toBe('en')
            ->and($message['params']['price'])->toBe('Price on request');
    });

    it('sends nothing when the listing no longer exists', function () {
        $requester = makeWhatsAppRequester();
        $request   = PropertyRequest::factory()->createQuietly(['user_id' => $requester->id]);

        expect((new NewListingMatchWhatsAppNotification($request->id, 999_999_999))->toWhatsApp($requester))->toBe([]);
    });

    it('sends both URL buttons to the Meta API and logs the message', function () {
        config([
            'whatsapp.access_token'    => 'test-token',
            'whatsapp.phone_number_id' => '123',
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEST']]])]);

        $requester = makeWhatsAppRequester();
        $listing   = makeNewMatchListing();
        $request   = PropertyRequest::factory()->createQuietly(['user_id' => $requester->id]);

        $requester->notifyNow(new NewListingMatchWhatsAppNotification($request->id, $listing->id));

        Http::assertSent(function (Request $httpRequest) use ($listing, $request) {
            $buttons = collect($httpRequest['template']['components'] ?? [])->where('type', 'button')->values();

            return $httpRequest['template']['name'] === 'nuevo_inmueble'
                && $buttons->count() === 2
                && $buttons[0]['index'] === '0' && $buttons[0]['parameters'][0]['text'] === (string) $listing->id
                && $buttons[1]['index'] === '1' && $buttons[1]['parameters'][0]['text'] === (string) $request->id;
        });

        expect(WhatsAppMessageLog::query()
            ->where('notifiable_id', $requester->id)
            ->where('event_type', NewListingMatchWhatsAppNotification::EVENT_TYPE)
            ->where('property_listing_id', $listing->id)
            ->where('status', 'sent')
            ->exists())->toBeTrue();
    });
});

describe('Related changes', function () {
    it('does not email requesters about their own listing', function () {
        Notification::fake();

        $owner   = User::factory()->create(['terms_accepted' => true, 'email_verified_at' => now()]);
        $listing = makeNewMatchListing(['user_id' => $owner->id]);

        $matchingService = Mockery::mock(PropertyMatchingService::class);
        $matchingService->shouldReceive('getAllMatchesForListing')->andReturn(collect([scoredMatchRequest($owner, 95)]));

        (new NotifyMatchingRequests($matchingService))->handle(new PropertyListingCreated($listing));

        Notification::assertNotSentTo($owner, PropertyMatchFoundNotification::class);
    });

    it('does not throttle listing owner notices because of requester notices', function () {
        Notification::fake();

        $owner = makeWhatsAppRequester();
        logNewListingWhatsApp($owner, null, now()->subMinutes(10));

        $request = PropertyRequest::factory()->createQuietly(['user_id' => User::factory()->create()->id]);

        $listing              = PropertyListing::factory()->make(['user_id' => $owner->id]);
        $listing->match_score = 90;

        $matchingService = Mockery::mock(PropertyMatchingService::class);
        $matchingService->shouldReceive('findMatchesForRequest')->andReturn(collect([$listing]));

        (new NotifyMatchingListings($matchingService))->handle(new PropertyRequestCreated($request));

        Notification::assertSentTo($owner, PropertyMatchAdNotification::class);
    });
});

describe('Listing short link', function () {
    it('redirects to the listing page in the browser language with WhatsApp tracking', function () {
        $listing = makeNewMatchListing(['country' => 'Argentina', 'title' => 'Casa con jardín']);

        $this->withHeader('Accept-Language', 'es-AR,es;q=0.9')
            ->get("/a/{$listing->id}")
            ->assertMovedPermanently()
            ->assertRedirectContains("/es/argentina/villa-carlos-paz/propiedad/{$listing->id}-casa-con-jardin?utm_source=whatsapp");
    });

    it('uses the locale of the logged in user', function () {
        $listing = makeNewMatchListing(['country' => 'Argentina']);

        $this->actingAs(makeWhatsAppRequester(['locale' => 'en']))
            ->withHeader('Accept-Language', 'es-AR,es;q=0.9')
            ->get("/a/{$listing->id}")
            ->assertRedirectContains("/en/argentina/villa-carlos-paz/propiedad/{$listing->id}-");
    });

    it('returns 404 for inactive listings', function () {
        $listing = makeNewMatchListing(['is_active' => false]);

        $this->get("/a/{$listing->id}")->assertNotFound();
    });
});
