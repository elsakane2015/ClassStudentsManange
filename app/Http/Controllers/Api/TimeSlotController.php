<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveType;
use App\Models\TimeSlot;
use Illuminate\Http\Request;

class TimeSlotController extends Controller
{
    /**
     * List all time slots
     */
    public function index(Request $request)
    {
        $schoolId = 1; // Default school
        
        $query = TimeSlot::where('school_id', $schoolId)
            ->orderBy('sort_order')
            ->orderBy('time_start');
        
        if (!$request->user() || !in_array($request->user()->role, ['admin', 'system_admin', 'school_admin'])) {
            $query->where('is_active', true);
        }
        
        return response()->json($query->get());
    }

    /**
     * Create a new time slot
     */
    public function store(Request $request)
    {
        $user = $request->user();
        if (!in_array($user->role, ['admin', 'system_admin', 'school_admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:50',
            'time_start' => 'required|date_format:H:i',
            'time_end' => 'required|date_format:H:i',
            'period_ids' => 'nullable|array',
            'period_ids.*' => 'integer',
            'sort_order' => 'nullable|integer',
            'is_active' => 'boolean',
        ]);

        $schoolId = 1;
        $validated['school_id'] = $schoolId;

        $slot = TimeSlot::create($validated);
        return response()->json($slot, 201);
    }

    /**
     * Update a time slot
     */
    public function update(Request $request, TimeSlot $timeSlot)
    {
        $user = $request->user();
        if (!in_array($user->role, ['admin', 'system_admin', 'school_admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:50',
            'time_start' => 'sometimes|date_format:H:i',
            'time_end' => 'sometimes|date_format:H:i',
            'period_ids' => 'nullable|array',
            'period_ids.*' => 'integer',
            'sort_order' => 'nullable|integer',
            'is_active' => 'boolean',
        ]);

        $timeSlot->update($validated);
        return response()->json($timeSlot);
    }

    /**
     * Delete a time slot
     */
    public function destroy(Request $request, TimeSlot $timeSlot)
    {
        $user = $request->user();
        if (!in_array($user->role, ['admin', 'system_admin', 'school_admin'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $deletedId = (int) $timeSlot->id;
        $schoolId = $timeSlot->school_id;
        $timeSlot->delete();

        // 同步清理本校请假类型 input_config.options 中指向已删除时段的失效选项，防止客户端展示僵尸选项
        $leaveTypes = LeaveType::where('school_id', $schoolId)
            ->where('input_type', 'duration_select')
            ->get();
        foreach ($leaveTypes as $lt) {
            $cfg = is_string($lt->input_config) ? json_decode($lt->input_config, true) : $lt->input_config;
            if (!is_array($cfg) || empty($cfg['options']) || !is_array($cfg['options'])) {
                continue;
            }
            $filtered = array_values(array_filter($cfg['options'], function ($opt) use ($deletedId) {
                if (!is_array($opt)) {
                    return true;
                }
                if (isset($opt['time_slot_id']) && (int) $opt['time_slot_id'] === $deletedId) {
                    return false;
                }
                if ((string) ($opt['key'] ?? '') === "time_slot_{$deletedId}") {
                    return false;
                }
                return true;
            }));
            if (count($filtered) !== count($cfg['options'])) {
                $cfg['options'] = $filtered;
                $lt->update(['input_config' => $cfg]);
            }
        }

        return response()->json(['message' => 'Deleted']);
    }
}
