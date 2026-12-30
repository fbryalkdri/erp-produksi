<?php

namespace App\Domain\Erp;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class Access
{
    public const ROLES = [
        'owner' => ['sales.manage', 'sales.control', 'crm.manage', 'customers.manage', 'catalog.view', 'catalog.manage', 'sales.revise', 'inventory.view', 'inventory.manage', 'purchasing.manage', 'production.manage', 'delivery.manage', 'invoice.draft', 'invoice.post', 'users.manage', 'users.manage_basic', 'audit.view', 'sales.approve_credit', 'inventory.approve_count', 'finance.dashboard', 'odoo.upload'],
        'admin' => ['sales.manage', 'sales.control', 'crm.manage', 'customers.manage', 'catalog.view', 'catalog.manage', 'sales.revise', 'sales.approve_credit', 'inventory.view', 'inventory.manage', 'purchasing.manage', 'production.manage', 'delivery.manage', 'invoice.draft', 'invoice.post', 'users.manage_basic', 'finance.dashboard'],
        'sales' => ['sales.manage', 'crm.manage', 'customers.manage', 'catalog.view', 'inventory.view', 'production.view'],
        'production' => ['production.assigned', 'sales.view_assigned', 'inventory.view_assigned'],
    ];

    public const INDIVIDUAL = [
        'finance.view_cost', 'finance.view_margin', 'finance.view_profit', 'finance.post', 'finance.reverse',
        'finance.view_ledger', 'finance.manage_accounts', 'backup.manage', 'import.manage',
    ];

    public static function register(): void
    {
        $permissions = collect(self::ROLES)->flatten()->merge(self::INDIVIDUAL)->unique();

        foreach ($permissions as $permission) {
            // The old-data import page is closed once migration is done; ERP_LEGACY_IMPORT=true opens it again.
            Gate::define($permission, fn (User $user): bool => $user->active && ($permission !== 'odoo.upload' || config('erp.legacy_import')) && (
                in_array($permission, self::ROLES[$user->role] ?? [], true)
                || ($user->role === 'owner' && in_array($permission, self::INDIVIDUAL, true))
                || (in_array($permission, self::INDIVIDUAL, true)
                    && $user->role === 'admin'
                    && DB::table('user_permissions')->where('user_id', $user->id)->where('permission', $permission)->exists())
            ));
        }
    }
}
