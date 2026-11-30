<?php

namespace Tests\Feature;

use App\Models\Vehicle;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VehicleCapacityMigrationTest extends TestCase
{
    protected function tearDown(): void
    {
        Schema::dropIfExists('vehicles');

        parent::tearDown();
    }

    public function test_vehicle_capacity_migration_defaults_existing_and_new_rows_to_twenty(): void
    {
        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        DB::table('vehicles')->insert(['name' => 'Legacy vehicle']);

        $migration = require database_path('migrations/2026_11_07_000001_add_capacity_to_vehicles_table.php');
        $migration->up();

        self::assertTrue(Schema::hasColumn('vehicles', 'capacity'));
        self::assertSame(20, DB::table('vehicles')->value('capacity'));

        DB::table('vehicles')->insert(['name' => 'Vehicle using database default']);
        self::assertSame(20, DB::table('vehicles')->where('name', 'Vehicle using database default')->value('capacity'));

        DB::table('vehicles')->insert(['name' => 'Vehicle with custom capacity', 'capacity' => 24]);
        self::assertSame(24, DB::table('vehicles')->where('name', 'Vehicle with custom capacity')->value('capacity'));

        $vehicle = new Vehicle();
        self::assertSame(20, $vehicle->capacity);

        $vehicle = new Vehicle(['capacity' => '24']);
        self::assertSame(24, $vehicle->capacity);
    }
}
