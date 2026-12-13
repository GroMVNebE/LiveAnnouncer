<?php

namespace App\Http;

use App\Infrastructure\Persistence\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccountController
{
    public function register(Request $request)
    {
        $request->merge(['email' => strtolower((string) $request->string('email'))]);
        $data = $request->validate([
            'name' => 'required|string|max:80', 'email' => 'required|email|max:254|unique:users',
            'password' => 'required|string|min:10|max:128|confirmed',
        ]);
        Auth::login(User::create($data));
        $request->session()->regenerate();

        return redirect()->route('schedule');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email|max:254', 'password' => 'required|string|max:128']);
        $data['email'] = strtolower($data['email']);
        if (!Auth::attempt($data + ['disabled' => false])) {
            throw ValidationException::withMessages(['email' => 'Не удалось войти с указанными данными.']);
        }
        $request->session()->regenerate();
        return redirect()->route('schedule');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }

    public function users(Request $request)
    {
        abort_unless($request->user()->role === 'admin', 403);
        return view('users', ['users' => User::orderBy('id')->paginate(30)]);
    }

    public function toggle(Request $request, User $account)
    {
        abort_unless($request->user()->role === 'admin' && $account->role === 'streamer', 403);
        DB::transaction(function () use ($account) {
            $account = User::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $account->forceFill(['disabled' => !$account->disabled])->save();
            if ($account->disabled) {
                DB::table('sessions')->where('user_id', $account->id)->delete();
            }
        });
        return back()->with('notice', 'Доступ к кабинету обновлён.');
    }
}
