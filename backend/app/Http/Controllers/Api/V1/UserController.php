<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Identity\Services\RoleTemplateSync;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly RoleTemplateSync $roles) {}

    public function index(): JsonResponse
    {
        Gate::authorize('users.view');
        $memberships = OrganizationMembership::query()->with('user')->orderBy('created_at')->cursorPaginate(50);

        $memberships->through(fn ($m) => $this->present($m));

        return response()->json($memberships);
    }

    public function roles(): JsonResponse
    {
        Gate::authorize('roles.view');

        return response()->json(['data' => Role::query()->where('organization_id', $this->tenant->requireId())->with('permissions:id,name')->orderBy('name')->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'permissions' => $r->permissions->pluck('name')])]);
    }

    /** Add a person to the current organization (creating their identity if new). */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('users.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['nullable', Password::min(12)->letters()->mixedCase()->numbers()],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string'],
            'facility_ids' => ['sometimes', 'array'],
            'facility_ids.*' => [Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
        ]);

        $this->assertAssignable($request->user(), $data['roles']);
        $email = mb_strtolower($data['email']);

        $membership = DB::transaction(function () use ($data, $email) {
            $user = User::query()->where('email', $email)->first();
            if (! $user) {
                // New identities start 'invited' with an unusable random password until the invite/reset flow (later phase) sets one.
                $user = new User(['name' => $data['name'], 'email' => $email, 'phone' => $data['phone'] ?? null,
                    'password' => $data['password'] ?? Str::random(40)]);
                $user->status = isset($data['password']) ? 'active' : 'invited';
                $user->save();
            }

            if (OrganizationMembership::query()->where('user_id', $user->id)->exists()) {
                abort(422, 'This user is already a member of the organization.');
            }

            $membership = OrganizationMembership::query()->create(['user_id' => $user->id, 'status' => 'active']);
            $this->roles->sync($user, $this->tenant->requireId(), $data['roles']);
            $this->assignFacilities($membership, $data['facility_ids'] ?? []);

            return $membership;
        });

        return response()->json(['data' => $this->present($membership->load('user'))], 201);
    }

    public function update(Request $request, string $membershipId): JsonResponse
    {
        Gate::authorize('users.manage');
        $membership = OrganizationMembership::query()->with('user')->findOrFail($membershipId);
        $data = $request->validate([
            'roles' => ['sometimes', 'array', 'min:1'],
            'roles.*' => ['string'],
            'facility_ids' => ['sometimes', 'array'],
            'facility_ids.*' => [Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'status' => ['sometimes', Rule::in(['active', 'suspended'])],
        ]);

        DB::transaction(function () use ($data, $membership, $request) {
            if (isset($data['roles'])) {
                $this->assertAssignable($request->user(), $data['roles']);
                $this->roles->sync($membership->user, $this->tenant->requireId(), $data['roles']);
            }
            if (isset($data['facility_ids'])) {
                $this->assignFacilities($membership, $data['facility_ids']);
            }
            if (isset($data['status'])) {
                abort_if($membership->user_id === $request->user()->id, 422, 'You cannot change your own membership status.');
                $membership->update(['status' => $data['status']]);
            }
        });

        return response()->json(['data' => $this->present($membership->refresh()->load('user'))]);
    }

    /** Only roles that exist in THIS organization, and only owners may hand out ownership. */
    private function assertAssignable(User $actor, array $roleNames): void
    {
        $existing = Role::query()->where('organization_id', $this->tenant->requireId())->whereIn('name', $roleNames)->pluck('name')->all();
        abort_if(count(array_diff($roleNames, $existing)) > 0, 422, 'Unknown role.');
        abort_if(in_array('Organization Owner', $roleNames, true) && ! $actor->hasRole('Organization Owner'), 403);
    }

    private function assignFacilities(OrganizationMembership $membership, array $facilityIds): void
    {
        DB::table('user_facilities')->where('membership_id', $membership->id)->delete();
        foreach (array_values(array_unique($facilityIds)) as $i => $facilityId) {
            DB::table('user_facilities')->insert([
                'id' => (string) Str::ulid(), 'organization_id' => $membership->organization_id,
                'membership_id' => $membership->id, 'facility_id' => $facilityId, 'is_primary' => $i === 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function present(OrganizationMembership $m): array
    {
        $user = $m->user;
        $user->unsetRelation('roles');

        return [
            'membership_id' => $m->id,
            'user_id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => $m->status,
            'roles' => $user->getRoleNames()->values(),
            'facility_ids' => $m->assignedFacilityIds(),
        ];
    }
}
