<x-staff-layout :title="__('Staff accounts')">
    <div class="rn-page-head">
        <div>
            <h1 class="rn-h1">Staff accounts</h1>
            <p class="rn-sub">Add staff, set the role, or turn an account off.</p>
        </div>
        <span class="rn-badge">Owner only</span>
    </div>

    @if (session('status'))
        <div class="rn-flash">{{ session('status') }}</div>
    @endif

    @if ($errors->has('role'))
        <div class="rn-err">{{ $errors->first('role') }}</div>
    @endif

    <div class="rn-split">
        <div class="rn-card">
            <h3>Staff</h3>

            <table class="rn-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Active</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($staff as $user)
                        <tr>
                            <td>{{ $user->name }}</td>
                            <td class="rn-note">{{ $user->email }}</td>
                            <td>
                                <form method="POST" action="{{ route('staff-accounts.update', $user) }}" class="rn-inline">
                                    @csrf
                                    @method('PATCH')
                                    <select name="role">
                                        <option value="owner" @selected($user->role === 'owner')>Owner</option>
                                        <option value="manager" @selected($user->role === 'manager')>Manager</option>
                                        <option value="onsite_manager" @selected($user->role === 'onsite_manager')>Onsite manager</option>
                                    </select>
                                    <select name="is_active">
                                        <option value="1" @selected($user->is_active)>Active</option>
                                        <option value="0" @selected(! $user->is_active)>Inactive</option>
                                    </select>
                                    <button type="submit" class="rn-btn sm">Save</button>
                                </form>
                            </td>
                            <td>
                                @if ($user->is_active)
                                    <span class="rn-badge green">On</span>
                                @else
                                    <span class="rn-badge warn">Off</span>
                                @endif
                            </td>
                            <td></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <aside class="rn-side-panel">
            <h3>Add a staff member</h3>

            <form method="POST" action="{{ route('staff-accounts.store') }}" class="rn-form">
                @csrf
                <label class="rn-field">Name
                    <input type="text" name="name" maxlength="100" required>
                </label>
                <label class="rn-field">Email
                    <input type="email" name="email" maxlength="150" required>
                </label>
                <label class="rn-field">Password
                    <input type="password" name="password" minlength="8" required>
                </label>
                <label class="rn-field">Role
                    <select name="role" required>
                        <option value="onsite_manager">Onsite manager</option>
                        <option value="manager">Manager</option>
                        <option value="owner">Owner</option>
                    </select>
                </label>
                <button type="submit" class="rn-btn primary">Add staff</button>
            </form>

            <form method="POST" action="{{ route('staff-accounts.password') }}" class="rn-form rn-form-sep">
                @csrf

                <h3>Set a new password</h3>

                <label class="rn-field">Staff
                    <select name="user_id" required>
                        @foreach ($staff as $user)
                            <option value="{{ $user->id }}">{{ $user->name }} · {{ $user->email }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="rn-field">New password
                    <input type="password" name="password" minlength="8" required>
                </label>

                <button type="submit" class="rn-btn">Set password</button>
            </form>
        </aside>
    </div>
</x-staff-layout>
