<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommentResource;
use App\Http\Resources\PostResource;
use App\Http\Resources\ReportUserResource;
use App\Http\Resources\UserResource;
use App\Models\BannedDevice;
use App\Models\Comment;
use App\Models\Post;
use App\Models\Report_user;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Security\DeviceBanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class UserManagementController extends Controller
{
    /**
     * (MỚI) Lấy danh sách (list) các user (người dùng) đang bị ban (khóa).
     */
    public function getBannedList(Request $request)
    {
        $validated = $request->validate([
            'limit' => 'sometimes|integer|min:1',
            'user' => 'sometimes|string'
        ]);
        $limit = $validated['limit']?? 20;
        $searchUser = $validated['user']??null;

        // 1. Lấy (Fetch) các user (người dùng) có 'banned_until' (ban đến khi) không rỗng (null)
        //    VÀ ngày đó ở trong tương lai
        $bannedUsers = User::whereNotNull('banned_until')
                            ->where('banned_until', '>', now())
                            ->where('name','LIKE','%'.$searchUser.'%')
                            ->orderBy('banned_until', 'asc') // Ưu tiên (priority) người sắp hết ban (khóa)
                            ->paginate($limit);

        // 2. Trả về (Return) bằng UserResource (Định dạng Người dùng) (để bao gồm cả 'banned_until' (ban đến khi))
        return UserResource::collection($bannedUsers);
    }
    /**
     * (MỚI) Lấy lịch sử kiểm duyệt (danh sách sai phạm) của một người dùng.
     * Chỉ Admin mới có thể truy cập.
     */
    public function getModerationHistory(User $user)
    {
        // 1. Lấy BẰNG CHỨNG từ các bài viết (posts) đã bị Mod gỡ
        // Chúng ta KHÔNG cần 'withoutGlobalScope' vì 'PostController' (cũ) đã không dùng Global Scope
        $removedPosts = Post::where('user_id', $user->id)
                            ->where('status', 'removed_by_mod')
                            ->orderBy('updated_at', 'desc') // Sắp xếp theo ngày gỡ
                            ->get();

        // 2. Lấy BẰNG CHỨNG từ các bình luận (comments) đã bị Mod gỡ
        $removedComments = Comment::where('user_id', $user->id)
                                  ->where('status', 'removed_by_mod')
                                  ->orderBy('updated_at', 'desc')
                                  ->get();

        // 3. Lấy các BÁO CÁO (reports) đang hoạt động nhắm vào chính User này
        // (Ví dụ: Báo cáo về Avatar hoặc Tên)
        $activeUserReports = Report_user::where('reported_user_id', $user->id)
                                       ->with('reporter:id,name') // Tải (load) người báo cáo
                                       ->get();

        // 4. Trả về JSON
        return response()->json([
            'user_info' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'banned_until' => $user->banned_until,
            ],
            'violations' => [
                'removed_posts' => PostResource::collection($removedPosts),
                'removed_comments' => CommentResource::collection($removedComments),
                'active_user_reports' => ReportUserResource::collection($activeUserReports),
            ]
        ]);
    }
    /**
     * Ban (khóa) một người dùng theo thời gian.
     */
    public function ban(Request $request, User $user, DeviceBanService $deviceBanService)
    {
        $validated = $request->validate([
            // 'duration_days' là tùy chọn, nếu không có sẽ ban vĩnh viễn (9999 năm)
            'duration_days' => 'nullable|integer|min:1|max:3650',
            'ban_devices' => 'sometimes|boolean',
            'reason' => 'nullable|string|max:500',
        ]);

        if ($user->role === 'superadmin') {
             return response()->json(['message' => 'Không thể ban Super Admin.'], 403);
        }

        $duration = $validated['duration_days'] ?? 3650; // 9999 năm = vĩnh viễn
        $bannedUntil = Carbon::now()->addDays($duration);

        // 1. Cập nhật CSDL
        $user->update([
            'banned_until' => $bannedUntil
        ]);

        // 2. "Đá" (kick) user ra khỏi hệ thống bằng cách xóa token & thu hồi refresh token
        $user->tokens()->delete();
        $user->refreshTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $bannedDevicesCount = 0;
        if ($request->boolean('ban_devices', false)) {
            $deviceIds = UserDevice::where('user_id', $user->id)->pluck('device_id');
            $durationHours = isset($validated['duration_days']) ? $validated['duration_days'] * 24 : null;
            $reason = $validated['reason'] ?? 'Tài khoản bị khóa kèm thiết bị do vi phạm quy định.';
            foreach ($deviceIds as $deviceId) {
                $deviceBanService->banDevice($deviceId, $reason, 'admin_manual', $request->user()?->id, $durationHours);
                $bannedDevicesCount++;
            }
        }

        return response()->json([
            'message' => 'Người dùng đã bị ban.',
            'banned_until' => $bannedUntil->toDateTimeString(),
            'banned_devices_count' => $bannedDevicesCount,
        ]);
    }

    /**
     * Lấy danh sách thiết bị đang bị khóa.
     */
    public function getBannedDevices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);
        $limit = $validated['limit'] ?? 20;

        $devices = BannedDevice::orderByDesc('created_at')->paginate($limit);

        return response()->json($devices);
    }

    /**
     * Khóa một thiết bị theo device_id.
     */
    public function banDevice(Request $request, DeviceBanService $deviceBanService): JsonResponse
    {
        $validated = $request->validate([
            'device_id' => 'required|string|max:128',
            'reason' => 'nullable|string|max:500',
            'duration_hours' => 'nullable|integer|min:1|max:87600',
        ]);

        $ban = $deviceBanService->banDevice(
            $validated['device_id'],
            $validated['reason'] ?? 'Thiết bị bị khóa bởi quản trị viên.',
            'admin_manual',
            $request->user()?->id,
            $validated['duration_hours'] ?? null
        );

        return response()->json([
            'message' => 'Thiết bị đã bị khóa.',
            'device' => $ban,
        ]);
    }

    /**
     * Gỡ khóa cho một thiết bị.
     */
    public function unbanDevice(Request $request, DeviceBanService $deviceBanService): JsonResponse
    {
        $validated = $request->validate([
            'device_id' => 'required|string|max:128',
        ]);

        $removed = $deviceBanService->unbanDevice($validated['device_id']);

        return response()->json([
            'message' => $removed ? 'Thiết bị đã được gỡ khóa.' : 'Thiết bị không nằm trong danh sách khóa.',
            'unbanned' => $removed,
        ]);
    }

    /**
     * Gỡ ban (mở khóa) cho một người dùng.
     */
    public function unban(User $user)
    {
        $user->update([
            'banned_until' => null
        ]);

        return response()->json([
            'message' => 'Người dùng đã được gỡ ban.'
        ]);
    }
}
