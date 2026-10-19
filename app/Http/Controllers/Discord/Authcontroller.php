<?php

namespace App\Http\Controllers\Discord;

use App\Http\Controllers\Controller;
// use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;

class Authcontroller extends Controller
{
    public function discord() {
        return Socialite::driver('discord')->redirect();
    }

    public function discordRedirect() {
        $user = Socialite::driver('discord')->user();

       $user = User::firstOrCreate(
            [
                'email' => $user->email
            ], 
            [
                'name' => $user->name,
                'password' => Hash::make(Str::random(8))
            ]
        );

        

        Auth::login($user, true);

        return redirect(to: '/');
        
    }
}
