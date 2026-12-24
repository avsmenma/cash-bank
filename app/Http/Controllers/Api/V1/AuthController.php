<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BankTujuan;
use App\Models\CashbankApiToken;
use App\Models\User;
use App\Models\UserLoginLog;
use App\Services\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function health(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'app' => 'Cash Bank PTPN',
            'api_version' => '1.0',
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'username' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'allowed_roles' => ['nullable', 'array'],
            'allowed_roles.*' => ['string', 'max:40'],
        ]);

        $inputUsername = trim($validated['username']);
        $password = $validated['password'];

        // 1. Standard lookup by username
        $user = User::with('bankTujuan')->where('username', $inputUsername)->first();

        // 2. Fallback: VA unit name lookup (same as web AuthController, e.g. "GUMAS")
        if (!$user) {
            $bankTujuan = BankTujuan::where('nama_tujuan', 'LIKE', '%- ' . $inputUsername)
                ->orWhere('nama_tujuan', 'LIKE', '%- ' . strtoupper($inputUsername))
                ->orWhere('nama_tujuan', 'LIKE', '% ' . $inputUsername)
                ->orWhere('nama_tujuan', 'LIKE', '% ' . strtoupper($inputUsername))
                ->first();

            if ($bankTujuan) {
                $user = User::with('bankTujuan')
                    ->where('id_bank_tujuan', $bankTujuan->id_bank_tujuan)
                    ->where('role', 'va')
                    ->first();
            }
        }

        if (!$user || !Hash::check($password, $user->password)) {
            return response()->json([
                'success' => false,
                'code' => 'INVALID_CREDENTIALS',
                'message' => 'Username atau password salah.',
            ], 422);
        }

        // Cash Bank Desktop supports Admin and Virtual Account (VA) roles
        $role = strtolower(trim((string) ($user->role ?? '')));
        if (!in_array($role, ['admin', 'va'], true)) {
            return response()->json([
                'success' => false,
                'code' => 'FORBIDDEN_ROLE',
                'message' => 'Aplikasi Desktop Cash Bank saat ini mendukung Role Admin dan Virtual Account (VA). Role akun Anda: ' . ($user->role ?? 'unknown') . '.',
            ], 403);
        }

        if ($role === 'va' && empty($user->id_bank_tujuan)) {
            return response()->json([
                'success' => false,
                'code' => 'MISSING_VA_MAPPING',
                'message' => 'Akun Virtual Account ini belum terhubung ke unit Bank Tujuan.',
            ], 403);
        }

        $deviceName = trim((string) ($validated['device_name'] ?? 'CashBank Desktop Windows'));

        // Handle 2FA if enabled on this account
        if ($user->hasTwoFactorEnabled()) {
            $challengeToken = Str::random(64);
            Cache::put(
                $this->challengeCacheKey($challengeToken),
                [
                    'user_id' => $user->id,
                    'device_name' => $deviceName,
                ],
                now()->addMinutes(5)
            );

            return response()->json([
                'success' => true,
                'requires_2fa' => true,
                'challenge_token' => $challengeToken,
                'user' => $this->serializeUser($user),
                'message' => 'Masukkan kode 6 digit dari aplikasi Authenticator Anda.',
            ]);
        }

        return $this->issueTokenResponse($request, $user, $deviceName);
    }

    public function verify2fa(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'min:32', 'max:128'],
            'code' => ['required', 'string', 'size:6'],
        ]);

        $challengeKey = $this->challengeCacheKey($validated['challenge_token']);
        $payload = Cache::get($challengeKey);
        if (!is_array($payload) || empty($payload['user_id'])) {
            return response()->json([
                'success' => false,
                'code' => 'CHALLENGE_EXPIRED',
                'message' => 'Sesi verifikasi 2FA telah kedaluwarsa. Silakan login ulang.',
            ], 422);
        }

        $user = User::with('bankTujuan')->find($payload['user_id']);
        if (!$user || !$user->hasTwoFactorEnabled()) {
            Cache::forget($challengeKey);
            return response()->json([
                'success' => false,
                'code' => 'INVALID_USER',
                'message' => 'Akun tidak valid untuk verifikasi 2FA.',
            ], 422);
        }

        $code = trim($validated['code']);
        $replayKey = 'cashbank_2fa_used:' . $user->id . ':' . hash('sha256', $code);
        if (Cache::has($replayKey)) {
            return response()->json([
                'success' => false,
                'code' => 'REPLAY_CODE',
                'message' => 'Kode 2FA ini baru saja digunakan. Tunggu kode berikutnya.',
            ], 422);
        }

        if (!TotpService::verifyCode((string) $user->two_factor_secret, $code)) {
            return response()->json([
                'success' => false,
                'code' => 'INVALID_2FA_CODE',
                'message' => 'Kode 2FA salah atau telah kedaluwarsa.',
            ], 422);
        }

        Cache::put($replayKey, true, now()->addSeconds(90));
        Cache::forget($challengeKey);

        return $this->issueTokenResponse(
            $request,
            $user,
            (string) ($payload['device_name'] ?? 'CashBank Desktop Windows')
        );
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->loadMissing('bankTujuan');

        return response()->json([
            'success' => true,
            'user' => $this->serializeUser($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->attributes->get('cashbank_api_token');
        if ($token instanceof CashbankApiToken) {
            $token->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Berhasil keluar dari Cash Bank Desktop.',
        ]);
    }

    private function issueTokenResponse(Request $request, User $user, string $deviceName): JsonResponse
    {
        $issued = CashbankApiToken::issue(
            $user,
            $deviceName,
            ['desktop:cashbank:' . strtolower((string) $user->role)],
            $request->ip(),
            (string) $request->userAgent()
        );

        try {
            UserLoginLog::create([
                'user_id' => $user->id,
                'username' => $user->username,
                'role' => $user->role,
                'ip_address' => $request->ip(),
                'user_agent' => substr('CashBankDesktop/1.0 ' . (string) $request->userAgent(), 0, 500),
                'login_at' => now(),
                'login_date' => now()->toDateString(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('[CashBankDesktop] Gagal mencatat login log: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'requires_2fa' => false,
            'token' => $issued['plain_text_token'],
            'expires_at' => $issued['token']->expires_at?->toIso8601String(),
            'user' => $this->serializeUser($user),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUser(User $user): array
    {
        $role = strtolower(trim((string) ($user->role ?? '')));
        $roleLabels = [
            'admin' => 'Administrator Cash Bank',
            'va' => 'Virtual Account Unit',
            'programmer' => 'Programmer',
            'vendor' => 'Vendor SAP',
        ];

        return [
            'id' => $user->id,
            'username' => $user->username,
            'name' => $user->bankTujuan?->nama_tujuan ?: ucfirst($user->username),
            'role' => $role,
            'role_label' => $roleLabels[$role] ?? strtoupper($role),
            'id_bank_tujuan' => $user->id_bank_tujuan,
            'bank_tujuan_nama' => $user->bankTujuan?->nama_tujuan,
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
        ];
    }

    private function challengeCacheKey(string $token): string
    {
        return 'cashbank_2fa_challenge:' . hash('sha256', $token);
    }
}
