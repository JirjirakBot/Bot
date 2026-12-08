<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Support\MiniAppBackground;
use Illuminate\Http\Request;

/**
 * The mini app's background picture, streamed from the public disk.
 *
 * Not served through `public/storage`: that symlink is made only by the `app` container's entrypoint,
 * and a feature that silently shows nothing on a deploy where it is missing is worse than one more
 * route. The URL carries a version (`?v=`), so the file can be cached for a year — a new upload gets
 * a new URL, and the webview, which caches hard, never shows the old one.
 */
class MiniAppBackgroundController
{
    public function __invoke(Request $request, string $slug)
    {
        $tenant = Tenant::where('slug', $slug)->firstOrFail();
        abort_unless($tenant->isOperational(), 404);

        $path = MiniAppBackground::absolutePath($tenant);
        abort_if($path === null, 404);

        return response()->file($path, [
            'Content-Type' => str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
