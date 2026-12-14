<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PostResource;
use App\Models\Post;
use App\Services\Security\DeepLink\DeepLinkSecurityValidator;
use App\Services\Security\Moderation\ContentModerationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate; // Dùng cho Policy
use Illuminate\Validation\ValidationException;
use Mews\Purifier\Facades\Purifier; // Dùng để chống XSS
use Illuminate\Database\Eloquent\Builder; // Dùng để type-hint $query
use App\Models\User;
use App\Events\PendingPostQueued;
use App\Events\PendingPostResolved;
use App\Events\PostCreatedNotification;
use Illuminate\Support\Facades\Log;
use App\Jobs\StoreUserPostNotification;
use App\Models\Notification;
use App\Jobs\PostNotification;
class PostController extends Controller
{
    /**
     * Khởi tạo, đăng ký policy
     * (Chúng ta sẽ dùng middleware 'can' trong file routes
     * thay vì gọi $this->authorize() ở đây)
     */
    public function __construct()
    {
        // Áp dụng policy cho các hàm tương ứng
        // 'post' là tên param trong route
        $this->middleware('can:update,post')->only('update');
        $this->middleware('can:delete,post')->only('destroy');
    }


    /**
     * Lấy danh sách bài viết (có phân trang và sắp xếp).
     */
    public function index(Request $request)
    {
        $request->validate([
            'sort' => 'in:newest,hot', // Chỉ chấp nhận 2 giá trị
            'limit' => 'sometimes|integer|min:1|max:50' ,
            'category' => 'nullable|integer|exists:categories,id' ,// (MỚI) Lọc theo Category
            'q' => 'nullable|string|max:255', //  Tham số tìm kiếm
            'user_id' => 'nullable|integer|exists:users,id',
            'feed' => 'nullable|string|in:all,following'
        ]);

        $sortType = $request->query('sort', 'newest'); // Mặc định là 'newest'
        $limit = $request->query('limit', 10);
        $categoryId = $request->query('category'); // (MỚI)
        $searchTerm = $request->input('q');
        $userId = $request->query('user_id', null);
        $feedType = $request->query('feed', 'all');

        /** @var Builder $query */
        $query = Post::query();

        // (QUAN TRỌNG) Chỉ lấy các bài viết đã được 'published' (công khai)
        $query->where('status', 'published');

        // 1. Tải các quan hệ cần thiết
        $query->with(['user', 'category']);

        // 2. Tải các số đếm
        // Dùng 'allComments' để đếm TẤT CẢ bình luận
        $query->withCount('allComments as comments_count');
        $query->withSum('votes as vote_score', 'vote'); // Đã sửa (dùng 'votes')

        //Locj theo feed
        if($feedType=== 'following'){
            /** @var \App\Models\User|null $currentUser */
            $currentUser= Auth::guard('sanctum')->user();

            if(!$currentUser){
                return response()->json(['message'=>'Ban can dang nhap de xem ban tin theo doi'],401);
            }
            //Lay danh sach id nhung ng minh theo doi
            $followingIds = $currentUser->following()->pluck('users.id');

            $query->whereIn('user_id',$followingIds);
        }

        // 5. Lọc (Filter) (Search (Tìm kiếm), Category (Chuyên mục), VÀ User (Người dùng))
        if ($searchTerm) {
            $query->where(function ($subQuery) use ($searchTerm) {
                $likeTerm = '%' . $searchTerm . '%';
                $subQuery->where('title', 'LIKE', $likeTerm)
                         ->orWhere('content_html', 'LIKE', $likeTerm)
                         ->orWhereHas('user', function ($userQuery) use ($likeTerm) {
                             $userQuery->where('name', 'LIKE', $likeTerm);
                         });
            });
        }
        if ($categoryId) {
            $query->where('category_id', $categoryId);
        }
        if ($userId) { // <-- (MỚI)
            $query->where('user_id', $userId);
        }

        // 4. Sắp xếp
        if ($sortType === 'hot') {
            // Sắp xếp theo điểm vote (cao -> thấp)
            // Cân nhắc thêm 'created_at' để ưu tiên bài mới hơn
            $query->orderByDesc('vote_score');
            $query->orderByDesc('created_at'); // Nếu cùng điểm, bài mới hơn lên trước
        } else {
            // Sắp xếp theo mới nhất (mặc định)
            $query->orderByDesc('created_at');
        }

        // 8. (ĐÃ SỬA) Tải (load) vote (phiếu bầu) của user (người dùng) hiện tại
        // Thử (try) lấy user (người dùng) từ 'sanctum' guard (bộ bảo vệ 'sanctum') (nếu token (mã) được gửi)
        /** @var \App\Models\User|null $user */
        $user = Auth::guard('sanctum')->user();

        if ($user) {
            // Nếu tìm thấy user (người dùng) (đã đăng nhập), tải (load) vote (phiếu bầu) của họ
            $query->with(['votes' => function ($query) use ($user) {
                $query->where('user_id', $user->id);
            }]);
        }

        // 6. Phân trang
        /** @var \Illuminate\Pagination\LengthAwarePaginator $paginator */
        $paginator = $query->paginate($limit);
        $posts = $paginator->withQueryString();
        //$posts = $query->paginate($limit)->withQueryString();

        return PostResource::collection($posts);
    }

