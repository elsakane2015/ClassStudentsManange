<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendParentNotification;
use App\Models\AttendanceRecord;
use App\Models\BoardingSuspension;
use App\Models\EveningStudyStatus;
use App\Services\AttendancePeriodService;
use App\Services\LeaveConflictService;
use App\Services\RollCallAttendanceSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Illuminate\Validation\Rule;

/**
 * UNIFIED DATA SOURCE: All leave/attendance data is stored in attendance_records table.
 * LeaveRequest table is DEPRECATED and no longer used.
 * 
 * Key fields in attendance_records:
 * - is_self_applied: true = student applied, false = teacher marked
 * - approval_status: pending/approved/rejected (for self-applied)
 * - source_type: 'self_applied' for student requests
 * - leave_type_id: the type of leave
 * - details: JSON with option (am/pm/etc)
 * - reason: the reason for leave
 */
class LeaveRequestController extends Controller
{
    protected $conflictService;
    protected AttendancePeriodService $periodService;
    protected RollCallAttendanceSyncService $rollCallAttendanceSync;

    public function __construct(
        LeaveConflictService $conflictService,
        AttendancePeriodService $periodService,
        RollCallAttendanceSyncService $rollCallAttendanceSync
    )
    {
        $this->conflictService = $conflictService;
        $this->periodService = $periodService;
        $this->rollCallAttendanceSync = $rollCallAttendanceSync;
    }

    /**
     * List leave records (self-applied attendance records with pending status)
     */
    public function index(Request $request)
    {
        $user = $request->user();
        
        // Query attendance_records for self-applied leaves
        $query = AttendanceRecord::withoutGlobalScope('day_attendance')
            ->with(['student.user', 'class', 'leaveType', 'approver', 'requestedEveningStatus', 'eveningStudyStatus'])
            ->where('is_self_applied', true);

        if ($user->role === 'student') {
            // Check if student is class admin
            if ($user->student && $user->student->is_class_admin) {
                // Class admin can see their class's requests
                $query->where('class_id', $user->student->class_id);
            } else {
                // Regular student only sees their own
                $query->where('student_id', $user->student->id);
            }
        } elseif ($user->role === 'parent') {
            $childIds = $user->children()->pluck('students.id');
            if ($childIds->isEmpty()) {
                return response()->json(['data' => [], 'total' => 0]);
            }
            $query->whereIn('student_id', $childIds);
        } elseif ($user->role === 'teacher') {
            // Show requests for classes the teacher manages
            $classIds = $user->teacherClasses->pluck('id');
            $query->whereIn('class_id', $classIds);
        } elseif (in_array($user->role, ['department_manager', 'manager'], true)) {
            $deptIds = $user->managedDepartments->pluck('id');
            $classIds = \App\Models\SchoolClass::whereIn('department_id', $deptIds)->pluck('id');
            $query->whereIn('class_id', $classIds);
        } elseif (! in_array($user->role, ['system_admin', 'school_admin', 'admin'], true)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('approval_status', $request->status);
        }
        if ($request->filled('scene')) {
            $query->where('scene', $request->scene);
        }
        if ($request->filled('class_id')) {
            $query->where('class_id', (int) $request->class_id);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $keyword = trim((string) $request->input('search'));
            if ($keyword !== '') {
                $like = '%' . $keyword . '%';
                $query->where(function ($sub) use ($like) {
                    $sub->whereHas('student.user', function ($uq) use ($like) {
                        $uq->where('name', 'like', $like);
                    })->orWhereHas('student', function ($sq) use ($like) {
                        $sq->where('student_no', 'like', $like);
                    })->orWhereHas('class', function ($cq) use ($like) {
                        $cq->where('name', 'like', $like);
                    });
                });
            }
        }

        // 只获取有 leave_batch_id 的记录（新版请假申请）和无 batch_id 的旧记录
        $records = $query->orderBy('created_at', 'desc')->get();

        // 加载节次配置，用于将 period_id 解析为可读名称
        $attendancePeriodsJson = \App\Models\SystemSetting::where('key', 'attendance_periods')->value('value');
        $periodMap = collect($attendancePeriodsJson ? json_decode($attendancePeriodsJson, true) : [])->keyBy('id');

        // 按 leave_batch_id 分组（同一次申请的所有记录归为一组）
        // 如果没有 batch_id（旧数据），则按 student_id + date + leave_type_id + approval_status 分组
        $groupedRequests = $records->groupBy(function($record) {
            if ($record->leave_batch_id) {
                return 'batch_' . $record->leave_batch_id . '_' . ($record->approval_status ?? 'approved');
            }
            // 兼容旧数据：按单日分组
            return $record->student_id . '_' . $record->date->format('Y-m-d') . '_' . $record->leave_type_id . '_' . $record->approval_status;
        })->map(function($group) use ($periodMap) {
            $first = $group->first();
            $primaryRecord = $group->firstWhere('scene', 'regular') ?? $first;
            $scenes = $group->pluck('scene')->filter()->unique()->values();
            $eveningRecord = $group->firstWhere('scene', 'evening_study');
            $selectedPeriodIds = $group->pluck('period_id')
                ->filter(fn ($periodId) => $periodId !== null)
                ->map(fn ($periodId) => (int) $periodId)
                ->unique()
                ->sort()
                ->values();
            $selectedPeriodNames = $selectedPeriodIds
                ->map(fn ($periodId) => $periodMap->has($periodId) ? $periodMap->get($periodId)['name'] : null)
                ->filter()
                ->values()
                ->all();
            $batchDisplayLabel = !empty($selectedPeriodNames)
                ? $this->generatePeriodDisplayLabel($selectedPeriodNames)
                : null;
            $regularPeriodIds = $group->where('scene', '!=', 'evening_study')
                ->pluck('period_id')
                ->filter(fn ($periodId) => $periodId !== null)
                ->map(fn ($periodId) => (int) $periodId)
                ->unique()
                ->sort()
                ->values();
            $regularPeriodNames = $regularPeriodIds
                ->map(fn ($periodId) => $periodMap->has($periodId) ? $periodMap->get($periodId)['name'] : null)
                ->filter()
                ->values()
                ->all();
            $regularPeriodLabel = !empty($regularPeriodNames)
                ? $this->generatePeriodDisplayLabel($regularPeriodNames)
                : null;
            $displayEveningStatus = $eveningRecord?->is_self_applied
                ? ($eveningRecord?->requestedEveningStatus ?? $eveningRecord?->eveningStudyStatus)
                : ($eveningRecord?->eveningStudyStatus ?? $eveningRecord?->requestedEveningStatus);
            $displayEveningStatusName = $displayEveningStatus?->name
                ?? $eveningRecord?->requested_status_name_snapshot
                ?? $eveningRecord?->status_name_snapshot;
            $eveningPeriodName = $eveningRecord?->period_name_snapshot
                ?? ($eveningRecord?->period_id && $periodMap->has($eveningRecord->period_id)
                    ? $periodMap->get($eveningRecord->period_id)['name']
                    : null)
                ?? '夜自习';
            $eveningStudyLabel = $eveningRecord
                ? $eveningPeriodName . ($displayEveningStatusName ? '·' . $displayEveningStatusName : '')
                : null;
            $dates = $group->pluck('date')->sort();
            $startDate = $dates->first();
            $endDate = $dates->last();
            $totalDays = $startDate->diffInDays($endDate) + 1;
            
            // 生成日期范围显示文本
            $dateRangeText = $startDate->format('Y年m月d日');
            if ($startDate->format('Y-m-d') !== $endDate->format('Y-m-d')) {
                // 如果同年同月，只显示结束日期的日
                if ($startDate->format('Y-m') === $endDate->format('Y-m')) {
                    $dateRangeText .= '-' . $endDate->format('d日');
                } else {
                    $dateRangeText .= '-' . $endDate->format('m月d日');
                }
            }
            
            return [
                'id' => $primaryRecord->id,
                'leave_batch_id' => $primaryRecord->leave_batch_id,
                'student_id' => $primaryRecord->student_id,
                'student' => $primaryRecord->student,
                'class' => $primaryRecord->class,
                'class_id' => $primaryRecord->class_id,
                'type' => $primaryRecord->leaveType?->slug ?? 'leave',
                'leave_type' => $primaryRecord->leaveType,
                'start_date' => $startDate->format('Y-m-d'),
                'end_date' => $endDate->format('Y-m-d'),
                'date_range_text' => $dateRangeText,
                'total_days' => $totalDays,
                'half_day' => $primaryRecord->details['option'] ?? null,
                'half_day_label' => $regularPeriodLabel ?: ($batchDisplayLabel ?: $this->getOptionLabel($primaryRecord)),
                'details' => $primaryRecord->details,
                'reason' => self::resolveLeaveGroupReason($group),
                'note' => $primaryRecord->note,
                'scene' => $scenes->count() > 1 ? 'mixed' : ($scenes->first() ?? 'regular'),
                'has_evening_study' => $eveningRecord !== null,
                'period_ids' => $selectedPeriodIds->all(),
                'period_label' => $batchDisplayLabel,
                'regular_period_ids' => $regularPeriodIds->all(),
                'regular_period_label' => $regularPeriodLabel,
                'regular_period_count' => $regularPeriodIds->count(),
                'evening_study_label' => $eveningStudyLabel,
                'destination' => $eveningRecord?->destination,
                'requested_evening_status' => $eveningRecord?->requestedEveningStatus,
                'requested_status_name_snapshot' => $eveningRecord?->requested_status_name_snapshot,
                'evening_study_status' => $eveningRecord?->eveningStudyStatus,
                'status_name_snapshot' => $eveningRecord?->status_name_snapshot,
                'display_evening_status' => $displayEveningStatus,
                'display_evening_status_name' => $displayEveningStatusName,
                'images' => $primaryRecord->images,
                'status' => $primaryRecord->approval_status ?? 'approved',
                'approval_status' => $primaryRecord->approval_status,
                'approved_at' => $primaryRecord->approved_at,
                'approver_name' => $primaryRecord->approver?->name,
                'created_at' => $primaryRecord->created_at,
                'record_ids' => $group->pluck('id')->toArray(),
                'records' => $group->map(function($r) use ($periodMap) {
                    // 优先用 period_id 查节次名，避免同一时段所有 record 显示相同标签（如"下午"×4）
                    if ($r->period_id !== null && $periodMap->has($r->period_id)) {
                        $label = $periodMap->get($r->period_id)['name'];
                    } else {
                        $details = is_array($r->details) ? $r->details : (json_decode($r->details ?? '{}', true) ?? []);
                        $label = $r->display_label ?? $details['display_label'] ?? null;
                    }
                    return [
                        'id'        => $r->id,
                        'date'      => $r->date->format('Y-m-d'),
                        'period_id' => $r->period_id,
                        'label'     => $label,
                        'scene'     => $r->scene,
                        'approval_status' => $r->approval_status,
                        'destination' => $r->destination,
                        'requested_evening_status' => $r->requestedEveningStatus,
                        'evening_study_status' => $r->eveningStudyStatus,
                    ];
                })->sortBy(['date', 'period_id'])->values(),
            ];
        })->values();

        if ($request->filled('per_page') || $request->filled('page')) {
            $page = max(1, (int) $request->input('page', 1));
            $perPage = max(1, min(100, (int) $request->input('per_page', 20)));

            return response()->json(self::paginateGroupedRequests($groupedRequests, $page, $perPage));
        }

        return response()->json([
            'data' => $groupedRequests,
            'total' => $groupedRequests->count(),
        ]);
    }

