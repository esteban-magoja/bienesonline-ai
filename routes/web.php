<?php

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

use Wave\Facades\Wave;
use App\Http\Controllers\PropertySearchController;
use App\Http\Controllers\PropertyController;
use App\Http\Controllers\PropertyRequestController;
use App\Http\Controllers\PropertyMatchController;
use App\Http\Controllers\PropertyMessageController;
use App\Http\Controllers\PropertyListingController;
use App\Http\Controllers\AgentDirectoryController;
use App\Http\Controllers\PropertyContactController;
use App\Http\Controllers\RequestSearchController;
use App\Http\Controllers\TermsController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\ImportSourceController;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;

// ============================================================================
// 0. SEO ROUTES (Sin prefijo de locale)
// ============================================================================

// IndexNow key verification file: /{api_key}.txt
Route::get('/{key}.txt', function (string $key) {
    $configuredKey = config('indexnow.api_key');

    if (empty($configuredKey) || $key !== $configuredKey) {
        abort(404);
    }

    return response($configuredKey, 200)
        ->header('Content-Type', 'text/plain');
})->where('key', '[a-f0-9]{32,128}')->name('indexnow.key');

// ============================================================================
// SITEMAP ROUTES
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap.index');
Route::get('/sitemap-pages.xml', [SitemapController::class, 'pages'])->name('sitemap.pages');

// Paginated property sitemaps — /sitemap-properties-es-1.xml, -es-2.xml, etc.
Route::get('/sitemap-properties-{locale}-{page}.xml', [SitemapController::class, 'properties'])
    ->where(['locale' => 'es|en', 'page' => '[1-9][0-9]*'])
    ->name('sitemap.properties');

// Backwards-compat: redirect old URL to page 1
Route::get('/sitemap-properties-{locale}.xml', fn(string $locale) =>
    redirect("/sitemap-properties-{$locale}-1.xml", 301)
)->where('locale', 'es|en');

Route::get('/sitemap-listings-{locale}.xml', [SitemapController::class, 'listings'])
    ->where('locale', 'es|en')
    ->name('sitemap.listings');
Route::get('/sitemap-agents-{locale}.xml', [SitemapController::class, 'agents'])
    ->where('locale', 'es|en')
    ->name('sitemap.agents');
Route::get('/sitemap-searches-{locale}.xml', [SitemapController::class, 'searches'])
    ->where('locale', 'es|en')
    ->name('sitemap.searches');
Route::get('/sitemap-profiles.xml', [SitemapController::class, 'profiles'])->name('sitemap.profiles');

// ============================================================================
// PHONE VERIFICATION (Sin prefijo de locale, sin login requerido)
// ============================================================================
Route::get('/verify-phone/{token}', [\App\Http\Controllers\PhoneVerificationController::class, 'verify'])
    ->name('phone.verify');

