<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use App\Support\SystemPermissions;
use Tests\TestCase;

class DailyOpsPlannerRoutesTest extends TestCase
{
    public function test_daily_operation_planners_have_fixed_resource_types_and_shared_permissions(): void
    {
        $routes = app('router')->getRoutes();
        $typedRoutes = [
            'daily-ops.boats.index' => ['GET', 'daily-ops/boats', 'boat'],
            'daily-ops.boats.save' => ['POST', 'daily-ops/boats/save', 'boat'],
            'daily-ops.vehicles.index' => ['GET', 'daily-ops/vehicles', 'vehicle'],
            'daily-ops.vehicles.save' => ['POST', 'daily-ops/vehicles/save', 'vehicle'],
        ];

        foreach ($typedRoutes as $name => [$method, $uri, $type]) {
            /** @var Route|null $route */
            $route = $routes->getByName($name);

            self::assertNotNull($route, "Missing route {$name}.");
            self::assertSame($uri, $route->uri());
            self::assertContains($method, $route->methods());
            self::assertSame($type, $route->defaults['assignmentType'] ?? null);
            self::assertContains('system-permission', $route->gatherMiddleware());
        }

        self::assertSame(
            'daily-ops',
            $routes->getByName('daily-ops.index')->uri(),
            'The existing combined planner route remains available for compatibility.',
        );

        $vehicleStore = $routes->getByName('daily-ops.vehicles.store');
        self::assertNotNull($vehicleStore);
        self::assertSame('daily-ops/vehicles', $vehicleStore->uri());
        self::assertContains('POST', $vehicleStore->methods());
        self::assertContains('system-permission', $vehicleStore->gatherMiddleware());
        self::assertSame(
            'create',
            SystemPermissions::actionForRoute('POST', $vehicleStore->getName(), $vehicleStore->uri()),
        );
    }
}