    /**
     * Slice grouped leave requests into a standard pagination payload.
     */
    public static function paginateGroupedRequests(\Illuminate\Support\Collection $groupedRequests, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $total = $groupedRequests->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $items = $groupedRequests->forPage($page, $perPage)->values();

        return [
            'data' => $items,
            'total' => $total,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => $page < $lastPage,
            ],
        ];
    }

    /**
     * Create a new leave request (creates attendance_records with pending status)
     */
    public function store(Request $request)
    {
        $user = $request->user();
        
        // Ensure user is student
        if (!$user->student) {
             return response()->json(['error' => 'User is not a student'], 403);
        }
        
        $request->validate([
            'type' => [
                'required',
                Rule::exists('leave_types', 'slug')->where(function ($query) use ($user) {
                     $query->where('school_id', $user->student->school_id);
                }),
            ],
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'half_day' => 'nullable|in:am,pm',
            'time_slot_id' => 'nullable|exists:time_slots,id',
            'sessions' => 'nullable|array',
            'reason' => 'nullable|string',
            'images' => 'nullable|array',
            'images.*' => 'string',
            'evening_study_status_id' => 'nullable|exists:evening_study_statuses,id',
            'destination' => 'nullable|string|max:500',
        ]);
        
        $student = $user->student;
        $images = $request->images ?? [];
        
        // Debug: Log received parameters
        \Log::info('LeaveRequest store received parameters', [
            'time_slot_id' => $request->time_slot_id,
            'sessions' => $request->sessions,
            'details' => $request->details,
        ]);
        
        // Get leave type
        $leaveType = \App\Models\LeaveType::where('slug', $request->type)
            ->where('school_id', $student->school_id)
            ->first();

        if (!$leaveType) {
            return response()->json(['error' => 'Leave type not found'], 422);
        }

        $replaceRecordIds = collect($request->attributes->get('replace_record_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();
        $limitError = $this->checkLeaveTypeRequestLimit(
            $student->id,
            $leaveType,
            $request->start_date,
            $request->end_date,
            $replaceRecordIds->all()
        );
        if ($limitError) {
            return response()->json(['error' => $limitError], 422);
        }

        // Build details
        $details = [];
        $requestDetails = $request->details;
        if (is_string($requestDetails)) {
            $requestDetails = json_decode($requestDetails, true);
        }
        
        if (!empty($requestDetails['option'])) {
            $details['option'] = $requestDetails['option'];
        }
        if ($request->half_day) {
            $details['option'] = $request->half_day;
        }
        if (!empty($requestDetails)) {
            foreach ($requestDetails as $key => $value) {
                if (!isset($details[$key])) {
                    $details[$key] = $value;
                }
            }
        }

        // 统一归一化学生填写的请假原因：兼容 text 输入型假类（如「特殊」把说明填在 details.text）与通用 reason 字段
        $trimmedReason = is_string($request->reason) ? trim($request->reason) : '';
        $trimmedDetailText = isset($details['text']) && is_string($details['text']) ? trim($details['text']) : '';
        $resolvedReason = $trimmedReason !== '' ? $trimmedReason : ($trimmedDetailText !== '' ? $trimmedDetailText : null);
        if (($leaveType->input_type ?? null) === 'text' && $trimmedDetailText === '' && $trimmedReason !== '') {
            $details['text'] = $trimmedReason;
        }
        
        // 处理时段：优先使用用户自定义选择的节次，否则使用时段的默认节次
        $periodIds = collect($request->sessions ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        $timeSlotId = $request->time_slot_id;

        if (empty($timeSlotId) && !empty($details['option']) && preg_match('/^time_slot_(\d+)$/', $details['option'], $matches)) {
            $timeSlotId = (int) $matches[1];
        }

        $isCustomSelection = false; // 用户是否自定义选择了节次
        $effectiveSlotPeriodsResolver = function (\App\Models\TimeSlot $slot) use ($student): array {
            $ids = collect($slot->period_ids ?? [])
                ->map(fn ($id) => (int) $id)
                ->filter(function ($id) use ($student) {
                    $period = $this->periodService->find($id);
                    if (!$period || !$period['is_active']) {
                        return false;
                    }

                    return $period['audience_scope'] !== 'boarding' || $student->is_boarding;
                })
                ->unique()
                ->values()
                ->all();
            sort($ids);
            return $ids;
        };

        $matchedTimeSlot = null;
        if ($timeSlotId) {
            $timeSlot = \App\Models\TimeSlot::find($timeSlotId);
            if ($timeSlot) {
                $defaultPeriods = $effectiveSlotPeriodsResolver($timeSlot);
                if (!empty($periodIds)) {
                    $userPeriods = array_values(array_unique(array_map('intval', $periodIds)));
                    sort($userPeriods);
                    $periodIds = $userPeriods;

                    if ($userPeriods === $defaultPeriods) {
                        $matchedTimeSlot = $timeSlot;
                        $isCustomSelection = false;
                    } else {
                        // 用户修改了节次：优先检查是否恰好等于本校另一个活跃时段（如把默认「早操」改选为「上午」或「全天」）
                        $candidateSlots = \App\Models\TimeSlot::where('school_id', $student->school_id)
                            ->where('is_active', true)
                            ->orderBy('sort_order')
                            ->orderBy('id')
                            ->get();
                        foreach ($candidateSlots as $candSlot) {
                            if ($effectiveSlotPeriodsResolver($candSlot) === $userPeriods) {
                                $matchedTimeSlot = $candSlot;
                                break;
                            }
                        }
                        $isCustomSelection = ($matchedTimeSlot === null);
                    }

                    \Log::info('Leave request period check', [
                        'user_periods' => $userPeriods,
                        'default_periods' => $defaultPeriods,
                        'matched_slot_id' => $matchedTimeSlot?->id,
                        'is_custom' => $isCustomSelection,
                    ]);
                } else {
                    // 用户没有自定义选择，使用时段默认节次
                    $periodIds = $defaultPeriods;
                    $matchedTimeSlot = $timeSlot;
                    $isCustomSelection = false;
                }
            } elseif (empty($periodIds)) {
                // 兼容历史失效时段选项（例如 time_slot_6 已被删除但仍残留在 leave_types.input_config.options 中，如「早读」）：
                // 按选项 label 兜底匹配本校同名活跃时段或同名节次，避免静默落库为 period_id = NULL（全天请假）
                $optionKey = (string) ($details['option'] ?? "time_slot_{$timeSlotId}");
                $leaveTypeConfig = is_string($leaveType?->input_config)
                    ? (json_decode($leaveType->input_config, true) ?: [])
                    : (is_array($leaveType?->input_config) ? $leaveType->input_config : []);
                $attendancePeriodsJson = \App\Models\SystemSetting::where('key', 'attendance_periods')->value('value');
                $attendancePeriodsList = $attendancePeriodsJson ? (json_decode($attendancePeriodsJson, true) ?: []) : [];
                $activeSlotsArray = \App\Models\TimeSlot::where('school_id', $student->school_id)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($s) => [
                        'id' => (int) $s->id,
                        'name' => (string) $s->name,
                        'period_ids' => $effectiveSlotPeriodsResolver($s),
                    ])
                    ->all();

                $orphanResolved = self::resolveOrphanOptionPeriodIds(
                    $optionKey,
                    $leaveTypeConfig['options'] ?? [],
                    $attendancePeriodsList,
                    $activeSlotsArray,
                    (bool) $student->is_boarding
                );
                if (!empty($orphanResolved['period_ids'])) {
                    $periodIds = $orphanResolved['period_ids'];
                    if (!empty($orphanResolved['matched_slot'])) {
                        $matchedTimeSlot = \App\Models\TimeSlot::find($orphanResolved['matched_slot']['id']);
                        $isCustomSelection = ($matchedTimeSlot === null);
                    } else {
                        $isCustomSelection = true;
                    }
                    \Log::info('Resolved orphan time_slot option to periods', [
                        'option_key' => $optionKey,
                        'option_label' => $orphanResolved['option_label'] ?? null,
                        'period_ids' => $periodIds,
                        'matched_slot_id' => $matchedTimeSlot?->id,
                    ]);
                }
            }
        } elseif (!empty($periodIds) && empty($details['text'])) {
            $userPeriods = array_values(array_unique(array_map('intval', $periodIds)));
            sort($userPeriods);
            $periodIds = $userPeriods;

            // 客户端未传 time_slot_id 但传了 sessions：尝试匹配本校完全一致的活跃时段
            $candidateSlots = \App\Models\TimeSlot::where('school_id', $student->school_id)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
            foreach ($candidateSlots as $candSlot) {
                if ($effectiveSlotPeriodsResolver($candSlot) === $userPeriods) {
                    $matchedTimeSlot = $candSlot;
                    break;
                }
            }
            $isCustomSelection = ($matchedTimeSlot === null);
        } elseif (!empty($periodIds)) {
            $isCustomSelection = true;
        }

        if (!empty($periodIds)) {
            $attendancePeriodsJson = \App\Models\SystemSetting::where('key', 'attendance_periods')->value('value');
            $attendancePeriods = [];
            if ($attendancePeriodsJson) {
                try {
                    $attendancePeriods = json_decode($attendancePeriodsJson, true) ?: [];
                } catch (\Exception $e) {
                    $attendancePeriods = [];
                }
            }
            $periodMap = collect($attendancePeriods)->keyBy('id');

            // 保持配置中的自然节次顺序（如 早读、早操、第1-6节、晚操、夜自习）
            $orderedPeriodNames = [];
            $periodIdSet = array_flip($periodIds);
            foreach ($attendancePeriods as $pCfg) {
                $pid = isset($pCfg['id']) ? (int) $pCfg['id'] : null;
                if ($pid !== null && isset($periodIdSet[$pid]) && !empty($pCfg['name'])) {
                    $orderedPeriodNames[] = $pCfg['name'];
                }
            }
            if (empty($orderedPeriodNames)) {
                foreach ($periodIds as $pid) {
                    if (isset($periodMap[$pid]['name'])) {
                        $orderedPeriodNames[] = $periodMap[$pid]['name'];
                    }
                }
            }

            $periodDisplayLabel = !empty($orderedPeriodNames)
                ? $this->generatePeriodDisplayLabel($orderedPeriodNames)
                : '';

            $details = self::normalizePeriodSlotDetails(
                $details,
                $periodIds,
                $matchedTimeSlot ? ['id' => (int) $matchedTimeSlot->id, 'name' => (string) $matchedTimeSlot->name] : null,
                $orderedPeriodNames,
                $periodDisplayLabel
            );
        }

        $selectedPeriods = collect($periodIds)->map(fn ($id) => $this->periodService->find((int) $id));
        if ($selectedPeriods->contains(null)) {
            return response()->json(['error' => '包含无效节次，请刷新后重试'], 422);
        }
        if ($selectedPeriods->contains(fn ($period) => !$period['is_active'])) {
            return response()->json(['error' => '包含已停用节次，请刷新后重试'], 422);
        }
        if (!$student->is_boarding && $selectedPeriods->contains(fn ($period) => $period['audience_scope'] === 'boarding')) {
            return response()->json(['error' => '所选节次仅对住宿生开放'], 422);
        }

        $scenes = $selectedPeriods->pluck('scene')->unique()->values();
        $hasEveningStudy = $scenes->contains('evening_study');
        $hasRegularAttendance = $selectedPeriods->isEmpty() || $scenes->contains('regular');
        $eveningPeriodIds = $selectedPeriods
            ->filter(fn ($period) => $period['scene'] === 'evening_study')
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $regularPeriodIds = $selectedPeriods
            ->filter(fn ($period) => $period['scene'] === 'regular')
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $requestedEveningStatus = null;
        $defaultEveningStatus = null;

        if ($hasEveningStudy) {
            if (!$student->is_boarding) {
                return response()->json(['error' => '夜自习请假仅对住宿生开放'], 422);
            }
            if ($selectedPeriods
                ->filter(fn ($period) => $period['scene'] === 'evening_study')
                ->contains(fn ($period) => $period['audience_scope'] !== 'boarding')) {
                return response()->json(['error' => '夜自习节次必须配置为仅住宿生可用'], 422);
            }
            $requestedEveningStatus = EveningStudyStatus::whereKey($request->evening_study_status_id)
                ->where('school_id', $student->school_id)
                ->where('is_active', true)
                ->where('student_requestable', true)
                ->first();
            if (!$requestedEveningStatus) {
                return response()->json(['error' => '请选择可申请的夜自习状态'], 422);
            }
            if (!$request->filled('destination')) {
                return response()->json(['error' => '请填写夜自习期间的具体去向'], 422);
            }
            $defaultEveningStatus = EveningStudyStatus::where('school_id', $student->school_id)
                ->where('is_active', true)->where('is_default', true)->first();
            if (!$defaultEveningStatus) {
                return response()->json(['error' => '系统尚未配置夜自习默认状态'], 422);
            }
            $hasSuspension = BoardingSuspension::where('student_id', $student->id)
                ->whereNull('revoked_at')
                ->whereDate('start_date', '<=', $request->end_date)
                ->whereDate('end_date', '>=', $request->start_date)
                ->exists();
            if ($hasSuspension) {
                return response()->json(['error' => '申请日期内住宿许可已暂停，不能申请夜自习请假'], 422);
            }
        }

        // Create attendance records (UNIFIED DATA SOURCE)
        $start = Carbon::parse($request->start_date);
        $end = Carbon::parse($request->end_date);
        $createdRecords = [];
        
        // 生成唯一的 batch_id，用于关联同一次请假申请的所有记录
        $leaveBatchId = Str::uuid()->toString();

        DB::beginTransaction();
        try {
            // Lock the student's records in this date range to prevent concurrent inserts (TOCTOU fix)
            $replacementRecords = collect();
            if ($replaceRecordIds->isNotEmpty()) {
                $replacementRecords = AttendanceRecord::withoutGlobalScope('day_attendance')
                    ->whereIn('id', $replaceRecordIds)
                    ->where('student_id', $student->id)
                    ->lockForUpdate()
                    ->get();
                if ($replacementRecords->count() !== $replaceRecordIds->count()
                    || $replacementRecords->contains(fn ($item) => $item->approval_status !== 'pending')) {
                    DB::rollBack();
                    return response()->json(['error' => '申请状态已变化，请刷新后重试'], 409);
                }
            }

            $lockedRecords = AttendanceRecord::withoutGlobalScope('day_attendance')->where('student_id', $student->id)
                ->whereBetween('date', [$request->start_date, $request->end_date])
                ->where(function ($q) {
                    $q->where('source_type', 'leave_request')
                      ->orWhere('source_type', 'self_applied')
                      ->orWhere('is_self_applied', true);
                })
                ->where(function ($q) {
                    $q->whereNull('approval_status')
                      ->orWhereIn('approval_status', ['pending', 'approved']);
                })
                ->when($replaceRecordIds->isNotEmpty(), fn ($query) => $query->whereNotIn('id', $replaceRecordIds))
                ->lockForUpdate()
                ->get();

            $conflicts = $this->conflictService->checkFromCollection($lockedRecords, $periodIds);
            if ($conflicts->isNotEmpty()) {
                DB::rollBack();
                return response()->json([
                    'error' => 'Conflict detected with existing requests.',
                    'conflicts' => $conflicts
                ], 409);
            }

            if ($replacementRecords->isNotEmpty()) {
                $replaceIdsToDelete = [];
                foreach ($replacementRecords as $oldItem) {
                    $oldDetails = is_array($oldItem->details)
                        ? $oldItem->details
                        : (json_decode($oldItem->details ?? '{}', true) ?? []);
                    $oldRcp = $oldDetails['roll_call_pending'] ?? null;

                    if ($oldRcp) {
                        // 若旧待审批请假是由点名缺课转化而来，编辑替换前先还原回点名缺课并重置点名状态；
                        // 若新提交仍包含该节次，下方循环会再次将其原位升级为待审批请假并保留 roll_call_pending；
                        // 若新提交改为其他节次，原节次准确保留为点名缺课，防止借“编辑改节次”消除旷课。
                        $oldItem->update(RollCallAttendanceSyncService::buildRestoredRollCallAttendanceUpdate($oldRcp, [
                            'leave_batch_id' => null,
                            'reason'         => null,
                            'images'         => null,
                        ]));
                        $this->rollCallAttendanceSync->revertPendingLeaveOnRejection($oldItem, $oldRcp, $oldDetails);
                    } else {
                        if ($oldItem->scene !== 'evening_study') {
                            $this->rollCallAttendanceSync->revertPendingLeaveOnRejection($oldItem, null, $oldDetails);
                        }
                        $replaceIdsToDelete[] = $oldItem->id;
                    }
                }
                if (!empty($replaceIdsToDelete)) {
                    AttendanceRecord::withoutGlobalScope('day_attendance')
                        ->whereIn('id', $replaceIdsToDelete)
                        ->delete();
                }
            }

            while ($start->lte($end)) {
                if (!empty($periodIds)) {
                    // 为每个节次创建独立的考勤记录
                    \Log::info('Creating attendance record with details', [
                        'display_label' => $details['display_label'] ?? 'NOT SET',
                        'time_slot_name' => $details['time_slot_name'] ?? 'NOT SET',
                        'option_label' => $details['option_label'] ?? 'NOT SET',
                        'is_custom' => $isCustomSelection
                    ]);
                    foreach ($periodIds as $periodId) {
                        $period = $this->periodService->find((int) $periodId);
                        $isEveningPeriod = $period['scene'] === 'evening_study';
                        $scenePeriodIds = $isEveningPeriod ? $eveningPeriodIds : $regularPeriodIds;
                        $recordDetails = $details;

                        if ($scenes->count() > 1) {
                            $scenePeriodNames = collect($scenePeriodIds)
                                ->map(fn ($id) => $this->periodService->find((int) $id)['name'] ?? null)
                                ->filter()
                                ->values()
                                ->all();
                            $recordDetails['period_ids'] = $scenePeriodIds;
                            $recordDetails['period_names'] = $scenePeriodNames;
                            $recordDetails['option_periods'] = count($scenePeriodIds);
                            $recordDetails['display_label'] = $this->generatePeriodDisplayLabel($scenePeriodNames);
                            $recordDetails['request_period_ids'] = array_values(array_map('intval', $periodIds));
                        }

                        // 若该节次已被点名记为缺课（source_type = 'roll_call'），允许学生提交补请假：
                        // 将原记录原位升级为待审批自主请假并在 details.roll_call_pending 中保留原点名信息，避免撞唯一约束 409 且支持驳回/撤销精准还原
                        $existingRollCallAbsence = !$isEveningPeriod
                            ? AttendanceRecord::withoutGlobalScope('day_attendance')
                                ->where('student_id', $student->id)
                                ->whereDate('date', $start->toDateString())
                                ->where('period_id', $periodId)
                                ->where('source_type', 'roll_call')
                                ->where(function ($q) {
                                    $q->whereNull('approval_status')
                                      ->orWhere('is_self_applied', false);
                                })
                                ->lockForUpdate()
                                ->first()
                            : null;

                        if ($existingRollCallAbsence) {
                            $recordDetails['roll_call_pending'] = RollCallAttendanceSyncService::buildRollCallPendingPayloadFromAttendance($existingRollCallAbsence);
                            $existingRollCallAbsence->update([
                                'school_id' => $student->school_id,
                                'class_id' => $student->class_id,
                                'status' => 'leave',
                                'leave_type_id' => $leaveType?->id,
                                'leave_batch_id' => $leaveBatchId,
                                'details' => !empty($recordDetails) ? $recordDetails : null,
                                'images' => !empty($images) ? $images : null,
                                'is_self_applied' => true,
                                'approval_status' => 'pending',
                                'approver_id' => null,
                                'approved_at' => null,
                                'rejection_reason' => null,
                                'reason' => $resolvedReason,
                                'source_type' => 'self_applied',
                                'source_id' => null,
                                'scene' => $period['scene'],
                                'counts_in_day_stats' => $period['counts_in_day_stats'],
                                'period_name_snapshot' => $period['name'],
                                'requested_evening_status_id' => null,
                                'requested_status_name_snapshot' => null,
                                'evening_study_status_id' => null,
                                'status_name_snapshot' => null,
                                'destination' => null,
                            ]);
                            $record = $existingRollCallAbsence->fresh();
                        } else {
                            $record = AttendanceRecord::withoutGlobalScope('day_attendance')->create([
                                'student_id' => $student->id,
                                'school_id' => $student->school_id,
                                'class_id' => $student->class_id,
                                'date' => $start->toDateString(),
                                'period_id' => $periodId,
                                'status' => $isEveningPeriod ? $defaultEveningStatus->base_status : 'leave',
                                'leave_type_id' => $leaveType?->id,
                                'leave_batch_id' => $leaveBatchId, // 关联同一次申请
                                'details' => !empty($recordDetails) ? $recordDetails : null,
                                'images' => !empty($images) ? $images : null,
                                'is_self_applied' => true,
                                'approval_status' => 'pending',
                                'reason' => $resolvedReason,
                                'source_type' => 'self_applied',
                                'scene' => $period['scene'],
                                'counts_in_day_stats' => $period['counts_in_day_stats'],
                                'period_name_snapshot' => $period['name'],
                                'requested_evening_status_id' => $isEveningPeriod ? $requestedEveningStatus?->id : null,
                                'requested_status_name_snapshot' => $isEveningPeriod ? $requestedEveningStatus?->name : null,
                                'evening_study_status_id' => $isEveningPeriod ? $defaultEveningStatus?->id : null,
                                'status_name_snapshot' => $isEveningPeriod ? $defaultEveningStatus?->name : null,
                                'destination' => $isEveningPeriod ? $request->destination : null,
                            ]);
                        }
                        if (!$isEveningPeriod) {
                            $this->rollCallAttendanceSync->syncPendingLeaveToRollCalls($record);
                        }
                        $createdRecords[] = $record;
                    }
                } else {
                    // 无特定节次，创建一条全天记录
                    $record = AttendanceRecord::withoutGlobalScope('day_attendance')->create([
                        'student_id' => $student->id,
                        'school_id' => $student->school_id,
                        'class_id' => $student->class_id,
                        'date' => $start->toDateString(),
                        'period_id' => null,
                        'status' => 'leave',
                        'leave_type_id' => $leaveType?->id,
                        'leave_batch_id' => $leaveBatchId, // 关联同一次申请
                        'details' => !empty($details) ? $details : null,
                        'images' => !empty($images) ? $images : null,
                        'is_self_applied' => true,
                        'approval_status' => 'pending',
                        'reason' => $resolvedReason,
                        'source_type' => 'self_applied',
                    ]);
                    $this->rollCallAttendanceSync->syncPendingLeaveToRollCalls($record);
                    $createdRecords[] = $record;
                }
                $start->addDay();
            }
            DB::commit();
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            DB::rollBack();
            return response()->json(['error' => 'Conflict detected with existing requests.'], 409);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to create leave request: ' . $e->getMessage()], 500);
        }

        // Return first record as the "request" representation
        $firstRecord = $createdRecords[0] ?? null;

        // Trigger WeChat push notification
        if ($firstRecord && $hasRegularAttendance) {
            try {
                $pushService = app(\App\Services\WechatPushService::class);
                $pushService->sendLeaveRequestNotification($firstRecord);
            } catch (\Exception $e) {
                // Log but don't fail the request
                \Log::warning('WeChat push failed', ['error' => $e->getMessage()]);
            }

            SendParentNotification::dispatchAfterResponse($firstRecord->id, 'leave_request');
        }

        // Trigger native mobile in-app & push notification for approvers and linked parents
        if ($firstRecord) {
            try {
                $mobilePush = app(\App\Services\MobilePushService::class);
                $mobilePush->notifyLeaveRequestSubmitted($firstRecord);
                $mobilePush->notifyParentsLeaveSubmitted($firstRecord);
            } catch (\Throwable $e) {
                \Log::warning('Mobile leave submitted push failed', ['error' => $e->getMessage()]);
            }
        }
        
        return response()->json([
            'id' => $firstRecord?->id,
            'leave_batch_id' => $leaveBatchId,
            'student_id' => $student->id,
            'type' => $request->type,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'half_day' => $details['option'] ?? null,
            'reason' => $request->reason,
            'status' => 'pending',
            'record_count' => count($createdRecords),
            'scene' => $scenes->count() > 1 ? 'mixed' : ($scenes->first() ?? 'regular'),
            'has_evening_study' => $hasEveningStudy,
            'destination' => $request->destination,
        ], 201);
    }

    /**
     * Replace a student's pending request with newly submitted values.
     */
    public function update(Request $request, $id)
    {
        $user = $request->user();
        if (!$user->student) {
            return response()->json(['error' => 'User is not a student'], 403);
        }

        $record = AttendanceRecord::withoutGlobalScope('day_attendance')->findOrFail($id);
        if ($record->student_id !== $user->student->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $records = $record->leave_batch_id
            ? AttendanceRecord::withoutGlobalScope('day_attendance')
                ->where('leave_batch_id', $record->leave_batch_id)->get()
            : collect([$record]);

        if ($records->contains(fn ($item) => $item->approval_status !== 'pending')) {
            return response()->json(['error' => '只有全部处于待审批状态的申请才能编辑'], 422);
        }

        $request->attributes->set('replace_record_ids', $records->pluck('id')->all());

        return $this->store($request);
    }

    /**
     * Approve a leave request (update attendance_records)
     */
    public function approve(Request $request, $id)
    {
        $user = $request->user();
        
        $isClassAdmin = $user->student && $user->student->is_class_admin;
        
        if (!in_array($user->role, ['teacher', 'admin', 'manager', 'school_admin', 'system_admin']) && !$isClassAdmin) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $record = AttendanceRecord::withoutGlobalScope('day_attendance')->findOrFail($id);

        // Ensure teacher/class admin owns this class
        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $record->class_id)->exists();
            if (!$ownsClass) return response()->json(['error' => 'Not your class'], 403);
        }
        
        if ($isClassAdmin && (int) $record->class_id !== (int) $user->student->class_id) {
            return response()->json(['error' => 'Not your class'], 403);
        }

        $request->validate([
            'record_ids' => 'nullable|array|min:1',
            'record_ids.*' => 'integer',
            'excluded_record_ids' => 'nullable|array',
            'excluded_record_ids.*' => 'integer',
            'leave_type_id' => 'nullable|integer|exists:leave_types,id',
        ]);
        $newLeaveTypeId = $request->input('leave_type_id');
        $selectedRecordIds = collect($request->input('record_ids', []))->map(fn ($value) => (int) $value)->unique();
        $excludedRecordIds = collect($request->input('excluded_record_ids', []))->map(fn ($value) => (int) $value)->unique();

        $result = DB::transaction(function () use ($record, $user, $newLeaveTypeId, $selectedRecordIds, $excludedRecordIds) {
            if ($record->leave_batch_id) {
                $relatedRecords = AttendanceRecord::withoutGlobalScope('day_attendance')->where('leave_batch_id', $record->leave_batch_id)
                    ->where('approval_status', 'pending')
                    ->lockForUpdate()
                    ->get();
            } else {
                $relatedRecords = AttendanceRecord::withoutGlobalScope('day_attendance')->where('student_id', $record->student_id)
                    ->whereDate('date', $record->date)
                    ->where('leave_type_id', $record->leave_type_id)
                    ->where('approval_status', 'pending')
                    ->where('is_self_applied', true)
                    ->lockForUpdate()
                    ->get();
            }

            if ($selectedRecordIds->isNotEmpty()) {
                $invalidIds = $selectedRecordIds->diff($relatedRecords->pluck('id')->map(fn ($value) => (int) $value));
                if ($invalidIds->isNotEmpty()) {
                    abort(422, '包含不属于该待审批申请的记录');
                }
                $relatedRecords = $relatedRecords->whereIn('id', $selectedRecordIds);
            } elseif ($excludedRecordIds->isNotEmpty()) {
                // 兼容旧前端：未勾选记录继续待审批，不再删除。
                $relatedRecords = $relatedRecords->reject(fn ($item) => $excludedRecordIds->contains((int) $item->id));
            }

            abort_if($relatedRecords->isEmpty(), 422, '请至少选择一条待审批记录');

            // 部分批准普通考勤时，按实际批准的节次重算显示信息。
            $approvedPeriodDisplays = collect();
            if (($selectedRecordIds->isNotEmpty() || $excludedRecordIds->isNotEmpty()) && $relatedRecords->isNotEmpty()) {
                $attendancePeriodsJson = \App\Models\SystemSetting::where('key', 'attendance_periods')->value('value');
                $periodMap = collect($attendancePeriodsJson ? json_decode($attendancePeriodsJson, true) : [])->keyBy('id');
                $approvedPeriodDisplays = $relatedRecords
                    ->where('scene', '!=', 'evening_study')
                    ->filter(fn ($item) => $item->period_id !== null)
                    ->groupBy(fn ($item) => $item->date instanceof \Carbon\Carbon
                        ? $item->date->format('Y-m-d')
                        : (string) $item->date)
                    ->map(function ($dateRecords) use ($periodMap) {
                        $periodIds = $dateRecords->pluck('period_id')
                            ->map(fn ($periodId) => (int) $periodId)
                            ->unique()
                            ->sort()
                            ->values();
                        $periodNames = $periodIds
                            ->map(fn ($periodId) => $periodMap->get($periodId)['name'] ?? null)
                            ->filter()
                            ->values()
                            ->all();

                        return empty($periodNames) ? null : [
                            'display_label' => $this->generatePeriodDisplayLabel($periodNames),
                            'option_periods' => $periodIds->count(),
                        ];
                    })
                    ->filter();
            }

            foreach ($relatedRecords as $r) {
                $details = is_array($r->details) ? $r->details : (json_decode($r->details ?? '{}', true) ?? []);
                $rcp = $details['roll_call_pending'] ?? null;
                unset($details['roll_call_pending']); // 批准后清除点名标记

                // 更新为实际批准的节次信息
                $recordDate = $r->date instanceof \Carbon\Carbon
                    ? $r->date->format('Y-m-d')
                    : (string) $r->date;
                $approvedPeriodDisplay = $approvedPeriodDisplays->get($recordDate);
                if ($approvedPeriodDisplay) {
                    $details['display_label'] = $approvedPeriodDisplay['display_label'];
                    $details['option_periods'] = $approvedPeriodDisplay['option_periods'];
                }

                $approvedEveningStatus = $r->scene === 'evening_study' ? $r->requestedEveningStatus : null;
                $canUpdateEveningResult = $approvedEveningStatus
                    && !$r->manually_overridden_at
                    && $r->eveningStudySession?->status !== 'completed';
                $updateData = [
                    'status'          => $approvedEveningStatus
                        ? ($canUpdateEveningResult ? $approvedEveningStatus->base_status : $r->status)
                        : 'excused',
                    'approval_status' => 'approved',
                    'approver_id'     => $user->id,
                    'approved_at'     => now(),
                    'details'         => empty($details) ? null : $details,
                ];
                if ($newLeaveTypeId) {
                    $updateData['leave_type_id'] = $newLeaveTypeId;
                }
                if ($canUpdateEveningResult) {
                    $updateData['evening_study_status_id'] = $approvedEveningStatus->id;
                    $updateData['status_name_snapshot'] = $approvedEveningStatus->name;
                }
                $r->update($updateData);
                $r->refresh();
                if ($r->scene !== 'evening_study') {
                    $this->rollCallAttendanceSync->replaceAbsenceWithLeave($r, $rcp);
                }
            }

            $remainingPendingCount = AttendanceRecord::withoutGlobalScope('day_attendance')
                ->when($record->leave_batch_id,
                    fn ($query) => $query->where('leave_batch_id', $record->leave_batch_id),
                    fn ($query) => $query->where('student_id', $record->student_id)
                        ->whereDate('date', $record->date)
                        ->where('leave_type_id', $record->leave_type_id)
                        ->where('is_self_applied', true))
                ->where('approval_status', 'pending')
                ->count();

            $allBatchRecordIds = AttendanceRecord::withoutGlobalScope('day_attendance')
                ->when($record->leave_batch_id,
                    fn ($query) => $query->where('leave_batch_id', $record->leave_batch_id),
                    fn ($query) => $query->where('student_id', $record->student_id)
                        ->whereDate('date', $record->date)
                        ->where('leave_type_id', $record->leave_type_id)
                        ->where('is_self_applied', true))
                ->pluck('id')
                ->merge($relatedRecords->pluck('id'))
                ->push($record->id)
                ->map(fn ($value) => (int) $value)
                ->unique()
                ->values()
                ->all();

            return [
                'processed' => $relatedRecords->count(),
                'remaining' => $remainingPendingCount,
                'all_batch_record_ids' => $allBatchRecordIds,
            ];
        });

        try {
            $mobilePush = app(\App\Services\MobilePushService::class);
            if ($result['remaining'] === 0) {
                $mobilePush->markLeaveSubmittedNotificationsRead($record, $result['all_batch_record_ids']);
            }
            $mobilePush->notifyLeaveRequestReviewed(
                $record,
                'approved',
                $user->name
            );
            $mobilePush->notifyParentsLeaveReviewed(
                $record,
                'approved',
                $user->name
            );
        } catch (\Throwable $e) {
            \Log::warning('Mobile leave approved push failed', ['error' => $e->getMessage()]);
        }

        return response()->json([
            'message' => 'Approved',
            'approved_count' => $result['processed'],
            'remaining_pending_count' => $result['remaining'],
            'unread_count' => $user->appNotifications()->whereNull('read_at')->count(),
        ]);
    }

    /**
     * Reject a leave request
     */
    public function reject(Request $request, $id)
    {
        $user = $request->user();
        
        $isClassAdmin = $user->student && $user->student->is_class_admin;
        
        if (!in_array($user->role, ['teacher', 'admin', 'manager', 'school_admin', 'system_admin']) && !$isClassAdmin) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $record = AttendanceRecord::withoutGlobalScope('day_attendance')->findOrFail($id);

        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $record->class_id)->exists();
            if (!$ownsClass) return response()->json(['error' => 'Not your class'], 403);
        }

        if ($isClassAdmin && (int) $record->class_id !== (int) $user->student->class_id) {
            return response()->json(['error' => 'Not your class'], 403);
        }
        
        $request->validate([
            'record_ids' => 'nullable|array|min:1',
            'record_ids.*' => 'integer',
            'reason' => 'nullable|string|max:1000',
        ]);
        $selectedRecordIds = collect($request->input('record_ids', []))->map(fn ($value) => (int) $value)->unique();

        $result = DB::transaction(function () use ($record, $user, $request, $selectedRecordIds) {
            if ($record->leave_batch_id) {
                $relatedRecords = AttendanceRecord::withoutGlobalScope('day_attendance')->where('leave_batch_id', $record->leave_batch_id)
                    ->where('approval_status', 'pending')
                    ->lockForUpdate()
                    ->get();
            } else {
                $relatedRecords = AttendanceRecord::withoutGlobalScope('day_attendance')->where('student_id', $record->student_id)
                    ->whereDate('date', $record->date)
                    ->where('leave_type_id', $record->leave_type_id)
                    ->where('approval_status', 'pending')
                    ->where('is_self_applied', true)
                    ->lockForUpdate()
                    ->get();
            }

            if ($selectedRecordIds->isNotEmpty()) {
                $invalidIds = $selectedRecordIds->diff($relatedRecords->pluck('id')->map(fn ($value) => (int) $value));
                if ($invalidIds->isNotEmpty()) {
                    abort(422, '包含不属于该待审批申请的记录');
                }
                $relatedRecords = $relatedRecords->whereIn('id', $selectedRecordIds);
            }

            abort_if($relatedRecords->isEmpty(), 422, '请至少选择一条待审批记录');

            foreach ($relatedRecords as $r) {
                $details = is_array($r->details) ? $r->details : (json_decode($r->details ?? '{}', true) ?? []);
                $rcp = $details['roll_call_pending'] ?? null;

                if ($rcp) {
                    // 有点名记录：驳回后自动转为点名旷课
                    $r->update(RollCallAttendanceSyncService::buildRestoredRollCallAttendanceUpdate($rcp, [
                        'approver_id'      => $user->id,
                        'approved_at'      => now(),
                        'rejection_reason' => $request->input('reason'),
                    ]));

                    // 若点名记录此前因待审批假条锁定为 on_leave (pending_leave)，驳回后同步转回缺勤并重算请假数
                    $this->rollCallAttendanceSync->revertPendingLeaveOnRejection($r, $rcp, $details);
                } else {
                    $r->update([
                        'approval_status'  => 'rejected',
                        'approver_id'      => $user->id,
                        'approved_at'      => now(),
                        'rejection_reason' => $request->input('reason'),
                    ]);
                    if ($r->scene !== 'evening_study') {
                        $this->rollCallAttendanceSync->revertPendingLeaveOnRejection($r, null, $details);
                    }
                }
            }

            $remainingPendingCount = AttendanceRecord::withoutGlobalScope('day_attendance')
                ->when($record->leave_batch_id,
                    fn ($query) => $query->where('leave_batch_id', $record->leave_batch_id),
                    fn ($query) => $query->where('student_id', $record->student_id)
                        ->whereDate('date', $record->date)
                        ->where('leave_type_id', $record->leave_type_id)
                        ->where('is_self_applied', true))
                ->where('approval_status', 'pending')
                ->count();

            $allBatchRecordIds = AttendanceRecord::withoutGlobalScope('day_attendance')
                ->when($record->leave_batch_id,
                    fn ($query) => $query->where('leave_batch_id', $record->leave_batch_id),
                    fn ($query) => $query->where('student_id', $record->student_id)
                        ->whereDate('date', $record->date)
                        ->where('leave_type_id', $record->leave_type_id)
                        ->where('is_self_applied', true))
                ->pluck('id')
                ->merge($relatedRecords->pluck('id'))
                ->push($record->id)
                ->map(fn ($value) => (int) $value)
                ->unique()
                ->values()
                ->all();

            return [
                'processed' => $relatedRecords->count(),
                'remaining' => $remainingPendingCount,
                'all_batch_record_ids' => $allBatchRecordIds,
            ];
        });

        try {
            $mobilePush = app(\App\Services\MobilePushService::class);
            if ($result['remaining'] === 0) {
                $mobilePush->markLeaveSubmittedNotificationsRead($record, $result['all_batch_record_ids']);
            }
            $mobilePush->notifyLeaveRequestReviewed(
                $record,
                'rejected',
                $user->name,
                $request->input('reason')
            );
            $mobilePush->notifyParentsLeaveReviewed(
                $record,
                'rejected',
                $user->name,
                $request->input('reason')
            );
        } catch (\Throwable $e) {
            \Log::warning('Mobile leave rejected push failed', ['error' => $e->getMessage()]);
        }

        return response()->json([
            'message' => 'Rejected',
            'rejected_count' => $result['processed'],
            'remaining_pending_count' => $result['remaining'],
            'unread_count' => $user->appNotifications()->whereNull('read_at')->count(),
        ]);
    }

    /**
     * Cancel/Delete a pending leave request (student can only cancel their own)
     */
    /**
     * Cancel/Delete a leave request
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $record = AttendanceRecord::withoutGlobalScope('day_attendance')->findOrFail($id);
        
        // Students can only cancel their own pending requests
        if ($user->role === 'student') {
            if ($record->student_id !== $user->student->id) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
            if ($record->approval_status !== 'pending') {
                return response()->json(['error' => 'Only pending requests can be cancelled'], 400);
            }
        } elseif (in_array($user->role, ['teacher', 'admin', 'manager', 'school_admin', 'system_admin'])) {
             // Teachers/Admins can delete any request
             if ($user->role === 'teacher') {
                  // check class ownership
                  $ownsClass = $user->teacherClasses()->where('id', $record->class_id)->exists();
                  if (!$ownsClass) return response()->json(['error' => 'Unauthorized'], 403);
             }
        } else {
             return response()->json(['error' => 'Unauthorized'], 403);   
        }
        
        $destroyResult = DB::transaction(function () use ($record, $user) {
            if ($record->leave_batch_id) {
                $query = AttendanceRecord::withoutGlobalScope('day_attendance')->where('leave_batch_id', $record->leave_batch_id);
                if ($user->role === 'student') {
                    $query->where('approval_status', 'pending');
                }
            } else {
                $query = AttendanceRecord::withoutGlobalScope('day_attendance')->where('student_id', $record->student_id)
                    ->where('date', $record->date)
                    ->where('leave_type_id', $record->leave_type_id)
                    ->where('is_self_applied', true);
                if ($user->role === 'student') {
                    $query->where('approval_status', 'pending');
                } else {
                    $query->where('approval_status', $record->approval_status);
                }
            }

            $recordsToCancel = $query->lockForUpdate()->get();
            if ($recordsToCancel->isEmpty()) {
                return ['deleted_count' => 0, 'deleted_ids' => [], 'remaining_pending' => 0];
            }

            $ids = $recordsToCancel->pluck('id');
            $idsToDelete = [];
            $handledCount = 0;

            foreach ($recordsToCancel as $item) {
                $itemDetails = is_array($item->details) ? $item->details : (json_decode($item->details ?? '{}', true) ?? []);
                $rcp = $itemDetails['roll_call_pending'] ?? null;

                // 若该待审批请假是由点名缺课转化而来，学生撤销时必须还原回原点名缺课，防止借“先补请假再撤销”消除旷课
                if ($rcp && $user->role === 'student') {
                    $item->update(RollCallAttendanceSyncService::buildRestoredRollCallAttendanceUpdate($rcp, [
                        'leave_batch_id' => null,
                        'reason'         => null,
                        'images'         => null,
                    ]));
                    $this->rollCallAttendanceSync->revertPendingLeaveOnRejection($item, $rcp, $itemDetails);
                    $handledCount++;
                } else {
                    if ($item->approval_status === 'pending' && $item->scene !== 'evening_study') {
                        $this->rollCallAttendanceSync->revertPendingLeaveOnRejection($item, $rcp, $itemDetails);
                    }
                    $idsToDelete[] = $item->id;
                }
            }

            $deleted = $handledCount;
            if (!empty($idsToDelete)) {
                $deleted += AttendanceRecord::withoutGlobalScope('day_attendance')->whereIn('id', $idsToDelete)->delete();
            }

            $remainingPending = AttendanceRecord::withoutGlobalScope('day_attendance')
                ->when($record->leave_batch_id,
                    fn ($q) => $q->where('leave_batch_id', $record->leave_batch_id),
                    fn ($q) => $q->where('student_id', $record->student_id)
                        ->whereDate('date', $record->date)
                        ->where('leave_type_id', $record->leave_type_id)
                        ->where('is_self_applied', true))
                ->where('approval_status', 'pending')
                ->count();

            return [
                'deleted_count' => $deleted,
                'deleted_ids' => $ids->map(fn ($value) => (int) $value)->all(),
                'remaining_pending' => $remainingPending,
            ];
        });

        if ($destroyResult['deleted_count'] > 0 && $destroyResult['remaining_pending'] === 0) {
            try {
                app(\App\Services\MobilePushService::class)->markLeaveSubmittedNotificationsRead(
                    $record,
                    $destroyResult['deleted_ids']
                );
            } catch (\Throwable $e) {
                \Log::warning('Failed to auto-read leave notifications after destroy', ['error' => $e->getMessage()]);
            }
        }

        return response()->json([
            'message' => 'Leave request deleted successfully.',
            'deleted_count' => $destroyResult['deleted_count'],
            'unread_count' => $user->appNotifications()->whereNull('read_at')->count(),
        ]);
    }

    private function checkLeaveTypeRequestLimit(
        int $studentId,
        $leaveType,
        string $startDate,
        string $endDate,
        array $excludeRecordIds = []
    ): ?string
    {
        $limitDays = (int) ($leaveType->limit_days ?? 0);
        $limitTimes = (int) ($leaveType->limit_times ?? 0);

        if ($limitDays <= 0 || $limitTimes <= 0) {
            return null;
        }

        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);
        $windowStart = $start->copy()->subDays($limitDays - 1)->toDateString();

        $records = AttendanceRecord::withoutGlobalScope('day_attendance')->where('student_id', $studentId)
            ->where('leave_type_id', $leaveType->id)
            ->whereBetween('date', [$windowStart, $end->toDateString()])
            ->where('is_self_applied', true)
            ->where(function ($q) {
                $q->whereNull('approval_status')
                  ->orWhereIn('approval_status', ['pending', 'approved']);
            })
            ->when(!empty($excludeRecordIds), fn ($query) => $query->whereNotIn('id', $excludeRecordIds))
            ->get(['id', 'leave_batch_id']);

        $usedTimes = $records
            ->map(fn ($record) => $record->leave_batch_id ? 'batch_' . $record->leave_batch_id : 'record_' . $record->id)
            ->unique()
            ->count();

        if ($usedTimes >= $limitTimes) {
            return sprintf(
                '%s限制为%d天内最多申请%d次，当前已达到限制。',
                $leaveType->name,
                $limitDays,
                $limitTimes
            );
        }

        return null;
    }

    /**
     * Resolve an orphaned time_slot option (e.g. "time_slot_6" with label "早读" after TimeSlot #6 was deleted)
     * back to concrete period_ids so requests from older clients never silently degrade into full-day (period_id=NULL) leaves.
     */
    public static function resolveOrphanOptionPeriodIds(
        string $optionKey,
        array $leaveTypeOptions,
        array $attendancePeriods,
        array $activeTimeSlots,
        bool $isBoarding
    ): array {
        $optionLabel = null;
        foreach ($leaveTypeOptions as $opt) {
            if (!is_array($opt)) {
                continue;
            }
            if ((string) ($opt['key'] ?? '') === $optionKey) {
                $lbl = trim((string) ($opt['label'] ?? ''));
                if ($lbl !== '') {
                    $optionLabel = $lbl;
                }
                break;
            }
        }

        if ($optionLabel === null) {
            return ['period_ids' => [], 'matched_slot' => null, 'option_label' => null];
        }

        // 1. 优先匹配本校同名活跃时段
        foreach ($activeTimeSlots as $slot) {
            if (trim((string) ($slot['name'] ?? '')) === $optionLabel && !empty($slot['period_ids'])) {
                $ids = array_values(array_unique(array_map('intval', $slot['period_ids'])));
                sort($ids);
                return [
                    'period_ids' => $ids,
                    'matched_slot' => ['id' => (int) $slot['id'], 'name' => (string) $slot['name']],
                    'option_label' => $optionLabel,
                ];
            }
        }

        // 2. 匹配系统配置中的同名活跃节次（例如「早读」-> period_id = 1）
        foreach ($attendancePeriods as $period) {
            if (!is_array($period) || !($period['is_active'] ?? true)) {
                continue;
            }
            if (($period['audience_scope'] ?? 'all') === 'boarding' && !$isBoarding) {
                continue;
            }
            if (trim((string) ($period['name'] ?? '')) === $optionLabel && isset($period['id'])) {
                return [
                    'period_ids' => [(int) $period['id']],
                    'matched_slot' => null,
                    'option_label' => $optionLabel,
                ];
            }
        }

        return ['period_ids' => [], 'matched_slot' => null, 'option_label' => $optionLabel];
    }

    /**
     * Normalize period/time-slot metadata on details when storing a leave request.
     * Clears stale time_slot_id/time_slot_name/option/option_label whenever the user selected custom periods
     * that do not match any active time slot (preventing e.g. "早操" from polluting a "第2节" leave).
     */
    public static function normalizePeriodSlotDetails(
        array $details,
        array $periodIds,
        ?array $matchedSlot,
        array $orderedPeriodNames,
        string $periodDisplayLabel
    ): array {
        $details['period_ids'] = array_values(array_unique(array_map('intval', $periodIds)));
        $details['period_names'] = array_values($orderedPeriodNames);
        $details['option_periods'] = count($details['period_ids']);

        $hasText = isset($details['text']) && is_string($details['text']) && trim($details['text']) !== '';

        if ($matchedSlot !== null && !$hasText) {
            $slotId = (int) $matchedSlot['id'];
            $slotName = (string) $matchedSlot['name'];
            $details['time_slot_id'] = $slotId;
            $details['time_slot_name'] = $slotName;
            $details['option'] = 'time_slot_' . $slotId;
            $details['option_label'] = $slotName;
            $details['display_label'] = $slotName;
            $details['is_custom'] = false;
            return $details;
        }

        // 自定义节次或文本型自定义选择：彻底清除过期的时段绑定，防止残留默认时段名（如「早操」）污染展示
        unset($details['time_slot_id'], $details['time_slot_name'], $details['option_label']);
        if (isset($details['option']) && preg_match('/^time_slot_\d+$/', (string) $details['option'])) {
            unset($details['option']);
        }
        $details['is_custom'] = true;

        if ($hasText) {
            $text = trim((string) $details['text']);
            $details['display_label'] = $periodDisplayLabel !== ''
                ? "{$text} ({$periodDisplayLabel})"
                : $text;
        } elseif ($periodDisplayLabel !== '') {
            $details['display_label'] = $periodDisplayLabel;
        }

        return $details;
    }

    /**
     * Get option label from leave type config
     */
    protected function getOptionLabel($record)
    {
        $details = is_array($record->details) ? $record->details : (is_string($record->details) ? json_decode($record->details, true) : []);
        
        // 优先使用显式 display_label（自定义节次如「第2节」优先于可能残留的 time_slot_name）
        if (!empty($details['display_label'])) {
            return $details['display_label'];
        }

        if (!empty($details['period_names']) && is_array($details['period_names'])) {
            return $this->generatePeriodDisplayLabel($details['period_names']);
        }

        // 其次使用非自定义的 time_slot_name
        if (!empty($details['time_slot_name']) && empty($details['is_custom'])) {
            return $details['time_slot_name'];
        }
        
        $option = $details['option'] ?? null;
        if (!$option || !$record->leaveType) {
            return null;
        }
        
        $config = $record->leaveType->input_config;
        if (is_string($config)) {
            try {
                $config = json_decode($config, true);
            } catch (\Exception $e) {
                return $option;
            }
        }
        
        $options = $config['options'] ?? [];
        foreach ($options as $opt) {
            $key = is_array($opt) ? ($opt['key'] ?? $opt) : $opt;
            $label = is_array($opt) ? ($opt['label'] ?? $key) : $key;
            if ($key === $option) {
                return $label;
            }
        }
        
        return $option;
    }

    /**
     * 生成节次显示标签
     * 格式：第1,3-5节、晚操、晚自习
     * 
     * @param array $periodNames 节次名称数组
     * @return string
     */
    protected function generatePeriodDisplayLabel(array $periodNames)
    {
        if (empty($periodNames)) {
            return '';
        }

        $regularPeriods = [];  // 常规课节（有序号的）
        $specialPeriods = [];  // 特殊课节（早读、早操、晚操、晚自习等）
        
        foreach ($periodNames as $name) {
            // 判断是否是常规课节（名称是"第X节"格式）
            if (preg_match('/^第(\d+)节$/', $name, $matches)) {
                $regularPeriods[] = (int)$matches[1];
            } else {
                $specialPeriods[] = $name;
            }
        }

        $regularPeriods = array_values(array_unique($regularPeriods));
        $specialPeriods = array_values(array_unique($specialPeriods));
        
        $parts = [];
        
        // 处理常规课节，生成范围格式（如：1,3-5）
        if (!empty($regularPeriods)) {
            sort($regularPeriods);
            $ranges = [];
            $start = $regularPeriods[0];
            $end = $start;
            
            for ($i = 1; $i < count($regularPeriods); $i++) {
                if ($regularPeriods[$i] === $end + 1) {
                    $end = $regularPeriods[$i];
                } else {
                    $ranges[] = ($start === $end) ? (string)$start : "{$start}-{$end}";
                    $start = $regularPeriods[$i];
                    $end = $start;
                }
            }
            $ranges[] = ($start === $end) ? (string)$start : "{$start}-{$end}";
            
            $parts[] = '第' . implode(',', $ranges) . '节';
        }
        
        // 添加特殊课节
        $parts = array_merge($parts, $specialPeriods);
        
        return implode('、', $parts);
    }

    /**
     * 统一提取同批次请假申请的原因/说明文本（兼容 reason、details.text、details.reason、note），
     * 确保「特殊」等文本输入型假类与普通请假在班主任/班级考勤员审批及学生请假记录中均完整展示。
     *
     * @param iterable<int, AttendanceRecord> $records
     */
    public static function resolveLeaveGroupReason(iterable $records): ?string
    {
        $detailText = null;
        $reasonText = null;
        $fallbackNote = null;

        foreach ($records as $record) {
            $rawReason = is_string($record->reason ?? null) ? trim($record->reason) : '';
            if ($reasonText === null && $rawReason !== '') {
                $reasonText = $rawReason;
            }

            $details = is_string($record->details ?? null)
                ? json_decode($record->details, true)
                : ($record->details ?? null);
            if (is_array($details)) {
                $rawText = is_string($details['text'] ?? null) ? trim($details['text']) : '';
                if ($detailText === null && $rawText !== '') {
                    $detailText = $rawText;
                }
                $rawDetailReason = is_string($details['reason'] ?? null) ? trim($details['reason']) : '';
                if ($reasonText === null && $rawDetailReason !== '') {
                    $reasonText = $rawDetailReason;
                }
                $rawDetailNote = is_string($details['note'] ?? null) ? trim($details['note']) : '';
                if ($fallbackNote === null && $rawDetailNote !== '') {
                    $fallbackNote = $rawDetailNote;
                }
            }

            $rawNote = is_string($record->note ?? null) ? trim($record->note) : '';
            if ($fallbackNote === null && $rawNote !== '') {
                $fallbackNote = $rawNote;
            }
        }

        if ($detailText !== null && $reasonText !== null) {
            if ($detailText === $reasonText || mb_strpos($reasonText, $detailText) !== false) {
                return $reasonText;
            }
            if (mb_strpos($detailText, $reasonText) !== false) {
                return $detailText;
            }
            return "{$detailText} · {$reasonText}";
        }

        return $reasonText ?? $detailText ?? $fallbackNote;
    }
}
