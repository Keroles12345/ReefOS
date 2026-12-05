<?php

namespace Tests\Unit;

use App\Support\SystemPermissions;
use Tests\TestCase;

class SystemPermissionsTest extends TestCase
{
    public function test_every_route_protected_by_system_permissions_has_a_module_mapping(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            if (! in_array('system-permission', $route->gatherMiddleware(), true)) {
                continue;
            }

            if (str_ends_with((string) $route->getName(), '.logout')) {
                continue;
            }

            $this->assertNotNull(
                SystemPermissions::moduleForRoute($route->uri()),
                "Unmapped system permission route: {$route->uri()}"
            );
        }
    }

    public function test_read_forms_and_mutations_use_their_expected_actions(): void
    {
        $this->assertSame(
            'create',
            SystemPermissions::actionForRoute('GET', 'operation-assignments.create', 'operation-assignments/create')
        );
        $this->assertSame(
            'create',
            SystemPermissions::actionForRoute('GET', 'create.operations', 'staff/operation/create/{trip}')
        );
        $this->assertSame(
            'delete',
            SystemPermissions::actionForRoute('POST', 'cancel.operations', 'staff/operation/cancel')
        );
        $this->assertSame(
            'update',
            SystemPermissions::actionForRoute('POST', null, 'api/journal/{id}/post')
        );
        $this->assertSame(
            'update',
            SystemPermissions::actionForRoute('POST', null, 'api/restore/{name}')
        );
        $this->assertSame(
            'update',
            SystemPermissions::actionForRoute('POST', 'settings.save', 'api/settings')
        );
        $this->assertSame(
            'export',
            SystemPermissions::actionForRoute('GET', 'accounting.suppliers.balances.export', 'operation-resources/suppliers/balances/export.xlsx')
        );
        $this->assertSame(
            'reverse',
            SystemPermissions::actionForRoute('POST', 'accounting.suppliers.transactions.reverse', 'operation-resources/suppliers/{supplier}/transactions/{transaction}/reverse')
        );
    }

    public function test_supplier_routes_resolve_to_distinct_explicit_permission_modules(): void
    {
        $this->assertSame(
            'supplier_balances',
            SystemPermissions::moduleForRoute('operation-resources/suppliers/booking-statements')
        );
        $this->assertSame(
            'supplier_balances',
            SystemPermissions::moduleForRoute('operation-resources/suppliers/balances')
        );
        $this->assertSame(
            'supplier_reports',
            SystemPermissions::moduleForRoute('operation-resources/suppliers/{supplier}/statement/export.xlsx')
        );
        $this->assertSame(
            'supplier_payments',
            SystemPermissions::moduleForRoute(
                'operation-resources/suppliers/{supplier}/transactions/{type}',
                ['type' => 'payment'],
            )
        );
        $this->assertSame(
            'supplier_adjustments',
            SystemPermissions::moduleForRoute(
                'operation-resources/suppliers/{supplier}/transactions/{type}',
                ['type' => 'adjustment'],
            )
        );
        $this->assertSame(
            'supplier_reversals',
            SystemPermissions::moduleForRoute('operation-resources/suppliers/{supplier}/transactions/{transaction}/reverse')
        );
    }

    public function test_inventory_routes_resolve_to_explicit_view_and_create_permissions(): void
    {
        $this->assertSame('inventory', SystemPermissions::moduleForRoute('inventory'));
        $this->assertSame(
            'create',
            SystemPermissions::actionForRoute('POST', 'inventory.purchases.store', 'inventory/purchases')
        );
        $this->assertSame(
            'update',
            SystemPermissions::actionForRoute('PUT', 'inventory.items.update', 'inventory/items/{item}')
        );
        $this->assertContains(SystemPermissions::name('inventory', 'view'), SystemPermissions::accountantPermissionNames());
        $this->assertContains(SystemPermissions::name('inventory', 'create'), SystemPermissions::accountantPermissionNames());
    }

    public function test_staff_booking_routes_require_delegated_view_and_update_permissions(): void
    {
        $this->assertSame('staff_bookings', SystemPermissions::moduleForRoute('staff/bookings'));
        $this->assertSame('staff_bookings', SystemPermissions::moduleForRoute('staff/bookings/feed'));
        $this->assertSame('staff_bookings', SystemPermissions::moduleForRoute('staff/bookings/{operation}'));
        $this->assertSame(
            'update',
            SystemPermissions::actionForRoute(
                'GET',
                'staff.bookings.edit',
                'staff/bookings/{operation}/edit'
            )
        );
        $this->assertSame(
            'update',
            SystemPermissions::actionForRoute(
                'PUT',
                'staff.bookings.update',
                'staff/bookings/{operation}'
            )
        );
        $this->assertContains(SystemPermissions::name('staff_bookings', 'view'), SystemPermissions::staffNames());
        $this->assertContains(SystemPermissions::name('staff_bookings', 'update'), SystemPermissions::staffNames());
        $this->assertTrue(SystemPermissions::requiresExplicitPermission('staff_bookings'));
    }
}