    /**
     * Tạo bài viết mới.
     */
    public function store(
        Request $request,
        DeepLinkSecurityValidator $deepLinkValidator,
        ContentModerationService $moderationService
    )
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content_html' => 'required|string',
            // --- CẬP NHẬT ---
            'category_id' => 'required|integer|exists:categories,id',
            'thumbnail_url' => 'nullable|url|max:500', // Phải là URL (từ Cloudinary)
        ]);

        /** @var \App\Models\User $user */
        $user = Auth::user();

        $thumbnailUrl = $validated['thumbnail_url'] ?? null;

        // [Kỹ thuật 1] Kiểm tra Deep Link & liên kết không an toàn bắt buộc phía Backend (HTTP 422 nếu vi phạm)
        $deepLinkValidator->assertValidPostLinks(
            $validated['title'],
            $validated['content_html'],
            $thumbnailUrl
        );

        // [Kỹ thuật 2] Kiểm duyệt tự động 4 tầng (XSS/Purifier -> Anti-Evasion -> Rule/PII -> AI Server-to-Server + Audit Log)
        $moderation = $moderationService->moderatePost(
            title: $validated['title'],
            rawContentHtml: $validated['content_html'],
            thumbnailUrl: $thumbnailUrl,
            userId: $user->id,
            action: 'CREATE',
            clientIp: $request->ip(),
        );

        if ($moderation->isRejected()) {
            throw ValidationException::withMessages([
                'moderation' => $moderation->rejectionMessages(),
            ]);
        }

        // Tạo bài viết với nội dung đã làm sạch và trạng thái kiểm duyệt ('published' hoặc 'pending_review')
        $post = $user->posts()->create([
            'title' => $validated['title'],
            'content_html' => $moderation->sanitizedHtml,
            'category_id' => $validated['category_id'],
            'thumbnail_url' => $thumbnailUrl,
            'status' => $moderation->postStatus(),
        ]);

        // Chỉ gửi thông báo công khai tới người theo dõi khi bài đã được xuất bản ('published')
        if ($moderation->isPublished()) {
            $post_notification = [
                'post_id' => $post->id,
                'title' => $post->title,
                'created_at' => now(),
                'sender' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'avatar' => $user->avatar,
                ]
            ];

            dispatch(new PostNotification((object)$post_notification,$user->followers()->pluck('users.id')->toArray()))->onQueue('notification');

            $notification=Notification::create([
                'sender_id' => $user->id,
                'type' => 'post',
                'post_id' => $post->id,
                'comment_id' => null,
                'created_at' => now(),
            ]);

            $followerIds = $user->followers()->pluck('users.id')->toArray();

            dispatch(new StoreUserPostNotification(
                $notification->id,
                $user->id,
                $post->id,
                null,
                'post',
                $followerIds
            ))->onQueue('notification');
        }

        // Tải lại các quan hệ cần thiết để trả về JSON chuẩn
        $post->load(['user', 'category']);
        $post->loadCount('allComments as comments_count');
        $post->loadSum('votes as vote_score', 'vote');
        $post->load('voters');

        if ($moderation->isPendingReview()) {
            try {
                event(new PendingPostQueued($post, 'CREATE', $moderation->reason));
            } catch (\Throwable $e) {
                Log::warning('Failed to broadcast PendingPostQueued on store', [
                    'post_id' => $post->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return (new PostResource($post))
                ->additional(['message' => $moderation->reason ?: 'Bài viết đã được tiếp nhận và đang chờ kiểm duyệt.'])
                ->response()
                ->setStatusCode(202); // 202 Accepted (Fail-safe pending_review)
        }

        return (new PostResource($post))
                ->response()
                ->setStatusCode(201); // 201 Created
    }

    /**
     * Hiển thị chi tiết một bài viết.
     */
    public function show(Request $request, Post $post)
    {
        /** @var \App\Models\User|null $user */
        $user= Auth::guard('sanctum')->user();

        //kiểm tra quyền xem
        $canView = false;
        if($post->status === 'published'){
            $canView = true;
        }elseif ($user && $user->can('view', $post)){
            $canView = true;
        }
        //nếu cả 2 đều k thỏa mản
        if(!$canView){
            return response()->json(['message'=>' Bai viet khong ton tai'], 404);
        }
        // Tải các quan hệ chính
        $post->load(['user', 'category']);

        // Tải các số đếm
        $post->loadCount('allComments as comments_count');
        $post->loadSum('votes as vote_score', 'vote');

        /** @var \App\Models\User|null $user */
        $user = Auth::guard('sanctum')->user();
        // Tải vote của user hiện tại (nếu đã đăng nhập)
        if ($user) {
            $post->load(['votes' => function ($query) use ($user) {
                $query->where('user_id', $user->id);
            }]);
            // (LOGIC (LOGIC) MỚI) 6. Tính toán (Calculate) `is_following_author` (trạng thái theo dõi tác giả)
            $isFollowing = $user->following()->where('followed_id', $post->user_id)->exists();
            $post->is_following_author = $isFollowing; // Thêm (Add) thuộc tính "ảo" (virtual)
        } else {
            // Nếu là khách (guest), mặc định (default) là false (sai)
            $post->is_following_author = false;
        }

        return new PostResource($post);
    }

    /**
     * Cập nhật bài viết.
     */
    public function update(
        Request $request,
        Post $post,
        DeepLinkSecurityValidator $deepLinkValidator,
        ContentModerationService $moderationService
    )
    {
        // Policy đã được check bởi middleware

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content_html' => 'required|string',
            // --- CẬP NHẬT ---
            'category_id' => 'required|integer|exists:categories,id',
            'thumbnail_url' => 'nullable|url|max:500',
        ]);

        $thumbnailUrl = $validated['thumbnail_url'] ?? $post->thumbnail_url;

        // [Kỹ thuật 1] Tái kiểm tra Deep Link khi chỉnh sửa bài (chống đăng sạch rồi sửa chèn link độc)
        $deepLinkValidator->assertValidPostLinks(
            $validated['title'],
            $validated['content_html'],
            $thumbnailUrl
        );

        // [Kỹ thuật 2] Tái kiểm duyệt nội dung 4 tầng khi chỉnh sửa bài
        $moderation = $moderationService->moderatePost(
            title: $validated['title'],
            rawContentHtml: $validated['content_html'],
            thumbnailUrl: $thumbnailUrl,
            userId: Auth::id(),
            action: 'UPDATE',
            clientIp: $request->ip(),
            postId: $post->id,
        );

        if ($moderation->isRejected()) {
            throw ValidationException::withMessages([
                'moderation' => $moderation->rejectionMessages(),
            ]);
        }

        $wasPending = $post->status === 'pending_review';

        $post->update([
            'title' => $validated['title'],
            'content_html' => $moderation->sanitizedHtml,
            'category_id' => $validated['category_id'],
            'thumbnail_url' => $thumbnailUrl,
            'status' => $moderation->postStatus(),
        ]);

        // Tải lại các quan hệ để trả về JSON mới nhất
        $post->load(['user', 'category']);
        $post->loadCount('allComments as comments_count');
        $post->loadSum('votes as vote_score', 'vote');
        if (Auth::check()) {
            $post->load(['voters' => fn($q) => $q->where('user_id', Auth::id())]);
        }

        if ($moderation->isPendingReview()) {
            try {
                event(new PendingPostQueued($post, 'UPDATE', $moderation->reason));
            } catch (\Throwable $e) {
                Log::warning('Failed to broadcast PendingPostQueued on update', [
                    'post_id' => $post->id,
                    'error' => $e->getMessage(),
                ]);
            }

            return (new PostResource($post))
                ->additional(['message' => $moderation->reason ?: 'Bản cập nhật đang chờ kiểm duyệt trước khi hiển thị công khai.'])
                ->response()
                ->setStatusCode(202);
        }

        if ($wasPending && $moderation->isPublished()) {
            try {
                event(new PendingPostResolved($post->id, $post->title, 'published_on_edit', 'published', Auth::user()));
            } catch (\Throwable $e) {
                Log::warning('Failed to broadcast PendingPostResolved on update', [
                    'post_id' => $post->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return new PostResource($post);
    }

    /**
     * Xóa bài viết.
     */
    public function destroy(Post $post)
    {
        // 1. Kiểm tra quyền (Policy sẽ cho phép Tác giả HOẶC Mod)
        $this->authorize('delete', $post);

        /** @var \App\Models\User $user */
        $user = Auth::user();

        $newStatus = '';
        $message = '';

        // 2. Quyết định trạng thái (status) mới
        if ($user->role === 'moderator' || $user->role === 'admin' || $user->role === 'superadmin') {
            // Đây là hành động "Gỡ bài" (Kiểm duyệt)
            // Bài viết này sẽ được giữ lại làm "bằng chứng"
            $newStatus = 'removed_by_mod';
            $message = 'Bài viết đã được gỡ bỏ bởi Ban Quản Trị.';
        } else {
            // Đây là hành động "Xóa bài" (Tác giả)
            // Chúng ta cũng có thể dùng 'deleted_by_author'
            // 'removed' là đủ hiểu, miễn là chúng ta phân biệt được
            $newStatus = 'removed_by_author';
            $message = 'Bài viết đã được xóa bởi tác giả.';
        }

        $wasPending = $post->status === 'pending_review';

        // 3. Cập nhật status
        $post->update([
            'status' => $newStatus
        ]);

        if ($wasPending) {
            try {
                $action = $newStatus === 'removed_by_mod' ? 'rejected' : 'deleted_by_author';
                event(new PendingPostResolved($post->id, $post->title, $action, $newStatus, $user));
            } catch (\Throwable $e) {
                Log::warning('Failed to broadcast PendingPostResolved on destroy', [
                    'post_id' => $post->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json(['message' => $message], 200);
    }
}
