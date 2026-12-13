<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The marketing site's SEO row (platform_settings id 1) was filled in
     * before the rebrand, so its per-locale title/description still say
     * "RestaurantGo" and its OG image points at restaurantgo.org — which is
     * what shows up when someone shares a link. Rewrite both to RestoAtlas.
     * Idempotent: rows already rebranded are left as they are.
     */
    public function up(): void
    {
        $row = DB::table('platform_settings')->where('id', 1)->first();
        if (! $row) {
            return;
        }

        $rebrand = fn (?string $value) => $value === null ? null : str_replace(
            ['www.restaurantgo.org', 'restaurantgo.org', 'RestaurantGo', 'Restaurantgo', 'restaurantgo'],
            ['restoatlas.com', 'restoatlas.com', 'RestoAtlas', 'RestoAtlas', 'restoatlas'],
            $value,
        );

        DB::table('platform_settings')->where('id', 1)->update([
            'seo_title'       => $rebrand($row->seo_title),
            'seo_description' => $rebrand($row->seo_description),
            'seo_og_image'    => $rebrand($row->seo_og_image),
        ]);
    }

    public function down(): void
    {
        // Not reversible: the old brand shouldn't come back.
    }
};
