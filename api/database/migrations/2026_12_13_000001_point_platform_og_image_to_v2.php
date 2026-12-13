<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Point the marketing site's OG image at og-image-v2.jpg. The old
     * og-image.jpg (committed in 4b91f57) was a subscriber restaurant's
     * 150×150 logo, not the platform's card. Only the platform row is
     * touched; tenants', articles' and menu items' images are left alone.
     * A custom image an admin chose (any other URL) is kept.
     */
    public function up(): void
    {
        DB::table('platform_settings')
            ->where('id', 1)
            ->where(function ($q) {
                $q->whereNull('seo_og_image')
                  ->orWhere('seo_og_image', '')
                  ->orWhereIn('seo_og_image', [
                      'https://restoatlas.com/og-image.jpg',
                      'https://www.restoatlas.com/og-image.jpg',
                      'https://restaurantgo.org/og-image.jpg',
                      'https://www.restaurantgo.org/og-image.jpg',
                  ]);
            })
            ->update(['seo_og_image' => 'https://restoatlas.com/og-image-v2.jpg']);
    }

    public function down(): void
    {
        // Not reverted: the previous image was the wrong one.
    }
};
