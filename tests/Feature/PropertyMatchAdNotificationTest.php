<?php

declare(strict_types=1);

use App\Channels\WhatsAppChannel;
use App\Models\PropertyRequest;
use App\Models\User;
use App\Notifications\PropertyMatchAdNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(DatabaseTransactions::class);

/** Dueño de anuncio con WhatsApp; con $premium recibe el rol premium. */
function makeMatchAdOwner(bool $premium, array $overrides = []): User
{
    $owner = User::factory()->create(array_merge([
        'name'           => 'Laura',
        'locale'         => 'es',
        'movil'          => '+5491112345678',
        'terms_accepted' => true,
    ], $overrides));

    if ($premium) {
        Role::query()->firstOrCreate(['name' => 'premium', 'guard_name' => 'web']);
        $owner->assignRole('premium');
    }

    return $owner;
}

/** Solicitud creada sin disparar observers (evita el matching y las notificaciones reales). */
function makeMatchAdRequest(array $overrides = []): PropertyRequest
{
    // El usuario se crea antes: createQuietly() también silencia los eventos del modelo User
    $overrides['user_id'] ??= User::factory()->create()->id;

    return PropertyRequest::factory()->createQuietly(array_merge([
        'client_name'      => 'Juan Pérez',
        'client_email'     => 'juan@example.com',
        'client_phone'     => '+54 9 351 555 1234',
        'property_type'    => 'casa',
        'transaction_type' => 'venta',
        'min_budget'       => null,
        'max_budget'       => 120000,
        'currency'         => 'USD',
        'city'             => 'Villa Carlos Paz',
        'state'            => 'Córdoba',
    ], $overrides));
}

