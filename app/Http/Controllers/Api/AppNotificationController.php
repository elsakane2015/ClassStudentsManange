<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use Illuminate\Http\Request;

class AppNotificationController extends Controller
{
    public function index(Request $request)
    {
        $perPage = min(max((int) $request->integer('per_page', 20), 1), 100);
        $query = $request->user()
            ->appNotifications()
            ->orderByDesc('created_at');

        if ($request->boolean('unread_only')) {
            $query->whereNull('read_at');
        }

        $paginator = $query->paginate($perPage);
        $unreadCount = $request->user()
            ->appNotifications()
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'data' => $paginator->items(),
            'unread_count' => $unreadCount,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }

    public function unreadCount(Request $request)
    {
        $user = $request->user();
        $unreadCount = $user
            ->appNotifications()
            ->whereNull('read_at')
            ->count();

        $payload = [
            'unread_count' => $unreadCount,
        ];

        // 同步下发待审批请假计数，确保前端收到红点更新的同一帧即可更新看板待审批数字（零滞后）
        try {
            $pendingLeaves = AttendanceController::countPendingLeaveRequestsForUser($user);
            if ($pendingLeaves !== null) {
                $payload['pending_leave_requests'] = $pendingLeaves;
            }
        } catch (\Throwable $e) {
            // 降级不影响通知未读数返回
        }

        return response()->json($payload);
    }

    public function markRead(Request $request, AppNotification $appNotification)
    {
        if ($appNotification->user_id !== $request->user()->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if ($appNotification->read_at === null) {
            $appNotification->update(['read_at' => now()]);
        }

        return response()->json([
            'message' => 'Marked as read',
            'notification' => $appNotification->fresh(),
        ]);
    }

    public function markAllRead(Request $request)
    {
        $updated = $request->user()
            ->appNotifications()
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'message' => 'All notifications marked as read',
            'updated_count' => $updated,
        ]);
    }

    public function destroy(Request $request, AppNotification $appNotification)
    {
        if ($appNotification->user_id !== $request->user()->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $appNotification->delete();

        return response()->json(['message' => 'Notification deleted']);
    }
}
