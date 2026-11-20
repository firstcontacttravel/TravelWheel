<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Deals cards on the home page, edited by staff in the admin instead of
 * being written into the page. Starts with the three cards the page showed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('home_deals', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40)->default('Flight');
            $table->string('title', 120);
            // Relative to public/assets, as the fleet_assets disk stores it
            $table->string('image');
            $table->decimal('price', 14, 2)->nullable();
            $table->string('note', 60)->nullable();
            $table->string('link')->nullable();
            $table->date('ends_on')->nullable();
            // The last "ends in 7, 3 or 1 days" alert sent to the admins; cleared when the date moves
            $table->unsignedTinyInteger('expiry_alerted_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            // The member of staff who added it, told with the admins when it's about to end
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();
        DB::table('home_deals')->insert([
            ['kind' => 'Flight', 'title' => 'Lagos - Heathrow', 'image' => 'figma/landing/deal-heathrow.png', 'price' => 2576920, 'note' => 'United Airways', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['kind' => 'Flight', 'title' => 'Lagos - Germany', 'image' => 'figma/landing/deal-germany.png', 'price' => 1976920, 'note' => 'Arik Airways', 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['kind' => 'Hotel', 'title' => 'Moroccan House Marrakech, MA', 'image' => 'figma/landing/deal-hotel.png', 'price' => 2576920, 'note' => '/Night', 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('home_deals');
    }
};