describe('PropertyMatchAdNotification templates', function () {
    it('sends the contact template with the requester data to premium owners', function () {
        $owner   = makeMatchAdOwner(premium: true);
        $request = makeMatchAdRequest();

        $message = (new PropertyMatchAdNotification($request->id, 555))->toWhatsApp($owner);

        expect($message['template'])->toBe('coincidencia_anuncio')
            ->and($message['language'])->toBe('es')
            ->and($message['params'])->toBe([
                'owner_name' => 'Laura',
                'name'       => 'Juan Pérez',
                'contact'    => '+54 9 351 555 1234',
                'interest'   => 'Casa en venta en Villa Carlos Paz, hasta USD 120.000',
            ])
            ->and($message['button_params'])->toBe([0 => '555']);
    });

    it('sends the notice template without contact data to owners without premium', function () {
        $owner   = makeMatchAdOwner(premium: false);
        $request = makeMatchAdRequest();

        $message = (new PropertyMatchAdNotification($request->id, 555))->toWhatsApp($owner);

        expect($message['template'])->toBe('coincidencia_aviso')
            ->and($message['params'])->toBe([
                'owner_name' => 'Laura',
                'name'       => 'Juan Pérez',
                'interest'   => 'Casa en venta en Villa Carlos Paz, hasta USD 120.000',
            ])
            ->and($message['button_params'])->toBe([0 => '555']);
    });

    it('uses the English templates and formats for English-speaking owners', function () {
        $premiumOwner = makeMatchAdOwner(premium: true, overrides: ['locale' => 'en']);
        $freeOwner    = makeMatchAdOwner(premium: false, overrides: ['locale' => 'en']);
        $request      = makeMatchAdRequest(['min_budget' => 300000, 'max_budget' => 450000, 'city' => 'Miami']);

        $contactMessage = (new PropertyMatchAdNotification($request->id, 555))->toWhatsApp($premiumOwner);
        $noticeMessage  = (new PropertyMatchAdNotification($request->id, 555))->toWhatsApp($freeOwner);

        expect($contactMessage['template'])->toBe('match_contact')
            ->and($contactMessage['language'])->toBe('en')
            ->and($contactMessage['params']['interest'])->toBe('House for sale in Miami, between USD 300,000 and USD 450,000')
            ->and($noticeMessage['template'])->toBe('match_notice')
            ->and($noticeMessage['params']['name'])->toBe('Juan Pérez');
    });

    it('falls back to the requester account phone and then email when the request has no phone', function () {
        $owner     = makeMatchAdOwner(premium: true);
        $requester = User::factory()->create(['name' => 'Ana Gómez', 'movil' => '+5493515550000']);

        $withAccountPhone = makeMatchAdRequest([
            'user_id'      => $requester->id,
            'client_name'  => null,
            'client_phone' => null,
        ]);

        $message = (new PropertyMatchAdNotification($withAccountPhone->id, 555))->toWhatsApp($owner);

        expect($message['params']['name'])->toBe('Ana Gómez')
            ->and($message['params']['contact'])->toBe('+5493515550000');

        $requester->forceFill(['movil' => null])->saveQuietly();

        $message = (new PropertyMatchAdNotification($withAccountPhone->id, 555))->toWhatsApp($owner);

        expect($message['params']['contact'])->toBe('juan@example.com');
    });

    it('never uses the legacy import account data as the requester data', function () {
        $owner      = makeMatchAdOwner(premium: true);
        $importUser = User::factory()->create(['name' => 'Admin', 'movil' => '+5491100000000']);
        Config::set('import.legacy_requests_user_id', $importUser->id);

        $request = makeMatchAdRequest([
            'user_id'      => $importUser->id,
            'client_name'  => null,
            'client_phone' => null,
            'client_email' => null,
        ]);

        $message = (new PropertyMatchAdNotification($request->id, 555))->toWhatsApp($owner);

        expect($message['params']['name'])->toBe('No informado')
            ->and($message['params']['contact'])->toBe('No informado');
    });

    it('uses a generic name for owners without premium when the requester has no name', function () {
        $owner   = makeMatchAdOwner(premium: false);
        $request = makeMatchAdRequest(['client_name' => null]);
        Config::set('import.legacy_requests_user_id', $request->user_id);

        $message = (new PropertyMatchAdNotification($request->id, 555))->toWhatsApp($owner);

        expect($message['params']['name'])->toBe('una persona');
    });

    it('removes line breaks and repeated spaces from the template variables', function () {
        $owner   = makeMatchAdOwner(premium: true);
        $request = makeMatchAdRequest(['client_name' => "Juan\n\n   Pérez\t"]);

        $message = (new PropertyMatchAdNotification($request->id, 555))->toWhatsApp($owner);

        expect($message['params']['name'])->toBe('Juan Pérez');
    });

    it('falls back to the generic template without a listing or when the request no longer exists', function () {
        $owner   = makeMatchAdOwner(premium: true);
        $request = makeMatchAdRequest();

        $withoutListing = (new PropertyMatchAdNotification($request->id))->toWhatsApp($owner);
        $missingRequest = (new PropertyMatchAdNotification(999_999_999, 555))->toWhatsApp($owner);

        expect($withoutListing)->toBe([
            'template' => config('whatsapp.templates.match_ad.es.name'),
            'language' => config('whatsapp.templates.match_ad.es.language'),
            'params'   => [],
        ])->and($missingRequest['template'])->toBe(config('whatsapp.templates.match_ad.es.name'));
    });

    it('sends named body variables and the listing ID in the button to the Meta API', function () {
        Config::set('whatsapp.enabled', true);
        Config::set('whatsapp.access_token', 'test-token');
        Config::set('whatsapp.phone_number_id', '123456');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.test']]])]);

        $owner   = makeMatchAdOwner(premium: false);
        $request = makeMatchAdRequest();

        app(WhatsAppChannel::class)->send($owner, new PropertyMatchAdNotification($request->id, 555));

        Http::assertSent(function (Request $httpRequest) {
            $template = $httpRequest['template'];

            return $httpRequest['to'] === '5491112345678'
                && $template['name'] === 'coincidencia_aviso'
                && $template['components'][0]['parameters'][1] === ['type' => 'text', 'text' => 'Juan Pérez', 'parameter_name' => 'name']
                && $template['components'][1] === [
                    'type'       => 'button',
                    'sub_type'   => 'url',
                    'index'      => '0',
                    'parameters' => [['type' => 'text', 'text' => '555']],
                ];
        });
    });
});
