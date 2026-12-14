<?php

use App\Support\CatalogCache;
use App\Support\RichText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Listings saved before `promotional_text` was sanitised on save: reduce each overview to the
 * website's allow-list (App\Support\RichText). Rows already within it are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $changed = 0;

        DB::table('extensions')
            ->whereNotNull('promotional_text')
            ->where('promotional_text', 'like', '%<%')
            ->select(['id', 'promotional_text'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) use (&$changed) {
                foreach ($rows as $row) {
                    $clean = RichText::sanitize($row->promotional_text);
                    if ($clean !== $row->promotional_text) {
                        DB::table('extensions')->where('id', $row->id)->update(['promotional_text' => $clean]);
                        $changed++;
                    }
                }
            });

        if ($changed > 0) {
            CatalogCache::flush();
        }
    }

    public function down(): void
    {
        // The markup that was removed is not kept.
    }
};
