<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\DeletedAccount;
use App\Models\EmailDelivery;
use App\Models\User;
use App\Notifications\AccountApplicationReceived;
use App\Support\CustomerNotifier;
use App\Support\CustomerPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = User::create([
            'name'            => $request->name,
            'email'           => $request->email,
            'password'        => $request->password,
            'approval_status' => 'pending',
        ]);

        DeletedAccount::forget($request->email);

        // #13: queued; a mail failure never turns a saved registration into an error.
        CustomerNotifier::send($user, new AccountApplicationReceived);

        return response()->json([
            'message' => 'Registration successful. Your account is pending approval before you can log in.',
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        // "email" may also be a WooCommerce username or an ERP contact code (see User::findForLogin).
        $user = User::findForLogin($request->email);

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        if ($user->approval_status !== 'approved') {
            return response()->json(['message' => 'Your account is pending approval.'], 403);
        }

        return $this->tokenResponse(auth('api')->login($user), $user);
    }

    public function validate(): JsonResponse
    {
        return response()->json([
            'valid' => true,
            'user'  => $this->formatUser(auth('api')->user()),
        ]);
    }

    public function refresh(): JsonResponse
    {
        try {
            $token = auth('api')->refresh();

            // refresh() blacklists the request's token, so auth('api')->user() would read that old token and
            // return null (formatUser(null) was a 500). Resolve the user from the newly issued token instead.
            $user = auth('api')->setToken($token)->user();
        } catch (\Exception $e) {
            return response()->json(['message' => 'Token cannot be refreshed'], 401);
        }

        if (! $user) {
            return response()->json(['message' => 'Token cannot be refreshed'], 401);
        }

        return $this->tokenResponse($token, $user);
    }

    public function logout(): JsonResponse
    {
        auth('api')->logout();
        return response()->json(['message' => 'Logged out successfully']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'string', 'max:255']]);

        // Always return 200 to prevent user enumeration. A WooCommerce customer gets their login
        // details instead of a link (User::sendPasswordResetNotification).
        // A mail failure must not change the answer either: a 500 for a registered address only would tell which
        // addresses have an account. It is logged (no address, no token) and shown on the admin email status page.
        if ($user = User::findForLogin($request->email)) {
            try {
                Password::broker()->sendResetLink(['email' => $user->email]);
            } catch (\Throwable $e) {
                EmailDelivery::recordFailedSend($user, $user->hasWooLogin() ? 'WooLoginDetails' : 'ResetPassword', $e);
                Log::error('Password reset email could not be sent', ['user_id' => $user->id, 'error' => EmailDelivery::safeError($e)]);
            }
        }

        return response()->json(['message' => 'If that email address is registered, a password reset link has been sent.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token'                 => ['required', 'string'],
            'email'                 => ['required', 'email'],
            'password'              => CustomerPassword::rules(),
            'password_confirmation' => ['required', 'string'],
        ]);

        if (User::where('email', $request->email)->first()?->hasWooLogin()) {
            return response()->json(['message' => User::WOO_PASSWORD_MESSAGE], 422);
        }

        $status = Password::broker()->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill(['password' => Hash::make($password)])->save();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => 'This password reset link is invalid or has expired.',
            ], 422);
        }

        return response()->json(['message' => 'Password has been reset successfully.']);
    }

    private function tokenResponse(string $token, ?User $user = null): JsonResponse
    {
        return response()->json([
            'access_token' => $token,
            'token_type'   => 'bearer',
            'expires_in'   => config('jwt.ttl') * 60,
            'user'         => $this->formatUser($user ?? auth('api')->user()),
        ]);
    }

    private function formatUser(User $user): array
    {
        return [
            'id'             => $user->id,
            'name'           => $user->name,
            'email'          => $user->email,
            'phone'          => $user->phone,
            'address'        => $user->address,
            'state'          => $user->state,
            'erp_contact_id' => $user->erp_contact_id,
            'approval_status' => $user->approval_status,
        ];
    }
}
