<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TenantWriteLockMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = TenantContext::id();
        if ($request->isMethodSafe() || ! TenantContext::isInitialized() || $tenantId === null) {
            return $next($request);
        }

        return DB::transaction(function () use ($tenantId, $request, $next): Response {
            $tenant = DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();
            abort_if(! $tenant, 403, 'الشركة الحالية غير موجودة.');

            return $next($request);
        });
    }
}
