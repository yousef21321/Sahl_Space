<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\Role;
use App\Models\RoleChangeRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RoleChangeRequestController extends Controller
{
    public function mine(Request $request)
    {
        return response()->json([
            'request' => RoleChangeRequest::where('user_id', $request->user()->id)->latest()->first(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['requested_role' => 'required|in:designer,industor']);
        $user = $request->user();
        abort_unless($user->role?->name === 'user', 403, 'Only regular users can request a role change.');

        $roleRequest = DB::transaction(function () use ($data, $user) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            // A user may submit only one role change request, even if it is later declined.
            $existing = RoleChangeRequest::where('user_id', $user->id)->latest('id')->first();
            if ($existing) return $existing;
            $created = RoleChangeRequest::create(['user_id' => $user->id, 'current_role' => $user->role?->name ?? 'user', 'requested_role' => $data['requested_role']]);
            $admins = User::whereHas('role', fn ($q) => $q->where('name', 'admin'))->pluck('id');
            foreach ($admins as $adminId) {
                Notification::create([
                    'user_id' => $adminId,
                    'type' => 'role_change_request',
                    'title' => 'New role change request',
                    'body' => $user->name.' requested the '.$data['requested_role'].' role.',
                    'data' => ['request_id' => $created->id, 'user_id' => $user->id],
                    'created_at' => now(),
                ]);
            }
            return $created;
        });

        return response()->json($roleRequest, $roleRequest->wasRecentlyCreated ? 201 : 200);
    }

    public function adminIndex(Request $request)
    {
        $query = RoleChangeRequest::with(['user:id,name,email,role_id', 'user.role:id,name,display_name'])
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest();
        return response()->json($query->paginate(20));
    }

    public function pendingCount()
    {
        return response()->json([
            'count' => RoleChangeRequest::where('status', 'pending')->count(),
        ]);
    }

    public function approve(Request $request, RoleChangeRequest $roleChangeRequest)
    {
        return DB::transaction(function () use ($request, $roleChangeRequest) {
            $item = RoleChangeRequest::whereKey($roleChangeRequest->id)->lockForUpdate()->firstOrFail();
            abort_unless($item->status === 'pending', 422, 'This request has already been reviewed.');
            $role = Role::where('name', $item->requested_role)->firstOrFail();
            $item->user()->update(['role_id' => $role->id]);
            $item->update(['status' => 'approved', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
            Notification::create(['user_id' => $item->user_id, 'type' => 'role_change_approved', 'title' => 'Role request approved', 'body' => 'Your account role is now '.$item->requested_role.'.', 'data' => ['request_id' => $item->id], 'created_at' => now()]);
            return response()->json($item->load('user.role'));
        });
    }

    public function reject(Request $request, RoleChangeRequest $roleChangeRequest)
    {
        $data = $request->validate(['review_note' => 'nullable|string|max:1000']);
        $item = $roleChangeRequest;
        abort_unless($item->status === 'pending', 422, 'This request has already been reviewed.');
        $item->update(['status' => 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['review_note'] ?? null]);
        Notification::create(['user_id' => $item->user_id, 'type' => 'role_change_rejected', 'title' => 'Role request update', 'body' => $data['review_note'] ?? 'Your role change request was declined.', 'data' => ['request_id' => $item->id], 'created_at' => now()]);
        return response()->json($item);
    }
}
