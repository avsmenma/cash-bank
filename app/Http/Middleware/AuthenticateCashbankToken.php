<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\CashbankApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stateless Bearer token authentication with strict role gate for Cash Bank Desktop API v1.
 * Usage: middleware('cashbank.token') or middleware('cashbank.token:admin') or middleware('cashbank.token:admin,programmer')
 */
class AuthenticateCashbankToken
{
    public function handle(Request $request, Closure $next, string ...$allowedRoles): Response
    {
        $bearer = $request->bearerToken();
        if (!$bearer) {
            return response()->json([
                'success' => false,
                'code' => 'UNAUTHENTICATED',
                'message' => 'Token autentikasi tidak ditemukan. Silakan login kembali.',
            ], 401);
        }

        $apiToken = CashbankApiToken::findValidToken($bearer);
        if (!$apiToken || !$apiToken->user) {
            return response()->json([
                'success' => false,
                'code' => 'INVALID_TOKEN',
                'message' => 'Sesi telah berakhir atau token tidak valid. Silakan login kembali.',
            ], 401);
        }

        $user = $apiToken->user;
        $userRole = strtolower(trim((string) ($user->role ?? '')));

        if (!empty($allowedRoles)) {
            $normalizedAllowed = array_map(
                static fn (string $r): string => strtolower(trim($r)),
                $allowedRoles
            );
            if (!in_array($userRole, $normalizedAllowed, true)) {
                return response()->json([
                    'success' => false,
                    'code' => 'FORBIDDEN_ROLE',
                    'message' => 'Role akun Anda (' . ($user->role ?? 'unknown') . ') tidak memiliki izin mengakses fitur ini.',
                ], 403);
            }
        }

        $apiToken->touchLastUsed();

        Auth::setUser($user);
        $request->setUserResolver(static fn () => $user);
        $request->attributes->set('cashbank_api_token', $apiToken);

        return $next($request);
    }
}
