<?php

namespace App\Http\Controllers;

use App\Enums\Pixelforge\GenerationStatus;
use App\Models\FakeGeneration;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The image of a succeeded fake generation (ADR 0009): a placeholder PNG of its size, behind the
 * signed URL that FakeGeneration::toApi() makes. It is 404 in production, like the fake driver.
 */
class FakePixelforgeImageController extends Controller
{
    public function __invoke(Request $request, string $id): BinaryFileResponse
    {
        abort_if(app()->isProduction(), 404);

        // Laravel still accepts a URL in the second of its expiry; the image ends at image_url_expires_at.
        abort_unless($request->hasValidSignature() && now()->getTimestamp() < $request->integer('expires'), 403);

        $generation = FakeGeneration::query()->whereKey($id)->where('status', GenerationStatus::Succeeded)->first();

        abort_if($generation === null, 404);

        return response()->file(resource_path("fake-pixelforge/{$generation->size->value}.png"), ['Content-Type' => 'image/png']);
    }
}
