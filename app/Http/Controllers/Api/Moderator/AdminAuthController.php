<?php

namespace App\Http\Controllers\Api\Moderator;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Services\Security\TokenService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;


class AdminAuthController extends Controller
{
    /**
     * Đăng nhập dành riêng cho Admin/Mod
     */
    public function store(LoginRequest $request, TokenService $tokenService): \Illuminate\Http\JsonResponse
    {
        $request->authenticate();

        $user = $request->user();

        // Nếu không phải Mod/Admin/Superadmin -> từ chối
        if (!in_array($user->role, ['admin', 'superadmin', 'moderator'])) {
            throw ValidationException::withMessages([
                'email' => 'Tài khoản này không có quyền truy cập quản trị.',
            ]);
        }

        $pair = $tokenService->issueTokenPair(
            $user,
            $request->header('X-Device-Id'),
            $request->header('X-Device-Name'),
            $request->ip(),
            'admin-token'
        );

        // Lấy data từ UserResource như bình thường
        $userData = (new UserResource($user))->toArray($request);

        // CHỈ THÊM role KHI ĐĂNG NHẬP QUA CỔNG ADMIN
        // (ở đây chắc chắn user là admin/superadmin/mod rồi)
        $userData['role'] = $user->role;

        return response()->json([
            'user'  => $userData,
            'token' => $pair['access_token'],
            'access_token' => $pair['access_token'],
            'refresh_token' => $pair['refresh_token'],
            'token_type' => $pair['token_type'],
            'expires_in' => $pair['expires_in'],
        ]);
    }
}
