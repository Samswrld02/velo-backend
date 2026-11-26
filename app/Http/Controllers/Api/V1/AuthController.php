<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $guard = Auth::guard('web');

        if (! $guard->validate($request->only('email', 'password'))) {
            return response()->json([
                'message' => 'De inloggegevens zijn onjuist.',
                'code' => ErrorCode::InvalidCredentials->value,
            ], 401);
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();

        if (! $user->active) {
            return response()->json([
                'message' => 'Uw account is gedeactiveerd.',
                'code' => ErrorCode::AccountDeactivated->value,
            ], 403);
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put('login.id', $user->getKey());

            TwoFactorAuthenticationChallenged::dispatch($user);

            return response()->json(['two_factor' => true]);
        }

        $guard->login($user);
        $request->session()->regenerate();

        $user->load('roles');

        return response()->json([
            'user' => new UserResource($user),
        ]);
    }

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function me(Request $request): UserResource
    {
        /** @var User $user */
        $user = $request->user();
        $user->load('roles');

        return new UserResource($user);
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        Password::sendResetLink($request->only('email'));

        return response()->json([
            'message' => 'Als dit e-mailadres bij ons bekend is, ontvangt u een herstelmail.',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::reset(
            $request->only('email', 'token', 'password', 'password_confirmation'),
            function (User $user, string $password) {
                $user->forceFill(['password' => Hash::make($password)])->save();
                event(new PasswordReset($user));
            }
        );

        if ($status === Password::RESET_THROTTLED) {
            return response()->json([
                'message' => 'Te veel verzoeken. Probeer het later opnieuw.',
                'code' => ErrorCode::PasswordResetThrottled->value,
            ], 429);
        }

        if ($status === Password::PASSWORD_RESET) {
            return response()->json([
                'message' => 'Uw wachtwoord is opnieuw ingesteld.',
            ]);
        }

        return response()->json([
            'message' => 'Het wachtwoordhersteltoken is ongeldig of verlopen.',
            'code' => ErrorCode::InvalidPasswordResetToken->value,
        ], 422);
    }
}
