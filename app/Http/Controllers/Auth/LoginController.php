<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LoginController extends Controller
{
    /**
     * Show the login form.
     */
    public function showLoginForm()
    {
        return view('auth.login');
    }

    /**
     * Handle login request.
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (Auth::attempt($credentials, $request->filled('remember'))) {
            $user = Auth::user();

            if ($user?->hasRole('Employee') && ! $user->is_active) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return back()->withErrors([
                    'email' => 'The provided credentials do not match our records.',
                ])->onlyInput('email');
            }

            $request->session()->regenerate();

            // Log the activity
            ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'login',
                'description' => 'User logged in',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            if ($user && $user->getAttribute('must_change_password')) {
                return redirect()->route('change-password')->with(
                    'password_change_required',
                    'Change your temporary password before accessing your account.'
                );
            }

            if ($user && $user->hasRole('Employee')) {
                return redirect()->intended(route('employee.attendance.index'));
            }

            if ($user && $user->hasRole('HR Admin')) {
                return redirect()->route('admin.attendance.hr-admin');
            }

            return redirect()->intended(route('admin.dashboard'));
        }

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    /**
     * Show password change form.
     */
    public function showChangePasswordForm()
    {
        return view('auth.change-password');
    }

    /**
     * Handle password change.
     */
    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|current_password',
            'password' => 'required|min:8|confirmed|different:current_password',
            'password_confirmation' => 'required',
        ]);

        $user = Auth::user();
        $mustChangePassword = $user->getAttribute('must_change_password');
        $user->update([
            'password' => $request->input('password'),
            'must_change_password' => false,
        ]);

        ActivityLog::create([
            'user_id' => Auth::id(),
            'action' => 'password_change',
            'description' => 'User changed password',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        if ($mustChangePassword && $user->hasRole('Employee')) {
            return redirect()->route('employee.attendance.index')->with('success', 'Password changed successfully.');
        }

        if ($mustChangePassword && $user->hasRole('HR Admin')) {
            return redirect()->route('admin.attendance.hr-admin')->with('success', 'Password changed successfully.');
        }

        if ($mustChangePassword) {
            return redirect()->route('admin.dashboard')->with('success', 'Password changed successfully.');
        }

        return back()->with('success', 'Password changed successfully.');
    }
}
