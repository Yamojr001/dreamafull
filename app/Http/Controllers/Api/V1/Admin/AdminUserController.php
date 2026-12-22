<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Policies\AdminAccess;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

/**
 * Identity & RBAC staff management.
 * - Read list: super_admin and support (never analysts or clinicians; zero health data joined).
 * - Create staff, edit roles, suspend/activate: strictly super_admin, with immutable audit logging.
 */
final class AdminUserController extends Controller
{
    private const STAFF_ROLES = ['super_admin', 'admin', 'clinician', 'analyst', 'support'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor === null || !AdminAccess::canManageUsers($actor), 403);

        $query = User::query()
            ->with('roles:id,name')
            ->select(['id', 'name', 'username', 'email', 'phone', 'password', 'language', 'state', 'status', 'created_at'])
            ->latest();

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like): void {
                $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('username', 'like', $like);
            });
        }

        $roleFilter = trim((string) $request->query('role', ''));
        if ($roleFilter === 'member') {
            $query->doesntHave('roles');
        } elseif ($roleFilter !== '' && in_array($roleFilter, [...self::STAFF_ROLES, 'doctor'], true)) {
            $query->whereHas('roles', fn ($q) => $q->where('name', $roleFilter));
        }

        $paginator = $query->paginate(25);
        $paginator->through(fn (User $u): array => $this->serializeUser($u));

        return response()->json($paginator);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor === null || !AdminAccess::canManageStaffRoles($actor), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'username' => ['nullable', 'string', 'min:3', 'max:40', 'regex:/^[a-zA-Z0-9._-]+$/', Rule::unique('users', 'username')],
            'password' => ['required', 'string', 'min:8', 'max:128'],
            'language' => ['nullable', 'in:en,ha'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', Rule::in(self::STAFF_ROLES)],
        ]);

        foreach (self::STAFF_ROLES as $roleName) {
            Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        $assignedRoles = array_values(array_unique($data['roles']));

        $created = User::query()->create([
            'name' => trim($data['name']),
            'email' => strtolower(trim($data['email'])),
            'username' => isset($data['username']) && trim((string) $data['username']) !== ''
                ? strtolower(trim((string) $data['username']))
                : null,
            'password' => $data['password'],
            'language' => $data['language'] ?? 'en',
            'status' => 'active',
        ]);

        $created->syncRoles($assignedRoles);

        $this->audit->record($actor, 'staff.created', "user:{$created->id}", [
            'roles' => $assignedRoles,
        ]);

        return response()->json($this->serializeUser($created->fresh('roles') ?? $created), 201);
    }

    public function updateRoles(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor === null || !AdminAccess::canManageStaffRoles($actor), 403);

        $data = $request->validate([
            'roles' => ['present', 'array'],
            'roles.*' => ['required', 'string', Rule::in(self::STAFF_ROLES)],
            'password' => ['nullable', 'string', 'min:8', 'max:128'],
        ]);

        $target = User::query()->with('roles')->findOrFail($id);
        $beforeRoles = $target->getRoleNames()->values()->all();
        $requestedStaffRoles = array_values(array_unique($data['roles']));

        // Preserve external doctor portal role if present (managed via Doctor Verification)
        $preservedDoctor = in_array('doctor', $beforeRoles, true) ? ['doctor'] : [];
        $nextRoles = array_values(array_unique([...$requestedStaffRoles, ...$preservedDoctor]));

        // Prevent removing super_admin from the last active super administrator
        $wasSuperAdmin = in_array('super_admin', $beforeRoles, true);
        $willBeSuperAdmin = in_array('super_admin', $nextRoles, true);
        if ($wasSuperAdmin && !$willBeSuperAdmin && $this->activeSuperAdminCount() <= 1) {
            return response()->json([
                'message' => 'Cannot remove super_admin from the last active super administrator.',
            ], 422);
        }

        foreach (self::STAFF_ROLES as $roleName) {
            Role::query()->firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        if (!empty($data['password'])) {
            $target->password = (string) $data['password'];
            $target->save();
        }

        $target->syncRoles($nextRoles);

        $this->audit->record($actor, 'user.roles_updated', "user:{$target->id}", [
            'from' => $beforeRoles,
            'to' => $nextRoles,
            'password_updated' => !empty($data['password']),
        ]);

        return response()->json($this->serializeUser($target->fresh('roles') ?? $target));
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor === null || !AdminAccess::canManageStaffRoles($actor), 403);

        $data = $request->validate([
            'status' => ['required', 'in:active,suspended'],
        ]);

        $target = User::query()->with('roles')->findOrFail($id);

        if ($data['status'] === 'suspended') {
            if ($target->id === $actor->id) {
                return response()->json([
                    'message' => 'You cannot suspend your own administrator account.',
                ], 422);
            }
            if ($target->hasRole('super_admin') && $this->activeSuperAdminCount() <= 1) {
                return response()->json([
                    'message' => 'Cannot suspend the last active super administrator.',
                ], 422);
            }
        }

        $target->status = $data['status'];
        $target->save();

        if ($data['status'] === 'suspended') {
            $target->tokens()->delete();
        }

        $this->audit->record($actor, 'user.status_updated', "user:{$target->id}", [
            'status' => $data['status'],
        ]);

        return response()->json($this->serializeUser($target->fresh('roles') ?? $target));
    }

    private function activeSuperAdminCount(): int
    {
        return User::query()
            ->where('status', 'active')
            ->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))
            ->count();
    }

    /** @return array<string, mixed> */
    private function serializeUser(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'username' => $u->username,
            'email' => $u->email,
            'phone' => $u->phone,
            'language' => $u->language,
            'state' => $u->state,
            'status' => $u->status,
            'has_password' => $u->password !== null,
            'roles' => $u->getRoleNames()->values()->all(),
            'created_at' => $u->created_at?->toIso8601String(),
        ];
    }
}
