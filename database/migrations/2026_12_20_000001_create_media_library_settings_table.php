<?php

declare(strict_types=1);

use Batustun\FilamentMediaLibrary\Support\MediaLibraryConfig;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings edited from the library window.
 *
 * One row per setting, keyed by name, so adding a setting later needs no
 * migration. A row overrides the config file; deleting it restores the file's
 * value.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = MediaLibraryConfig::table('settings');

        if (Schema::hasTable($table)) {
            return;
        }

        Schema::create($table, function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('key', 191)->unique();
            $blueprint->json('value')->nullable();
            $blueprint->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(MediaLibraryConfig::table('settings'));
    }
};
