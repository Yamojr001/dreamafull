<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * Role matrix for Dreama Admin APIs (Build Guide Section 5.2 & 5.5):
 * - super_admin: full governance, user & role management, audit log, settings, overview, rules (except sole clinician approval)
 * - admin: all super_admin access EXCEPT user management (overview, screenings, ogtt, changes, alerts, messages, rules draft, reports, audit log)
 * - clinician: clinical overview, screenings (de-identified), ogtt, alerts review, messages, rules draft/approve/publish
 * - analyst: overview, de-identified screenings & ogtt views, de-identified reports (NEVER users/PII or alerts)
 * - support: member account support (read-only users, overview), NEVER raw health data, rules, or audit log
 */
final class AdminAccess
{
    public static function canViewOverview(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin', 'clinician', 'analyst', 'support']);
    }

    public static function canViewHealthAggregates(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin', 'clinician', 'analyst']);
    }

    public static function canManageAlerts(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin', 'clinician']);
    }

    public static function canManageUsers(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'support']);
    }

    public static function canManageStaffRoles(User $user): bool
    {
        return $user->hasRole('super_admin');
    }

    public static function canManageMessages(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin', 'clinician']);
    }

    public static function canDraftRules(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin', 'clinician']);
    }

    public static function canApproveOrPublishRules(User $user): bool
    {
        return $user->hasRole('clinician');
    }

    public static function canExportReports(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin', 'clinician', 'analyst']);
    }

    public static function canViewAuditLog(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin']);
    }
}