// ============================================================================
// BAJA DE LOS CORREOS ENVIADOS DESDE EL ADMIN (link firmado, sin login)
// POST también acepta el "one-click" de Gmail/Outlook (List-Unsubscribe-Post): sin CSRF
// ============================================================================
Route::get('/email/unsubscribe/{recipient}', [\App\Http\Controllers\EmailUnsubscribeController::class, 'show'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('email.unsubscribe');
Route::post('/email/unsubscribe/{recipient}', [\App\Http\Controllers\EmailUnsubscribeController::class, 'store'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('email.unsubscribe.store');

// ============================================================================
// WHATSAPP: webhook de Meta (mensajes entrantes y estados, POST sin CSRF) y adjuntos de la bandeja del admin
// ============================================================================
Route::get('/webhook/whatsapp', [\App\Http\Controllers\WhatsAppWebhookController::class, 'verify'])
    ->name('whatsapp.webhook.verify');
Route::post('/webhook/whatsapp', [\App\Http\Controllers\WhatsAppWebhookController::class, 'store'])
    ->name('whatsapp.webhook');
Route::get('/whatsapp-media/{message}', [\App\Http\Controllers\WhatsAppMediaController::class, 'show'])
    ->middleware('auth')
    ->name('whatsapp.media');

// Enlace corto a una ficha (botón "Ver inmueble" de la plantilla new_listing_match)
Route::get('/a/{id}', \App\Http\Controllers\ListingShortLinkController::class)
    ->whereNumber('id')
    ->middleware('throttle:60,1')
    ->name('listing.short');


// ============================================================================
// 1. REDIRECT RAÍZ AL LOCALE POR DEFECTO
// ============================================================================
Route::get('/', function () {
    $locale = session('locale', config('locales.default', 'es'));
    return redirect("/{$locale}");
});

// ============================================================================
// 2. RUTAS PÚBLICAS CON PREFIJO {locale} (para SEO)
// ============================================================================
Route::prefix('{locale}')->where(['locale' => 'es|en'])->group(function () {
    
    // Home route
    Route::get('/', function (string $locale) {
        $seo = [
            'title' => __('seo.home_title'),
            'description' => __('seo.home_description'),
            'image' => url('/og_image.png'),
            'type' => 'website',
            'canonical' => route('home', ['locale' => $locale]),
            'hreflang_tags' => [
                ['rel' => 'alternate', 'hreflang' => 'es', 'href' => route('home', ['locale' => 'es'])],
                ['rel' => 'alternate', 'hreflang' => 'en', 'href' => route('home', ['locale' => 'en'])],
                ['rel' => 'alternate', 'hreflang' => 'x-default', 'href' => route('home', ['locale' => 'es'])],
            ],
        ];
        $availableCountries = \App\Helpers\PropertySlugHelper::getAvailableCountries();

        return view('theme::pages.index', compact('seo', 'availableCountries'));
    })->name('home');

    // Property Search (pública)
    Route::get('/search-properties', [PropertySearchController::class, 'index'])
        ->middleware('throttle:property-search')
        ->name('property.search');

    // Marcadores de la vista de mapa de los listados (JSON). Debe ir antes del catch-all de listados
    Route::get('/map-data', [PropertyListingController::class, 'mapData'])
        ->middleware('throttle:120,1')
        ->name('property.listings.map-data');

    Route::get('/map-data/profile/{username}', [\App\Http\Controllers\UserProfileController::class, 'mapData'])
        ->where(['username' => '[a-z0-9\-]+'])
        ->middleware('throttle:120,1')
        ->name('user.profile.map-data');

    Route::get('/map-data/search/{country}/{query}', [\App\Http\Controllers\SemanticPropertySearchController::class, 'mapData'])
        ->where(['country' => '[a-zA-Z\-]+', 'query' => '[a-zA-Z0-9\-]+'])
        ->middleware('throttle:120,1')
        ->name('property.semantic-search.map-data');

    // Semantic property search landing pages (public and SEO-indexable)
    // Example: /es/colombia/busqueda/apartamento-sagrado-corazon-medellin
    Route::get('/{country}/{searchPath}/{query}', [\App\Http\Controllers\SemanticPropertySearchController::class, 'index'])
        ->where([
            'country' => '[a-zA-Z\-]+',
            'searchPath' => 'busqueda|search',
            'query' => '[a-zA-Z0-9\-]+',
        ])
        ->name('property.semantic-search');
    
    // Property Detail (pública) - URLs SEO con estructura jerárquica
    // Estructura: /{locale}/{país}/{ciudad}/propiedad/{id}-{slug}
    // Ejemplo: /es/argentina/villa-carlos-paz/propiedad/38-casa-en-venta
    Route::get('/{country}/{city}/propiedad/{id}-{slug?}', [PropertyController::class, 'show'])
        ->where(['country' => '[a-z\-]+', 'city' => '[a-z\-]+', 'id' => '[0-9]+'])
        ->name('property.show');
    
    // Property Message (requiere auth pero es parte de la vista pública)
    Route::post('/{country}/{city}/propiedad/{id}/message', [PropertyController::class, 'sendMessage'])
        ->where(['country' => '[a-z\-]+', 'city' => '[a-z\-]+', 'id' => '[0-9]+'])
        ->name('property.message')
        ->middleware('auth');

    // Request Search (pública)
    Route::get('/search-requests', [RequestSearchController::class, 'index'])->name('requests.search');

    // Agents/Realtors public directories
    Route::get('/inmobiliarias', [AgentDirectoryController::class, 'index'])
        ->name('agents.directory.es');

    Route::get('/{country}/inmobiliarias/{state?}/{city?}', [AgentDirectoryController::class, 'index'])
        ->where([
            'country' => '[a-z\-]+',
            'state' => '[a-z\-]+',
            'city' => '[a-z\-]+',
        ])
        ->name('agents.directory.es.location');

    Route::get('/agents', [AgentDirectoryController::class, 'index'])
        ->name('agents.directory.en');

    Route::get('/{country}/agents/{state?}/{city?}', [AgentDirectoryController::class, 'index'])
        ->where([
            'country' => '[a-z\-]+',
            'state' => '[a-z\-]+',
            'city' => '[a-z\-]+',
        ])
        ->name('agents.directory.en.location');
    
    // User Profile / Realtor Profile (pública) - DEBE IR ANTES de property listings
    // Estructura: /{locale}/inmobiliaria/{username} o /{locale}/realtor/{username}
    Route::get('/inmobiliaria/{username}', [\App\Http\Controllers\UserProfileController::class, 'show'])
        ->where(['username' => '[a-z0-9\-]+'])
        ->name('user.profile.es');

    Route::get('/realtor/{username}', [\App\Http\Controllers\UserProfileController::class, 'show'])
        ->where(['username' => '[a-z0-9\-]+'])
        ->name('user.profile.en');

    // ========================================================================
    // PROPERTY LISTINGS - URLs amigables SEO (DEBE IR AL FINAL del grupo)
    // ========================================================================
    // Estructura: /{locale}/{país}/{operación?}/{tipo?}/{estado?}/{ciudad?}
    // Ejemplos:
    //   /es/argentina
    //   /es/argentina/venta
    //   /es/argentina/venta/casas
    //   /es/argentina/venta/casas/cordoba
    //   /es/argentina/venta/casas/cordoba/villa-maria
    //   /es/argentina/cordoba (salto directo)
    
    Route::get('/{country}/{params?}', [PropertyListingController::class, 'index'])
        ->where(['country' => '(?!post-request|content)[a-z\-]+', 'params' => '.*'])
        ->name('property.listings');
});

// ============================================================================
// 3. RUTA PARA CAMBIAR LOCALE (guarda en sesión)
// ============================================================================
Route::post('/locale/switch', function(Request $request) {
    $locale = $request->input('locale', 'es');
    if (in_array($locale, ['es', 'en'])) {
        session(['locale' => $locale]);
    }
    return back();
})->name('locale.switch');

// ============================================================================
// 3.5 RUTAS DE AUTENTICACIÓN (sobrescribir DevDojo Auth)
// ============================================================================
Route::post('/auth/logout', \App\Http\Controllers\Auth\LogoutController::class)->name('logout');
Route::get('/auth/logout', \App\Http\Controllers\Auth\LogoutController::class)->name('logout.get');

// Override vendor verify page (Folio vendor path has priority over theme; this route wins over both)
Route::get('/auth/verify', \App\Livewire\Auth\VerifyEmail::class)
    ->name('verification.notice')
    ->middleware(['auth', 'throttle:6,1']);

// ============================================================================
// 4. RUTAS PRIVADAS SIN PREFIJO (usan locale de sesión)
// ============================================================================
Route::middleware('auth')->group(function () {
    
    // Dashboard principal: lo sirve la página Folio resources/themes/anchor/pages/dashboard/index.blade.php
    // (stats con queries agregadas y cacheadas). No registrar aquí una ruta /dashboard: tendría prioridad sobre Folio.

    // Terms acceptance
    Route::post('/dashboard/terms/accept', [TermsController::class, 'accept'])->name('terms.accept');

    // Property Requests (Dashboard)
    Route::prefix('dashboard/requests')->name('dashboard.requests.')->group(function () {
        Route::get('/', [PropertyRequestController::class, 'index'])->name('index');
        Route::get('/create', [PropertyRequestController::class, 'create'])->name('create');
        Route::post('/', [PropertyRequestController::class, 'store'])->name('store');
        Route::get('/{propertyRequest}', [PropertyRequestController::class, 'show'])->name('show');
        Route::get('/{propertyRequest}/edit', [PropertyRequestController::class, 'edit'])->name('edit');
        Route::put('/{propertyRequest}', [PropertyRequestController::class, 'update'])->name('update');
        Route::delete('/{propertyRequest}', [PropertyRequestController::class, 'destroy'])->name('destroy');
        Route::post('/{propertyRequest}/toggle-active', [PropertyRequestController::class, 'toggleActive'])->name('toggle-active');
    });

    // AJAX routes for locations
    Route::get('/api/states', [PropertyRequestController::class, 'getStates'])->name('api.states');
    Route::get('/api/cities', [PropertyRequestController::class, 'getCities'])->name('api.cities');

    // Property Matches (Dashboard)
    Route::prefix('dashboard/matches')->name('dashboard.matches.')->group(function () {
        Route::get('/', [PropertyMatchController::class, 'index'])->name('index');
        Route::get('/listing/{listing}', [PropertyMatchController::class, 'show'])->name('show');
    });

    // Property Contacts (Dashboard)
    Route::prefix('dashboard/contacts')->name('dashboard.contacts.')->group(function () {
        Route::get('/', [PropertyContactController::class, 'index'])->name('index');
        Route::patch('/{contact}/notes', [PropertyContactController::class, 'updateNotes'])->name('update-notes');
    });
    Route::post('/property-contacts', [PropertyContactController::class, 'store'])->name('property.contacts.store');

    // Property Messages (Dashboard)
    Route::prefix('dashboard/messages')->name('dashboard.messages.')->group(function () {
        Route::get('/', [PropertyMessageController::class, 'index'])->name('index');
        Route::get('/{id}', [PropertyMessageController::class, 'show'])->name('show');
        Route::post('/{id}/mark-read', [PropertyMessageController::class, 'markAsRead'])->name('mark-read');
        Route::post('/{id}/mark-unread', [PropertyMessageController::class, 'markAsUnread'])->name('mark-unread');
        Route::delete('/{id}', [PropertyMessageController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('dashboard/import')->name('dashboard.import.')->group(function () {
        Route::post('/', [ImportController::class, 'trigger'])->name('trigger');
        Route::get('/status/{jobId}', [ImportController::class, 'status'])->name('status');
        Route::get('/latest', [ImportController::class, 'latest'])->name('latest');
    });

    // Importar anuncios desde fuentes externas (Wasi, etc.) — independiente del import legacy
    Route::prefix('dashboard/imports')->name('dashboard.imports.')->group(function () {
        Route::get('/', [ImportSourceController::class, 'index'])->name('index');
        Route::post('/', [ImportSourceController::class, 'store'])->name('store');
        Route::post('/{source}/sync', [ImportSourceController::class, 'sync'])->name('sync');
        Route::patch('/{source}/toggle', [ImportSourceController::class, 'toggle'])->name('toggle');
        Route::delete('/{source}', [ImportSourceController::class, 'destroy'])->name('destroy');
    });
});

// ============================================================================
// 5. WAVE ROUTES (maneja sus propias rutas - incluye rutas de páginas SIN locale)
// ============================================================================
Wave::routes();
