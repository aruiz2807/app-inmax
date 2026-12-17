<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ProfileSelectionController extends Controller
{
    /**
     * Show the profile selection screen during login.
     */
    public function index(Request $request)
    {
        $profileIds = session('login.pending_profiles');

        // If no pending profiles are in session, redirect to standard login
        if (!$profileIds || !is_array($profileIds)) {
            return redirect()->route('login');
        }

        // Fetch matching User models for selection
        $users = User::with('policy')->whereIn('id', $profileIds)->orderBy('id')->get();

        return view('auth.profile-selection', [
            'users' => $users,
            'selectRoute' => 'login.profiles.select',
            'backRoute' => 'login',
            'backLabel' => 'Regresar al inicio de sesión',
        ]);
    }

    /**
     * Log in as the selected profile.
     */
    public function select(Request $request, int $id)
    {
        $profileIds = session('login.pending_profiles');

        // Ensure the chosen profile ID is one of the validated pending profile IDs
        if (!$profileIds || !in_array($id, $profileIds)) {
            abort(403, 'Unauthorized profile selection.');
        }

        // Programmatically authenticate as the chosen user profile
        Auth::guard('web')->loginUsingId($id, session('login.remember', false));

        // Clean up session state
        session()->forget(['login.pending_profiles', 'login.remember']);

        // Redirect to intended route or default user home dashboard
        return redirect()->intended('/user/home');
    }

    /**
     * Show the profile switcher for an already-authenticated user.
     */
    public function authenticatedIndex()
    {
        $users = Auth::user()->familyProfiles();

        return view('auth.profile-selection', [
            'users' => $users,
            'selectRoute' => 'user.profiles.select',
            'backRoute' => 'user.home',
            'backLabel' => 'Regresar al inicio',
        ]);
    }

    /**
     * Switch the active session to another family or pet profile.
     */
    public function authenticatedSelect(Request $request, int $id)
    {
        $allowedIds = Auth::user()->familyProfiles()->pluck('id')->all();

        if (! in_array($id, $allowedIds, true)) {
            abort(403, 'Unauthorized profile selection.');
        }

        $targetUser = User::findOrFail($id);

        $request->session()->forget(['password_hash_web', 'password_hash_sanctum']);

        Auth::guard('web')->login($targetUser);
        Auth::setUser($targetUser);
        $request->setUserResolver(fn () => $targetUser);

        if ($targetUser->getAuthPassword()) {
            $request->session()->put([
                'password_hash_web' => $targetUser->getAuthPassword(),
                'password_hash_sanctum' => $targetUser->getAuthPassword(),
            ]);
        }

        return redirect()->route('user.home');
    }
}
