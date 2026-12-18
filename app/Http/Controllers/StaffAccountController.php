<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StaffAccountController extends Controller
{
    public function index(): View
    {
        return view('staff-accounts.index', [
            'staff' => User::query()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', Rule::in(['owner', 'manager', 'onsite_manager'])],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $data['role'],
            'is_active' => true,
        ]);

        AuditLog::record('staff.created', $user, [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
        ]);

        return back()->with('status', 'Staff account created for '.$user->name.'.');
    }

    /**
     * Set a new password for an existing staff member.
     */
    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $user = User::findOrFail($data['user_id']);
        $user->update(['password' => $data['password']]);

        AuditLog::record('staff.password', $user, [
            'name' => $user->name,
            'email' => $user->email,
        ]);

        return back()->with('status', 'New password set for '.$user->name.'.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::in(['owner', 'manager', 'onsite_manager'])],
            'is_active' => ['required', 'boolean'],
        ]);

        $staysOwner = $data['role'] === 'owner' && (bool) $data['is_active'];

        // Never leave the venue without an active owner.
        if ($user->role === 'owner' && $user->is_active && ! $staysOwner
            && User::query()->where('role', 'owner')->where('is_active', true)->count() <= 1) {
            return back()->withErrors(['role' => 'This is the only active owner. Add another owner first.']);
        }

        $user->update([
            'role' => $data['role'],
            'is_active' => (bool) $data['is_active'],
        ]);

        AuditLog::record('staff.updated', $user, [
            'name' => $user->name,
            'role' => $user->role,
            'is_active' => $user->is_active,
        ]);

        return back()->with('status', $user->name.' updated.');
    }
}
