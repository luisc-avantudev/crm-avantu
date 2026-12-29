<?php

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Averages below the minimum cycle are kept for display but not used. Pet
 * retailers start with a 10-day minimum, editable in Inteligencia → Ciclos por
 * categoría; everyone else starts without one. See docs/ciclos-de-recompra.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_product_cycles', function (Blueprint $table): void {
            $table->boolean('average_discarded')->default(false);
        });

        // Settings are encrypted, so they go through the model.
        foreach (Tenant::query()->get() as $tenant) {
            $settings = $tenant->settings ?? [];
            if (($tenant->features['mascotas'] ?? false) !== true || array_key_exists('purchase_cycles', $settings)) {
                continue;
            }
            $tenant->settings = [...$settings, 'purchase_cycles' => ['minimum_days' => 10, 'categories' => []]];
            $tenant->saveQuietly();
        }
    }

    public function down(): void
    {
        Schema::table('account_product_cycles', function (Blueprint $table): void {
            $table->dropColumn('average_discarded');
        });
    }
};
