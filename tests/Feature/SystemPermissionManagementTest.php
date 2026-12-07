<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\SystemPermissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SystemPermissionManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('username')->nullable();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->boolean('status')->default(true);
            $table->foreignId('tenant_id')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->boolean('system_permissions_managed')->default(false);
            $table->timestamps();
        });
        $this->setUpSystemPermissionTables();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('role_has_permissions');
        Schema::dropIfExists('model_has_roles');
        Schema::dropIfExists('model_has_permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('users');
        Schema::dropIfExists('tenants');

        parent::tearDown();
    }

    public function test_super_admin_dashboard_shows_managed_company_permissions(): void
    {
        $tenant = Tenant::query()->create(['name' => 'شركة الصلاحيات', 'status' => true]);
        $companyAdmin = User::withoutGlobalScopes()->create([
            'name' => 'مدير الشركة',
            'email' => 'company-admin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenant->id,
            'system_permissions_managed' => true,
        ]);
        $superAdmin = User::withoutGlobalScopes()->create([
            'name' => 'Super Admin',
            'email' => 'superadmin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'is_super_admin' => true,
        ]);
        $companyAdmin->givePermissionTo([
            Permission::findOrCreate(SystemPermissions::name('admin_dashboard', 'view'), 'web'),
            Permission::findOrCreate(SystemPermissions::name('accounts', 'view'), 'web'),
        ]);

        $this->actingAs($superAdmin, 'superadmin')
            ->withSession(['locale' => 'ar'])
            ->get(route('superadmin.dashboard'))
            ->assertOk()
            ->assertViewHas('tenants', function ($tenants) use ($tenant): bool {
                $company = $tenants->firstWhere('id', $tenant->id);

                return $company !== null
                    && $company->permission_mode === 'managed'
                    && $company->permission_count === 2
                    && collect($company->permission_modules)->pluck('label')->all()
                        === ['لوحة الإدارة', 'دليل الحسابات'];
            })
            ->assertSee('صلاحيات المستخدمين')
            ->assertSee('الوحدات والإجراءات المصرح بها')
            ->assertSee('شركة الصلاحيات')
            ->assertSee('لوحة الإدارة')
            ->assertSee('دليل الحسابات')
            ->assertSee('محددة')
            ->assertSee('2 الصلاحيات');
    }

    public function test_super_admin_can_assign_exact_system_permissions_to_a_user_in_a_company(): void
    {
        $tenant = Tenant::query()->create(['name' => 'شركة الاختبار', 'status' => true]);
        $user = User::withoutGlobalScopes()->create([
            'name' => 'مدير الشركة',
            'username' => 'company-admin',
            'email' => 'admin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenant->id,
        ]);
        $staff = User::withoutGlobalScopes()->create([
            'name' => 'موظف الشركة',
            'username' => 'company-staff',
            'email' => 'staff@example.test',
            'password' => 'password',
            'role' => 'staff',
            'status' => true,
            'tenant_id' => $tenant->id,
        ]);
        $superAdmin = User::withoutGlobalScopes()->create([
            'name' => 'Super Admin',
            'email' => 'superadmin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'is_super_admin' => true,
        ]);

        $this->actingAs($superAdmin, 'superadmin')
            ->post(route('superadmin.permissions.update'), [
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'permissions' => [
                    SystemPermissions::name('admin_dashboard', 'view'),
                    SystemPermissions::name('accounts', 'view'),
                ],
            ])
            ->assertRedirect(route('superadmin.permissions.index', [
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
            ]));

        $user->refresh();
        $this->assertTrue($user->system_permissions_managed);
        $this->assertTrue(SystemPermissions::allows($user, 'admin_dashboard', 'view'));
        $this->assertFalse(SystemPermissions::allows($user, 'journal', 'view'));
        $this->assertEqualsCanonicalizing([
            SystemPermissions::name('admin_dashboard', 'view'),
            SystemPermissions::name('accounts', 'view'),
        ], $user->permissions()->pluck('name')->all());

        $this->withSession(['locale' => 'ar'])
            ->get(route('superadmin.permissions.index', [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            ]))
            ->assertOk()
            ->assertSee('إدارة صلاحيات النظام')
            ->assertSee('admin@example.test')
            ->assertDontSee('staff@example.test')
            ->assertSee('دليل الحسابات')
            ->assertSee('data-permission-all', false)
            ->assertSee('data-permission-row="accounts"', false);

        $this->actingAs($superAdmin, 'superadmin')
            ->post(route('superadmin.permissions.update'), [
                'tenant_id' => $tenant->id,
                'user_id' => $staff->id,
                'permissions' => [SystemPermissions::name('staff_dashboard', 'view')],
            ])
            ->assertNotFound();

        $this->assertFalse($staff->fresh()->system_permissions_managed);
    }

    public function test_super_admin_can_grant_payment_methods_view_without_granting_updates(): void
    {
        $tenant = Tenant::query()->create(['name' => 'شركة طرق الدفع', 'status' => true]);
        $companyAdmin = User::withoutGlobalScopes()->create([
            'name' => 'مدير الشركة',
            'username' => 'payment-admin',
            'email' => 'payment-admin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenant->id,
        ]);
        $superAdmin = User::withoutGlobalScopes()->create([
            'name' => 'Super Admin',
            'email' => 'superadmin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'is_super_admin' => true,
        ]);

        $this->actingAs($superAdmin, 'superadmin')
            ->withSession(['locale' => 'ar'])
            ->get(route('superadmin.permissions.index', [
                'tenant_id' => $tenant->id,
                'user_id' => $companyAdmin->id,
            ]))
            ->assertOk()
            ->assertSee('وسائل الدفع والحسابات')
            ->assertSee(SystemPermissions::name('payment_methods', 'view'), false)
            ->assertSee(SystemPermissions::name('payment_methods', 'update'), false);

        $this->actingAs($superAdmin, 'superadmin')
            ->post(route('superadmin.permissions.update'), [
                'tenant_id' => $tenant->id,
                'user_id' => $companyAdmin->id,
                'permissions' => [SystemPermissions::name('payment_methods', 'view')],
            ])
            ->assertRedirect(route('superadmin.permissions.index', [
                'tenant_id' => $tenant->id,
                'user_id' => $companyAdmin->id,
            ]));

        $companyAdmin->refresh();
        $this->assertTrue(SystemPermissions::allows($companyAdmin, 'payment_methods', 'view'));
        $this->assertFalse(SystemPermissions::allows($companyAdmin, 'payment_methods', 'update'));

        $this->actingAs($companyAdmin, 'admin')
            ->put(route('accounting.payment-methods.update'), [])
            ->assertForbidden();
    }

    public function test_super_admin_can_grant_supplier_permissions_to_one_accountant_without_managing_other_permissions(): void
    {
        $tenant = Tenant::query()->create(['name' => 'شركة المحاسب', 'status' => true]);
        $accountant = User::withoutGlobalScopes()->create([
            'name' => 'محاسب الموردين',
            'username' => 'supplier-accountant',
            'email' => 'supplier-accountant@example.test',
            'password' => 'password',
            'role' => 'accountant',
            'status' => true,
            'tenant_id' => $tenant->id,
            'system_permissions_managed' => false,
        ]);
        $accountant->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('accounts', 'view'),
            'web',
        ));
        $this->assertFalse(SystemPermissions::allows($accountant, 'supplier_balances', 'view'));
        $superAdmin = User::withoutGlobalScopes()->create([
            'name' => 'Super Admin',
            'email' => 'superadmin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'is_super_admin' => true,
        ]);

        $this->actingAs($superAdmin, 'superadmin')
            ->post(route('superadmin.permissions.update'), [
                'tenant_id' => $tenant->id,
                'user_id' => $accountant->id,
                'permissions' => [
                    SystemPermissions::name('supplier_balances', 'view'),
                    SystemPermissions::name('supplier_statements', 'view'),
                    SystemPermissions::name('supplier_reports', 'export'),
                    SystemPermissions::name('supplier_purchases', 'view'),
                    SystemPermissions::name('supplier_purchase_statements', 'view'),
                    SystemPermissions::name('supplier_purchases', 'create'),
                    SystemPermissions::name('supplier_payments', 'create'),
                    SystemPermissions::name('inventory', 'view'),
                    SystemPermissions::name('inventory', 'create'),
                ],
            ])
            ->assertRedirect(route('superadmin.permissions.index', [
                'tenant_id' => $tenant->id,
                'user_id' => $accountant->id,
            ]));

        $accountant->refresh();
        $this->assertFalse($accountant->system_permissions_managed);
        $this->assertTrue(SystemPermissions::allows($accountant, 'supplier_balances', 'view'));
        $this->assertTrue(SystemPermissions::allows($accountant, 'supplier_statements', 'view'));
        $this->assertTrue(SystemPermissions::allows($accountant, 'supplier_reports', 'export'));
        $this->assertTrue(SystemPermissions::allows($accountant, 'supplier_purchases', 'view'));
        $this->assertTrue(SystemPermissions::allows($accountant, 'supplier_purchase_statements', 'view'));
        $this->assertTrue(SystemPermissions::allows($accountant, 'supplier_purchases', 'create'));
        $this->assertTrue(SystemPermissions::allows($accountant, 'supplier_payments', 'create'));
        $this->assertFalse(SystemPermissions::allows($accountant, 'supplier_adjustments', 'create'));
        $this->assertTrue(SystemPermissions::allows($accountant, 'inventory', 'view'));
        $this->assertTrue(SystemPermissions::allows($accountant, 'inventory', 'create'));
        $this->assertFalse(SystemPermissions::allows($accountant, 'inventory', 'update'));
        $this->assertTrue(SystemPermissions::allows($accountant, 'accounts', 'view'));
        $this->assertSame(
            'supplier_purchases',
            SystemPermissions::moduleForRoute('operation-resources/suppliers/purchases'),
        );
        $this->assertSame(
            'supplier_purchase_statements',
            SystemPermissions::moduleForRoute('operation-resources/suppliers/purchases/statement'),
        );
        $this->assertEqualsCanonicalizing([
            SystemPermissions::name('accounts', 'view'),
            SystemPermissions::name('supplier_balances', 'view'),
            SystemPermissions::name('supplier_statements', 'view'),
            SystemPermissions::name('supplier_reports', 'export'),
            SystemPermissions::name('supplier_purchases', 'view'),
            SystemPermissions::name('supplier_purchase_statements', 'view'),
            SystemPermissions::name('supplier_purchases', 'create'),
            SystemPermissions::name('supplier_payments', 'create'),
            SystemPermissions::name('inventory', 'view'),
            SystemPermissions::name('inventory', 'create'),
        ], $accountant->permissions()->pluck('name')->all());

        $this->actingAs($superAdmin, 'superadmin')
            ->withSession(['locale' => 'ar'])
            ->get(route('superadmin.permissions.index', [
                'tenant_id' => $tenant->id,
                'user_id' => $accountant->id,
            ]))
            ->assertOk()
            ->assertSee('supplier-accountant@example.test')
            ->assertSee('أرصدة الموردين')
            ->assertSee('مشتريات الموردين')
            ->assertSee('كشف حساب مشتريات الموردين')
            ->assertSee('المخزون')
            ->assertDontSee('دليل الحسابات');
    }

    public function test_user_cannot_save_permissions_for_another_companys_account(): void
    {
        $tenant = Tenant::query()->create(['name' => 'الشركة الأولى', 'status' => true]);
        $otherTenant = Tenant::query()->create(['name' => 'الشركة الثانية', 'status' => true]);
        $user = User::withoutGlobalScopes()->create([
            'name' => 'مستخدم شركة أخرى',
            'email' => 'other@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $otherTenant->id,
        ]);
        $superAdmin = User::withoutGlobalScopes()->create([
            'name' => 'Super Admin',
            'email' => 'superadmin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'is_super_admin' => true,
        ]);

        $this->actingAs($superAdmin, 'superadmin')
            ->post(route('superadmin.permissions.update'), [
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'permissions' => [SystemPermissions::name('admin_dashboard', 'view')],
            ])
            ->assertNotFound();

        $this->assertFalse($user->fresh()->system_permissions_managed);
        $this->assertDatabaseCount('model_has_permissions', 0);
    }

    public function test_managed_user_must_have_permission_for_admin_dashboard(): void
    {
        $tenant = Tenant::query()->create(['name' => 'شركة الاختبار', 'status' => true]);
        $user = User::withoutGlobalScopes()->create([
            'name' => 'مدير الشركة',
            'email' => 'admin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenant->id,
            'system_permissions_managed' => true,
        ]);

        $this->actingAs($user, 'admin')->get('/admin/dashboard')->assertForbidden();

        $user->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('admin_dashboard', 'view'),
            'web'
        ));

        $this->actingAs($user, 'admin')
            ->get('/admin/dashboard')
            ->assertRedirect(route('accounting.home'));
    }

    public function test_admin_requires_explicit_permissions_even_when_permissions_are_not_marked_managed(): void
    {
        $tenant = Tenant::query()->create(['name' => 'شركة الاختبار', 'status' => true]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'مدير الشركة',
            'email' => 'admin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenant->id,
            'system_permissions_managed' => false,
        ]);

        $this->assertFalse($admin->system_permissions_managed);
        $this->assertFalse(SystemPermissions::allows($admin, 'admin_dashboard', 'view'));
        $this->actingAs($admin, 'admin')->get('/admin/dashboard')->assertForbidden();

        $admin->givePermissionTo(Permission::findOrCreate(
            SystemPermissions::name('admin_dashboard', 'view'),
            'web'
        ));

        $this->assertTrue(SystemPermissions::allows($admin, 'admin_dashboard', 'view'));
        $this->actingAs($admin, 'admin')
            ->get('/admin/dashboard')
            ->assertRedirect(route('accounting.home'));
    }

    public function test_company_admin_can_assign_only_staff_permissions_to_staff_in_their_company(): void
    {
        $tenant = Tenant::query()->create(['name' => 'شركة الاختبار', 'status' => true]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'مدير الشركة',
            'email' => 'admin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenant->id,
            'system_permissions_managed' => true,
        ]);
        $admin->givePermissionTo([
            Permission::findOrCreate(SystemPermissions::name('users', 'view'), 'web'),
            Permission::findOrCreate(SystemPermissions::name('users', 'update'), 'web'),
            Permission::findOrCreate(SystemPermissions::name('staff_dashboard', 'view'), 'web'),
            Permission::findOrCreate(SystemPermissions::name('operations', 'view'), 'web'),
        ]);
        $staff = User::withoutGlobalScopes()->create([
            'name' => 'موظف الشركة',
            'email' => 'staff@example.test',
            'password' => 'password',
            'role' => 'staff',
            'status' => true,
            'tenant_id' => $tenant->id,
        ]);

        $this->actingAs($admin, 'admin')
            ->get(route('admin.user-permissions'))
            ->assertOk()
            ->assertSee('staff@example.test')
            ->assertViewHas('users', fn ($users): bool => $users->count() === 1
                && $users->first()->is($staff))
            ->assertDontSee('system.accounts.view');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.user-permissions.update'), [
                'user_id' => $staff->id,
                'permissions' => [
                    SystemPermissions::name('staff_dashboard', 'view'),
                    SystemPermissions::name('operations', 'view'),
                ],
            ])
            ->assertRedirect(route('admin.user-permissions', ['user' => $staff->id]));

        $staff->refresh();
        $this->assertTrue($staff->system_permissions_managed);
        $this->assertTrue(SystemPermissions::allows($staff, 'staff_dashboard', 'view'));
        $this->assertTrue(SystemPermissions::allows($staff, 'operations', 'view'));
        $this->assertFalse(SystemPermissions::allows($staff, 'accounts', 'view'));

        $admin->revokePermissionTo(SystemPermissions::name('operations', 'view'));
        $this->assertFalse(SystemPermissions::allows($staff->fresh(), 'operations', 'view'));
    }

    public function test_company_admin_cannot_assign_permissions_not_granted_by_super_admin(): void
    {
        $tenant = Tenant::query()->create(['name' => 'شركة الاختبار', 'status' => true]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'مدير الشركة',
            'email' => 'admin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenant->id,
            'system_permissions_managed' => true,
        ]);
        $admin->givePermissionTo([
            Permission::findOrCreate(SystemPermissions::name('users', 'view'), 'web'),
            Permission::findOrCreate(SystemPermissions::name('users', 'update'), 'web'),
        ]);
        $staff = User::withoutGlobalScopes()->create([
            'name' => 'موظف الشركة',
            'email' => 'staff@example.test',
            'password' => 'password',
            'role' => 'staff',
            'status' => true,
            'tenant_id' => $tenant->id,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.user-permissions.update'), [
                'user_id' => $staff->id,
                'permissions' => [SystemPermissions::name('staff_dashboard', 'view')],
            ])
            ->assertSessionHasErrors('permissions.0');

        $this->assertFalse($staff->fresh()->system_permissions_managed);
        $this->assertDatabaseCount('model_has_permissions', 2);
    }

    public function test_super_admin_can_grant_regional_booking_permissions_for_admin_delegation(): void
    {
        $tenant = Tenant::query()->create(['name' => 'شركة الحجوزات', 'status' => true]);
        $admin = User::withoutGlobalScopes()->create([
            'name' => 'مدير الشركة',
            'email' => 'booking-admin@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'tenant_id' => $tenant->id,
        ]);
        $staff = User::withoutGlobalScopes()->create([
            'name' => 'موظف الحجوزات',
            'email' => 'booking-staff@example.test',
            'password' => 'password',
            'role' => 'staff',
            'status' => true,
            'tenant_id' => $tenant->id,
        ]);
        $this->assertFalse(SystemPermissions::allows($staff, 'staff_bookings', 'view'));
        $this->actingAs($staff, 'staff')
            ->get(route('staff.bookings.index'))
            ->assertForbidden();

        $superAdmin = User::withoutGlobalScopes()->create([
            'name' => 'Super Admin',
            'email' => 'superadmin-bookings@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => true,
            'is_super_admin' => true,
        ]);

        $permissionNames = [
            SystemPermissions::name('users', 'view'),
            SystemPermissions::name('users', 'update'),
            SystemPermissions::name('staff_bookings', 'view'),
            SystemPermissions::name('staff_bookings', 'update'),
        ];

        $this->actingAs($superAdmin, 'superadmin')
            ->withSession(['locale' => 'ar'])
            ->get(route('superadmin.permissions.index', [
                'tenant_id' => $tenant->id,
                'user_id' => $admin->id,
            ]))
            ->assertOk()
            ->assertSee('حجوزات المناطق');

        $this->actingAs($superAdmin, 'superadmin')
            ->post(route('superadmin.permissions.update'), [
                'tenant_id' => $tenant->id,
                'user_id' => $admin->id,
                'permissions' => $permissionNames,
            ])
            ->assertRedirect(route('superadmin.permissions.index', [
                'tenant_id' => $tenant->id,
                'user_id' => $admin->id,
            ]));

        $this->assertContains(
            SystemPermissions::name('staff_bookings', 'view'),
            SystemPermissions::staffDelegableNames($admin->fresh())
        );
        $this->assertContains(
            SystemPermissions::name('staff_bookings', 'update'),
            SystemPermissions::staffDelegableNames($admin->fresh())
        );

        $this->actingAs($admin, 'admin')
            ->post(route('admin.user-permissions.update'), [
                'user_id' => $staff->id,
                'permissions' => [
                    SystemPermissions::name('staff_bookings', 'view'),
                    SystemPermissions::name('staff_bookings', 'update'),
                ],
            ])
            ->assertRedirect(route('admin.user-permissions', ['user' => $staff->id]));

        $staff = $staff->fresh();
        $this->assertTrue(SystemPermissions::allows($staff, 'staff_bookings', 'view'));
        $this->assertTrue(SystemPermissions::allows($staff, 'staff_bookings', 'update'));

        $admin->revokePermissionTo(SystemPermissions::name('staff_bookings', 'view'));
        $this->assertFalse(SystemPermissions::allows($staff->fresh(), 'staff_bookings', 'view'));
    }

}
