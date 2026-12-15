<?php

namespace App\Http\Controllers;

use App\Models\PropertyListing;
use App\Services\SeoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Enlace corto a la ficha de un anuncio: /a/{id}.
 * Lo usa el botón de la plantilla de WhatsApp new_listing_match, cuya URL base no se puede
 * cambiar después de aprobada: así el destino se puede cambiar sin tocar la plantilla.
 */
class ListingShortLinkController extends Controller
{
    public function __construct(private SeoService $seoService) {}

    public function __invoke(Request $request, int $id): RedirectResponse
    {
        $listing = PropertyListing::query()->where('is_active', true)->findOrFail($id);

        // Idioma del usuario logueado; si no, el que detectó SetLocale (sesión o navegador)
        $locale = in_array($request->user()?->locale, ['es', 'en'], true)
            ? $request->user()->locale
            : app()->getLocale();

        $url = $this->seoService->generatePropertyUrl($listing, $locale) . '?' . http_build_query([
            'utm_source'   => 'whatsapp',
            'utm_medium'   => 'notification',
            'utm_campaign' => 'new_listing_match',
        ]);

        return redirect()->to($url, 301);
    }
}
