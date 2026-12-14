<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\TeamAssignment;
use App\Models\User;
use App\Models\Wallet;
use App\Services\GoldenEggService;
use App\Services\OtpService;
use App\Services\TeamTransferService;
use App\Services\WelcomeBonusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerAuthController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.login');
    }

    public function showRegister(Request $request): View
    {
        return view('auth.register', [
            'referralCode' => $request->query('ref'),
        ]);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->attemptWhen(
            $credentials,
            function (User $user) use ($request): bool {
                if ($user->status === 'suspended') {
                    throw ValidationException::withMessages([
                        'username' => __('auth.account_suspended'),
                    ]);
                }

                if ($user->team_paused_at) {
                    $notice = TeamAssignment::loginNotice($user);
                    $request->session()->flash('team_notice', $notice);
                    throw ValidationException::withMessages(['username' => $notice['message']]);
                }

                return true;
            },
            $request->boolean('remember'),
        )) {
            return back()
                ->withErrors([
                    'username' => 'Invalid username or password.',
                ])
                ->onlyInput('username');
        }

        $request->session()->regenerate();
        $user = $request->user();

        $user->forceFill([
            'last_login_ip' => $request->ip(),
            'last_login_at' => now(),
        ])->save();

        $user->loginLogs()->create([
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'login_at' => now(),
            'meta' => [
                'type' => 'login',
            ],
        ]);

        return redirect()->intended(route('dashboard'));
    }

    public function register(
        Request $request,
        WelcomeBonusService $welcomeBonusService,
        GoldenEggService $goldenEggService,
        OtpService $otpService
    ): RedirectResponse {
        $request->merge([
            'phone' => $otpService->normalizePhone((string) $request->input('phone')),
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],

            'username' => [
                'required',
                'string',
                'alpha_dash',
                'min:4',
                'max:32',
                Rule::unique('users', 'username'),
            ],

            'phone' => [
                'required',
                'string',
                'max:40',
                Rule::unique('users', 'phone'),
            ],

            'otp_code' => [
                'required',
                'string',
                'digits:6',
            ],

            'referral_code' => [
                'required',
                'string',
                'exists:users,referral_code',
            ],

            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
            ],
        ]);
        TeamTransferService::registrationReferrer($data['referral_code']);
        $otpService->verify($data['phone'], 'register', $data['otp_code']);

        $user = DB::transaction(function () use ($data, $request, $welcomeBonusService, $goldenEggService): User {
            $referrer = TeamTransferService::registrationReferrer($data['referral_code'], lock: true);
            $user = User::query()->create([
                'name' => $data['name'],
                'username' => $data['username'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'referrer_id' => $referrer?->id,
                'referral_code' => $this->generateReferralCode(),
                'status' => 'inactive',
                'is_virtual' => false,
                'accumulated_recharge' => 0,
                'registered_ip' => $request->ip(),
                'last_login_ip' => $request->ip(),
                'last_login_at' => now(),
                'order_status' => true,
                'withdraw_status' => true,
                'phone_verified_at' => now(),
            ]);

            Wallet::query()->firstOrCreate([
                'user_id' => $user->id,
                'type' => Wallet::TYPE_RECHARGE,
            ], [
                'balance' => 0,
                'locked_balance' => 0,
            ]);

            Wallet::query()->firstOrCreate([
                'user_id' => $user->id,
                'type' => Wallet::TYPE_WITHDRAWABLE,
            ], [
                'balance' => 0,
                'locked_balance' => 0,
            ]);

            TeamTransferService::inheritAssignment($user, $referrer);
            $welcomeBonusService->give($user);
            $goldenEggService->registerInvitee($user);

            return $user;
        });

        Auth::login($user);

        $user->loginLogs()->create([
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'login_at' => now(),
            'meta' => [
                'type' => 'register_login',
            ],
        ]);

        return redirect()
            ->route('dashboard')
            ->with('success', 'Account created successfully.');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('login')
            ->with('success', 'Logged out successfully.');
    }

    private function generateReferralCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (User::query()->where('referral_code', $code)->exists());

        return $code;
    }
}
