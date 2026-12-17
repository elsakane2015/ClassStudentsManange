<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RollCall;
use App\Models\RollCallRecord;
use App\Models\RollCallAdmin;
use App\Models\RollCallType;
use App\Models\LeaveType;
use App\Models\Student;
use App\Models\AttendanceRecord;
use App\Models\TimeSlot;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RollCallController extends Controller
{
    /**
     * List roll calls (history)
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $classId = $request->query('class_id');
        $status = $request->query('status');
        $typeId = $request->query('type_id');
        $scope = $request->query('scope', 'today'); // today, week, month, semester
        
        $query = RollCall::with(['rollCallType', 'creator', 'class']);

        // Filter by user role
        if ($user->role === 'teacher') {
            $classIds = $user->teacherClasses->pluck('id');
            $query->whereIn('class_id', $classId ? [$classId] : $classIds);
        } elseif ($user->role === 'department_manager') {
            // Department manager sees all classes in their departments
            $deptIds = $user->managedDepartments->pluck('id');
            $classIds = \App\Models\SchoolClass::whereIn('department_id', $deptIds)
                ->where('is_graduated', false)
                ->pluck('id');
            $query->whereIn('class_id', $classId ? [$classId] : $classIds);
        } elseif ($user->role === 'student' && $user->student) {
            if ((bool) $user->student->is_class_admin && $user->student->class_id) {
                // 班级学生管理员可查看本班全部点名（含班主任与点名员发起的点名），以便修改缺勤状态
                $query->where('class_id', $user->student->class_id);
            } else {
                // 普通点名员仅查看自己发起的点名
                $query->where('created_by', $user->id);
            }
        } elseif (in_array($user->role, ['admin', 'system_admin', 'school_admin'])) {
            // Admin can see all, filter by class_id if provided
            if ($classId) {
                $query->where('class_id', $classId);
            }
        } else {
            return response()->json([]);
        }

        if ($status) {
            $query->where('status', $status);
        }

        if ($typeId) {
            $query->where('roll_call_type_id', $typeId);
        }

        // Date scope
        $now = Carbon::now();
        if ($scope === 'today') {
            $query->whereDate('roll_call_time', $now->toDateString());
        } elseif ($scope === 'week') {
            $query->whereBetween('roll_call_time', [
                $now->copy()->startOfWeek(),
                $now->copy()->endOfWeek()
            ]);
        } elseif ($scope === 'month') {
            $query->whereMonth('roll_call_time', $now->month)
                  ->whereYear('roll_call_time', $now->year);
        }
        // semester: no date filter

        $rollCalls = $query->orderBy('roll_call_time', 'desc')->paginate(20);
        
        return response()->json($rollCalls);
    }

    /**
     * Get in-progress roll calls
     */
    public function inProgress(Request $request)
    {
        $user = $request->user();
        
        $query = RollCall::with(['rollCallType', 'class'])
            ->where('status', 'in_progress');

        if ($user->role === 'teacher') {
            $classIds = $user->teacherClasses->pluck('id');
            $query->whereIn('class_id', $classIds);
        } elseif ($user->role === 'student') {
            if ($user->student && (bool) $user->student->is_class_admin && $user->student->class_id) {
                $query->where('class_id', $user->student->class_id);
            } else {
                $query->where('created_by', $user->id);
            }
        }

        return response()->json($query->orderBy('created_at', 'desc')->get());
    }

    /**
     * Get roll call statistics for dashboard
     */
    public function stats(Request $request)
    {
        $user = $request->user();
        $classId = $request->query('class_id');
        $scope = $request->query('scope', 'today');
        
        // Get class IDs based on user role
        $classIds = [];
        
        if ($user->role === 'teacher') {
            $classIds = $classId ? [$classId] : $user->teacherClasses->pluck('id')->toArray();
        } elseif ($user->role === 'department_manager') {
            // Department manager sees all classes in their departments
            $deptIds = $user->managedDepartments->pluck('id');
            $classIds = \App\Models\SchoolClass::whereIn('department_id', $deptIds)
                ->where('is_graduated', false)
                ->pluck('id')->toArray();
        } elseif (in_array($user->role, ['system_admin', 'school_admin', 'admin'])) {
            // Admin sees all classes
            $classIds = \App\Models\SchoolClass::where('is_graduated', false)
                ->pluck('id')->toArray();
        } else {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        
        if (empty($classIds)) {
            return response()->json([]);
        }
        
        $query = RollCall::whereIn('class_id', $classIds)
            ->where('status', 'completed');

        // Date scope
        $now = Carbon::now();
        if ($scope === 'today') {
            $query->whereDate('roll_call_time', $now->toDateString());
        } elseif ($scope === 'week') {
            $query->whereBetween('roll_call_time', [
                $now->copy()->startOfWeek(),
                $now->copy()->endOfWeek()
            ]);
        } elseif ($scope === 'month') {
            $query->whereMonth('roll_call_time', $now->month)
                  ->whereYear('roll_call_time', $now->year);
        }

        $stats = $query->selectRaw('
            roll_call_type_id,
            COUNT(*) as total_count,
            SUM(total_students - present_count - on_leave_count) as total_absent
        ')
        ->groupBy('roll_call_type_id')
        ->get();

        // Add type info
        $typeIds = $stats->pluck('roll_call_type_id');
        $types = RollCallType::whereIn('id', $typeIds)->get()->keyBy('id');

        $result = $stats->map(function ($stat) use ($types) {
            $type = $types[$stat->roll_call_type_id] ?? null;
            return [
                'type_id' => $stat->roll_call_type_id,
                'type_name' => $type?->name ?? 'Unknown',
                'count' => $stat->total_count,
                'absent_total' => $stat->total_absent,
            ];
        });

        return response()->json($result);
    }

    /**
     * 判断学生是否有权发起该类型的点名：
     * 1) 激活的班级点名员（RollCallAdmin）可发起班主任授权白名单内的固定活动；
     * 2) 本班班级考勤员（is_class_admin）可额外发起本班单次课程点名（is_active = false）；
     *    普通点名员（非班级考勤员）严禁发起单次课程点名。
     */
    public static function canStudentStartRollCall($user, RollCallType $type, ?RollCallAdmin $admin): bool
    {
        if (!$user || $user->role !== 'student' || !$user->student) {
            return false;
        }
        $isClassAdminForClass = (bool) $user->student->is_class_admin
            && (int) ($user->student->class_id ?? 0) === (int) $type->class_id;

        // 单次课程点名（is_active = false）：仅允许本班班级考勤员发起
        if (!$type->is_active) {
            return $isClassAdminForClass;
        }

        // 固定点名类型（is_active = true）：必须位于激活点名员的授权白名单内
        if ($admin && (bool) $admin->is_active) {
            $authorizedIds = array_map('intval', $admin->roll_call_type_ids ?? []);
            return in_array((int) $type->id, $authorizedIds, true);
        }
        return false;
    }

    /**
     * 判断学生是否有权管理（取消/恢复/删除/完成后修改非请假状态）自己发起的本班单次课程点名
     */
    public static function canStudentManageOwnCourseRollCall($user, RollCall $rollCall, ?RollCallType $type = null): bool
    {
        if (!$user || $user->role !== 'student' || !$user->student) {
            return false;
        }
        if (!(bool) $user->student->is_class_admin) {
            return false;
        }
        if ((int) ($user->student->class_id ?? 0) !== (int) $rollCall->class_id) {
            return false;
        }
        if ((int) $rollCall->created_by !== (int) $user->id) {
            return false;
        }
        $resolvedType = $type ?? ($rollCall->relationLoaded('rollCallType') ? $rollCall->rollCallType : $rollCall->rollCallType()->first());
        return $resolvedType !== null && !$resolvedType->is_active;
    }

    /**
     * 判断学生是否有权查看某场点名详情：
     * 1) 本班班级学生管理员（is_class_admin）可查看本班全部点名；
     * 2) 其他学生仅可查看自己发起的点名。
     */
    public static function canStudentAccessRollCall($user, RollCall $rollCall): bool
    {
        if (!$user || $user->role !== 'student') {
            return false;
        }
        if ((int) $rollCall->created_by === (int) $user->id) {
            return true;
        }
        return $user->student
            && (bool) $user->student->is_class_admin
            && (int) ($user->student->class_id ?? 0) === (int) $rollCall->class_id;
    }

    /**
     * 判断学生是否有权修改某场点名的学生状态：
     * 1) 本班班级学生管理员（is_class_admin）可修改本班任意点名的非请假/迟到早退记录；
     * 2) 自己发起的单次课程点名（班级考勤员）可修改；
     * 3) 普通点名员对自己发起的授权点名（激活点名员且类型在白名单内，或已授予 can_modify_records）可修改。
     */
    public static function canStudentModifyRollCallRecords($user, RollCall $rollCall, ?RollCallAdmin $admin, ?RollCallType $type = null): bool
    {
        if (!$user || $user->role !== 'student' || !$user->student) {
            return false;
        }
        if ((int) ($user->student->class_id ?? 0) !== (int) $rollCall->class_id) {
            return false;
        }
        if ((bool) $user->student->is_class_admin) {
            return true;
        }
        if (self::canStudentManageOwnCourseRollCall($user, $rollCall, $type)) {
            return true;
        }
        if ($admin && (bool) $admin->is_active) {
            $typeIds = array_map('intval', $admin->roll_call_type_ids ?? []);
            $authorizedForType = in_array((int) $rollCall->roll_call_type_id, $typeIds, true);
            $isOwnRollCall = (int) $rollCall->created_by === (int) $user->id;
            if ($isOwnRollCall && $authorizedForType) {
                return true;
            }
        }
        return false;
    }

    /**
     * 判断点名记录是否对学生角色锁定不可修改：
     * 正式请假 / 待审批请假锁定防误改；迟到 / 早退记录允许班主任、班级管理员及发起点名员再次调整。
     */
    public static function isRollCallRecordLockedForStudent(RollCallRecord $record): bool
    {
        if ($record->status !== 'on_leave') {
            return false;
        }
        if (in_array($record->leave_status, ['late', 'early_leave'], true)) {
            return false;
        }
        $leaveTypeSlug = $record->relationLoaded('leaveType')
            ? $record->leaveType?->slug
            : $record->leaveType()->value('slug');
        if (in_array($leaveTypeSlug, ['late', 'early_leave'], true)) {
            return false;
        }
        return true;
    }

    /**
     * Create a new roll call
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'roll_call_type_id' => 'required|exists:roll_call_types,id',
            'roll_call_time' => 'required|date',
            'notes' => 'nullable|string',
            'class_ids' => 'nullable|array', // For department_manager: multiple classes
            'class_ids.*' => 'exists:school_classes,id',
        ]);

        $type = RollCallType::findOrFail($validated['roll_call_type_id']);
        $rollCallTime = Carbon::parse($validated['roll_call_time']);
        
        // Determine which classes to create roll calls for
        $classIds = [];
        
        if ($user->role === 'teacher') {
            // Teacher can only create for their own classes
            $ownsClass = $user->teacherClasses()->where('id', $type->class_id)->exists();
            if (!$ownsClass) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
            $classIds = [$type->class_id];
            
        } elseif ($user->role === 'department_manager') {
            // Department manager can select classes in their department
            $deptIds = $user->managedDepartments->pluck('id');
            $allowedClassIds = \App\Models\SchoolClass::whereIn('department_id', $deptIds)
                ->where('is_graduated', false)
                ->pluck('id')
                ->toArray();
            
            if (!empty($validated['class_ids'])) {
                // Use selected classes, but verify they belong to manager's departments
                $classIds = array_intersect($validated['class_ids'], $allowedClassIds);
                if (empty($classIds)) {
                    return response()->json(['error' => '选择的班级不在您管辖的系部内'], 403);
                }
            } else {
                // Default to the roll call type's class
                if (in_array($type->class_id, $allowedClassIds)) {
                    $classIds = [$type->class_id];
                } else {
                    return response()->json(['error' => '该点名类型的班级不在您管辖范围内'], 403);
                }
            }
            
        } elseif (in_array($user->role, ['system_admin', 'school_admin', 'admin'])) {
            // Admin can create for any class
            if (!empty($validated['class_ids'])) {
                $classIds = $validated['class_ids'];
            } else {
                $classIds = [$type->class_id];
            }
            
        } elseif ($user->role === 'student' && $user->student) {
            // Student roll call admin (fixed authorized types) or class attendance admin (one-off course roll call)
            $admin = RollCallAdmin::where('student_id', $user->student->id)
                ->where('is_active', true)
                ->first();

            if (!self::canStudentStartRollCall($user, $type, $admin)) {
                return response()->json(['error' => 'You are not authorized for this roll call type'], 403);
            }
            $classIds = [$type->class_id];
            
        } else {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        DB::beginTransaction();
        try {
            $createdRollCalls = [];
            
            foreach ($classIds as $classId) {
                // Get students in the class
                $students = Student::where('class_id', $classId)->get();
                
                // Get or create roll call type for this class
                // For department manager, we might need to use a shared type or create class-specific ones
                $classType = $type;
                if ($type->class_id !== $classId) {
                    // Try to find an existing type with same name for this class
                    $classType = RollCallType::where('class_id', $classId)
                        ->where('name', $type->name)
                        ->first();
                    
                    // If not found, use the original type but assign to this class
                    // Or create a new type for this class
                    if (!$classType) {
                        $classType = RollCallType::create([
                            'school_id' => $type->school_id,
                            'class_id' => $classId,
                            'name' => $type->name,
                            'description' => $type->description,
                            'leave_type_id' => $type->leave_type_id,
                            'is_active' => true,
                        ]);
                    }
                }

                // Create roll call
                $rollCall = RollCall::create([
                    'class_id' => $classId,
                    'school_id' => $classType->school_id,
                    'roll_call_type_id' => $classType->id,
                    'roll_call_time' => $rollCallTime,
                    'created_by' => $user->id,
                    'status' => 'in_progress',
                    'total_students' => $students->count(),
                    'present_count' => 0,
                    'on_leave_count' => 0,
                    'notes' => $validated['notes'] ?? null,
                ]);

                // Create records for each student
                foreach ($students as $student) {
                    $leaveInfo = $this->getStudentLeaveInfo($student, $rollCallTime, $classType);
                    
                    RollCallRecord::create([
                        'roll_call_id' => $rollCall->id,
                        'student_id' => $student->id,
                        'status' => $leaveInfo ? 'on_leave' : 'pending',
                        'leave_type_id' => $leaveInfo['leave_type_id'] ?? null,
                        'leave_detail' => $leaveInfo['detail'] ?? null,
                        'leave_status' => $leaveInfo['status'] ?? null,
                    ]);
                }

                // Update on_leave_count
                $onLeaveCount = RollCallRecord::where('roll_call_id', $rollCall->id)
                    ->where('status', 'on_leave')
                    ->count();
                $rollCall->update(['on_leave_count' => $onLeaveCount]);
                
                $createdRollCalls[] = $rollCall->refresh()->load('rollCallType', 'class', 'records.student.user', 'records.leaveType');
            }

            DB::commit();

            // Return single roll call or array depending on count
            if (count($createdRollCalls) === 1) {
                return response()->json($createdRollCalls[0], 201);
            }
            return response()->json([
                'message' => '成功为 ' . count($createdRollCalls) . ' 个班级创建点名',
                'roll_calls' => $createdRollCalls
            ], 201);
            
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Get roll call detail with student list
     */
    public function show(Request $request, RollCall $rollCall)
    {
        $user = $request->user();
        
        // Verify access
        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $rollCall->class_id)->exists();
            if (!$ownsClass) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
        } elseif ($user->role === 'student') {
            if (!self::canStudentAccessRollCall($user, $rollCall)) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
        }

        $rollCall->load([
            'rollCallType',
            'class',
            'creator',
            'records.student.user',
            'records.leaveType',
        ]);

        // 动态检查：遍历每个点名记录，实时检查最新的考勤标记
        // 仅同步未被点名页人工覆写的记录，或考勤看板中更新于点名修改之后的记录
        $rollCallTime = $rollCall->roll_call_time;
        $rollCallType = $rollCall->rollCallType;
        $needReloadLeaveTypes = false;

        foreach ($rollCall->records as $record) {
            $student = $record->student;
            if (!$student) {
                continue;
            }

            // 实时查询最新的考勤状态
            $leaveInfo = $this->getStudentLeaveInfo($student, $rollCallTime, $rollCallType, $rollCall->id);
            $mutation = self::resolveSyncedRecordMutation($record, $rollCall->status, $leaveInfo);

            if ($mutation !== null) {
                $record->update($mutation);
                foreach ($mutation as $key => $value) {
                    $record->{$key} = $value;
                }
                $needReloadLeaveTypes = true;
            }
        }

        if ($needReloadLeaveTypes) {
            $rollCall->load(['records.student.user', 'records.leaveType']);
        }

        // 同步更新已到与请假人数统计
        $presentCount = $rollCall->records->where('status', 'present')->count();
        $onLeaveCount = $rollCall->records->where('status', 'on_leave')->count();
        if ((int) $rollCall->present_count !== $presentCount || (int) $rollCall->on_leave_count !== $onLeaveCount) {
            $rollCall->update([
                'present_count' => $presentCount,
                'on_leave_count' => $onLeaveCount,
            ]);
            $rollCall->present_count = $presentCount;
            $rollCall->on_leave_count = $onLeaveCount;
        }

        // Determine if current user can modify records
        $canModifyRecords = false;
        
        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $rollCall->class_id)->exists();
            if ($ownsClass) {
                $canModifyRecords = true;
            }
        } elseif (in_array($user->role, ['admin', 'system_admin'])) {
            $canModifyRecords = true;
        } elseif ($user->role === 'student' && $user->student) {
            $admin = RollCallAdmin::where('student_id', $user->student->id)
                ->where('class_id', $rollCall->class_id)
                ->where('is_active', true)
                ->first();
            $canModifyRecords = self::canStudentModifyRollCallRecords($user, $rollCall, $admin, $rollCall->rollCallType);
        }

        $response = $rollCall->toArray();
        $response['can_modify_records'] = $canModifyRecords;

        return response()->json($response);
    }

    /**
     * Mark students as present/absent
     */
    public function mark(Request $request, RollCall $rollCall)
    {
        $user = $request->user();

        if ($rollCall->status !== 'in_progress') {
            return response()->json(['error' => 'Roll call is not in progress'], 400);
        }

        // Verify access
        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $rollCall->class_id)->exists();
            if (!$ownsClass) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
        } elseif ($user->role === 'student') {
            if (!self::canStudentAccessRollCall($user, $rollCall)) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
        }

        $validated = $request->validate([
            'student_ids' => 'required|array',
            'student_ids.*' => 'exists:students,id',
            'is_present' => 'required|boolean',
        ]);

        foreach ($validated['student_ids'] as $studentId) {
            $record = RollCallRecord::where('roll_call_id', $rollCall->id)
                ->where('student_id', $studentId)
                ->first();

            if ($record && $record->status !== 'on_leave') {
                $record->update([
                    'status' => $validated['is_present'] ? 'present' : 'pending',
                    'marked_at' => $validated['is_present'] ? now() : null,
                    'marked_by' => $validated['is_present'] ? $user->id : null,
                ]);
            }
        }

        // Update present count
        $presentCount = RollCallRecord::where('roll_call_id', $rollCall->id)
            ->where('status', 'present')
            ->count();
        $rollCall->update(['present_count' => $presentCount]);

        return response()->json(['message' => 'Marked', 'present_count' => $presentCount]);
    }

    /**
     * Complete a roll call (with batch records submission)
     */
    public function complete(Request $request, RollCall $rollCall)
    {
        $user = $request->user();

        if ($rollCall->status !== 'in_progress') {
            return response()->json(['error' => 'Roll call is not in progress'], 400);
        }

        // Verify access
        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $rollCall->class_id)->exists();
            if (!$ownsClass) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
        } elseif ($user->role === 'student') {
            if (!self::canStudentAccessRollCall($user, $rollCall)) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }
        }

        // Validate records if provided (new batch mode)
        $validated = $request->validate([
            'records' => 'nullable|array',
            'records.*.student_id' => 'required_with:records|exists:students,id',
            'records.*.status' => 'required_with:records|in:present,pending,on_leave,absent',
            'records.*.marked_at' => 'nullable|date',
        ]);

        DB::beginTransaction();
        try {
            // If records are provided, update them first (batch mode from client)
            if (!empty($validated['records'])) {
                foreach ($validated['records'] as $recordData) {
                    $record = RollCallRecord::where('roll_call_id', $rollCall->id)
                        ->where('student_id', $recordData['student_id'])
                        ->first();

                    if ($record && $record->status !== 'on_leave') {
                        // Only update if not on_leave (preserve leave status)
                        // Parse marked_at and ensure it's in correct timezone
                        $markedAt = null;
                        if (!empty($recordData['marked_at'])) {
                            $markedAt = Carbon::parse($recordData['marked_at'])->setTimezone('Asia/Shanghai');
                        }
                        $record->update([
                            'status' => $recordData['status'],
                            'marked_at' => $markedAt,
                            'marked_by' => $recordData['status'] === 'present' ? $user->id : null,
                        ]);
                    }
                }
            }

            $type = $rollCall->rollCallType;

            // 实时检查请假状态，若学生有待审批/已批准请假或教师考勤标记则更新为 on_leave，避免误标记为旷课
            foreach ($rollCall->records as $rRecord) {
                $student = $rRecord->student;
                if (!$student) continue;
                $leaveInfo = $this->getStudentLeaveInfo($student, $rollCall->roll_call_time, $type, $rollCall->id);
                if ($leaveInfo && ($rRecord->status !== 'on_leave' || $rRecord->leave_detail !== ($leaveInfo['detail'] ?? null) || $rRecord->leave_status !== ($leaveInfo['status'] ?? null))) {
                    $rRecord->update([
                        'status' => 'on_leave',
                        'leave_type_id' => $leaveInfo['leave_type_id'] ?? null,
                        'leave_detail' => $leaveInfo['detail'] ?? null,
                        'leave_status' => $leaveInfo['status'] ?? null,
                    ]);
                }
            }

            // 为点名期间仍处于待审批（pending_leave）的自主请假记录附加 roll_call_pending 关联，
            // 以便教师批准时转正式请假、驳回时自动转点名旷课并同步回写点名记录。
            $pendingLeaveRollCallRecords = RollCallRecord::where('roll_call_id', $rollCall->id)
                ->where('status', 'on_leave')
                ->where('leave_status', 'pending_leave')
                ->get();
            $rollCallPeriodIdsForPending = $type->period_ids ?? [];
            foreach ($pendingLeaveRollCallRecords as $pendingRcRec) {
                $this->attachPendingRollCallMetadata($rollCall, $type, $pendingRcRec, $rollCallPeriodIdsForPending);
            }

            // Mark all pending as absent
            RollCallRecord::where('roll_call_id', $rollCall->id)
                ->where('status', 'pending')
                ->update(['status' => 'absent']);

            // Write absent records to attendance_records
            $absentRecords = RollCallRecord::where('roll_call_id', $rollCall->id)
                ->where('status', 'absent')
                ->get();

            $type = $rollCall->rollCallType;
            // 解析点名缺勤落库状态与假类ID：单次课程点名若未显式关联请假类型，自动映射至本校旷课类型或对应状态，杜绝 status=leave + leave_type_id=NULL 幽灵记录
            $absentMapping = $this->resolveAbsentAttendanceMapping($rollCall, $type);
            $resolvedAbsentStatus = $absentMapping['status'];
            $resolvedAbsentLeaveTypeId = $absentMapping['leave_type_id'];
            // 使用配置的节次ID数组，如果没有配置则不创建考勤记录
            $periodIds = $type->period_ids ?? [];
            
            foreach ($absentRecords as $record) {
                $student = Student::find($record->student_id);
                
                // 如果配置了节次，为每个节次创建考勤记录
                if (!empty($periodIds)) {
                    foreach ($periodIds as $index => $periodId) {
                        // 若该节次存在待审批或已批准的自主请假，不覆盖，仅附加点名信息待教师决定
                        $existingLeave = AttendanceRecord::withoutGlobalScope('day_attendance')
                            ->where('student_id', $record->student_id)
                            ->where('date', $rollCall->roll_call_time->toDateString())
                            ->where(function ($q) use ($periodId) {
                                $q->where('period_id', $periodId)
                                  ->orWhereNull('period_id');
                            })
                            ->where(function ($q) {
                                $q->where('source_type', 'self_applied')
                                  ->orWhere('source_type', 'leave_request')
                                  ->orWhere('is_self_applied', true);
                            })
                            ->where(function ($q) {
                                $q->whereIn('approval_status', ['pending', 'approved'])
                                  ->orWhereNull('approval_status');
                            })
                            ->first();

                        if ($existingLeave) {
                            // 已有请假记录（待审批或已批准），不覆盖，仅附加点名信息
                            $d = is_array($existingLeave->details) ? $existingLeave->details : (json_decode($existingLeave->details ?? '{}', true) ?? []);
                            if ($existingLeave->approval_status === 'pending') {
                                // 待审批：附加 roll_call_pending 标记，供教师审批时参考
                                $d['roll_call_pending'] = [
                                    'roll_call_type'      => $type->name,
                                    'roll_call_time'      => $rollCall->roll_call_time->copy()->setTimezone('Asia/Shanghai')->format('H:i'),
                                    'roll_call_id'        => $rollCall->id,
                                    'leave_type_id'       => $resolvedAbsentLeaveTypeId,
                                    'original_status'     => $resolvedAbsentStatus,
                                    'roll_call_record_id' => $record->id,
                                    'period_index'        => $index + 1,
                                    'total_periods'       => count($periodIds),
                                ];
                                $existingLeave->update(['details' => $d]);
                            }
                            // 已批准的请假直接跳过，不附加标记也不覆盖
                            continue;
                        }

                        AttendanceRecord::withoutGlobalScope('day_attendance')->updateOrCreate(
                            [
                                'student_id' => $record->student_id,
                                'date' => $rollCall->roll_call_time->toDateString(),
                                'period_id' => $periodId,
                            ],
                            [
                                'school_id' => $rollCall->school_id,
                                'class_id' => $rollCall->class_id,
                                'status' => $resolvedAbsentStatus,
                                'leave_type_id' => $resolvedAbsentLeaveTypeId,
                                'source_type' => 'roll_call',
                                'source_id' => $rollCall->id,
                                'is_self_applied' => false,
                                'approval_status' => null,
                                'details' => [
                                    'roll_call_type' => $type->name,
                                    'roll_call_time' => $rollCall->roll_call_time->setTimezone('Asia/Shanghai')->format('H:i'),
                                    'original_status' => 'absent',
                                    'roll_call_record_id' => $record->id,
                                    'period_index' => $index + 1,
                                    'total_periods' => count($periodIds),
                                ],
                            ]
                        );
                    }
                } else {
                    // 未配置节次时，检查该学生当日是否有任何待审批或已批准的自主请假
                    $existingLeave = AttendanceRecord::withoutGlobalScope('day_attendance')
                        ->where('student_id', $record->student_id)
                        ->where('date', $rollCall->roll_call_time->toDateString())
                        ->where(function ($q) {
                            $q->where('source_type', 'self_applied')
                              ->orWhere('source_type', 'leave_request')
                              ->orWhere('is_self_applied', true);
                        })
                        ->where(function ($q) {
                            $q->whereIn('approval_status', ['pending', 'approved'])
                              ->orWhereNull('approval_status');
                        })
                        ->first();

                    if ($existingLeave) {
                        $d = is_array($existingLeave->details) ? $existingLeave->details : (json_decode($existingLeave->details ?? '{}', true) ?? []);
                        if ($existingLeave->approval_status === 'pending') {
                            // 待审批：附加 roll_call_pending 标记
                            $d['roll_call_pending'] = [
                                'roll_call_type'      => $type->name,
                                'roll_call_time'      => $rollCall->roll_call_time->copy()->setTimezone('Asia/Shanghai')->format('H:i'),
                                'roll_call_id'        => $rollCall->id,
                                'leave_type_id'       => $resolvedAbsentLeaveTypeId,
                                'original_status'     => $resolvedAbsentStatus,
                                'roll_call_record_id' => $record->id,
                            ];
                            $existingLeave->update(['details' => $d]);
                        }
                        // 已批准的请假直接跳过
                    } else {
                        AttendanceRecord::updateOrCreate(
                            [
                                'student_id' => $record->student_id,
                                'date' => $rollCall->roll_call_time->toDateString(),
                                'period_id' => null,
                                'source_type' => 'roll_call',
                                'source_id' => $rollCall->id,
                            ],
                            [
                                'school_id' => $rollCall->school_id,
                                'class_id' => $rollCall->class_id,
                                'status' => $resolvedAbsentStatus,
                                'leave_type_id' => $resolvedAbsentLeaveTypeId,
                                'is_self_applied' => false,
                                'approval_status' => null,
                                'details' => [
                                    'roll_call_type' => $type->name,
                                    'roll_call_time' => $rollCall->roll_call_time->setTimezone('Asia/Shanghai')->format('H:i'),
                                    'original_status' => 'absent',
                                    'roll_call_record_id' => $record->id,
                                ],
                            ]
                        );
                    }
                }
            }

            // Update counts
            $presentCount = RollCallRecord::where('roll_call_id', $rollCall->id)
                ->where('status', 'present')
                ->count();
            $onLeaveCount = RollCallRecord::where('roll_call_id', $rollCall->id)
                ->where('status', 'on_leave')
                ->count();

            $rollCall->update([
                'status' => 'completed',
                'present_count' => $presentCount,
                'on_leave_count' => $onLeaveCount,
                'completed_at' => now(),
            ]);

            DB::commit();

            // Send one aggregated parent notification per absent student for this roll call
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('app_notifications')) {
                    $rollCallRecords = AttendanceRecord::withoutGlobalScope('day_attendance')
                        ->where('source_type', 'roll_call')
                        ->where('source_id', $rollCall->id)
                        ->with(['student.user', 'leaveType'])
                        ->get()
                        ->groupBy('student_id');

                    if ($rollCallRecords->isNotEmpty()) {
                        $periodMap = collect(json_decode((string) \App\Models\SystemSetting::get('attendance_periods', '[]'), true) ?: [])
                            ->keyBy(fn ($p) => (int) ($p['id'] ?? 0));
                        $mobilePush = app(\App\Services\MobilePushService::class);

                        foreach ($rollCallRecords as $studentRecords) {
                            $primaryRecord = $studentRecords->first();
                            $periodNames = $studentRecords
                                ->pluck('period_id')
                                ->filter(fn ($id) => $id !== null)
                                ->map(fn ($id) => $periodMap->get((int) $id)['name'] ?? "第{$id}节")
                                ->unique()
                                ->values()
                                ->all();
                            $label = $type->name . (! empty($periodNames) ? ' · ' . implode('、', $periodNames) : '');
                            $mobilePush->notifyParentsAttendanceMarked(
                                $primaryRecord,
                                $label,
                                'roll_call_' . $rollCall->id
                            );
                        }
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('Parent roll call push failed', ['error' => $e->getMessage()]);
            }

            return response()->json($rollCall->fresh()->load(['rollCallType', 'class', 'creator', 'records.student.user', 'records.leaveType']));
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to complete roll call', [
                'roll_call_id' => $rollCall->id,
                'exception' => $e,
            ]);

            return response()->json(['error' => '点名完成失败，请刷新后重试'], 500);
        }
    }


    /**
     * Cancel a roll call (teacher or roll call admin with modify permission)
     */
    public function cancel(Request $request, RollCall $rollCall)
    {
        $user = $request->user();

        // Check permission
        $canCancel = false;
        
        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $rollCall->class_id)->exists();
            if ($ownsClass) {
                $canCancel = true;
            }
        } elseif (in_array($user->role, ['admin', 'system_admin'])) {
            $canCancel = true;
        } elseif ($user->role === 'student' && $user->student && (int) $rollCall->created_by === (int) $user->id) {
            // Student can cancel their own course roll call (class admin) or if they have modify permission
            if (self::canStudentManageOwnCourseRollCall($user, $rollCall)) {
                $canCancel = true;
            } else {
                $admin = RollCallAdmin::where('student_id', $user->student->id)
                    ->where('class_id', $rollCall->class_id)
                    ->where('is_active', true)
                    ->first();
                
                if ($admin && $admin->can_modify_records) {
                    $canCancel = true;
                }
            }
        }

        if (!$canCancel) {
            return response()->json(['error' => '您没有权限取消此点名'], 403);
        }

        if ($rollCall->status !== 'in_progress') {
            return response()->json(['error' => 'Only in-progress roll calls can be cancelled'], 400);
        }

        $rollCall->update(['status' => 'cancelled']);
        
        return response()->json(['message' => 'Cancelled']);
    }

    /**
     * Restore a cancelled roll call (teacher or roll call admin with modify permission)
     */
    public function restore(Request $request, RollCall $rollCall)
    {
        $user = $request->user();

        // Check permission
        $canRestore = false;
        
        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $rollCall->class_id)->exists();
            if ($ownsClass) {
                $canRestore = true;
            }
        } elseif (in_array($user->role, ['admin', 'system_admin', 'department_manager', 'school_admin'])) {
            $canRestore = true;
        } elseif ($user->role === 'student' && $user->student && (int) $rollCall->created_by === (int) $user->id) {
            // Student can restore their own course roll call (class admin) or if they have modify permission
            if (self::canStudentManageOwnCourseRollCall($user, $rollCall)) {
                $canRestore = true;
            } else {
                $admin = RollCallAdmin::where('student_id', $user->student->id)
                    ->where('class_id', $rollCall->class_id)
                    ->where('is_active', true)
                    ->first();
                
                if ($admin && $admin->can_modify_records) {
                    $canRestore = true;
                }
            }
        }

        if (!$canRestore) {
            return response()->json(['error' => '您没有权限恢复此点名'], 403);
        }

        if ($rollCall->status !== 'cancelled') {
            return response()->json(['error' => '只有已取消的点名才能被恢复'], 400);
        }

        $rollCall->update(['status' => 'in_progress']);
        
        return response()->json(['message' => '点名已恢复']);
    }

    /**
     * Update a record after completion (teacher or authorized roll call admin)
     */
    public function updateRecord(Request $request, RollCall $rollCall, RollCallRecord $record)
    {
        $user = $request->user();

        // Check if user has permission to modify records
        $canModify = false;
        $debugInfo = [
            'user_role' => $user->role,
            'user_id' => $user->id,
            'student_id' => $user->student?->id,
            'rollCall_class_id' => $rollCall->class_id,
            'rollCall_type_id' => $rollCall->roll_call_type_id,
        ];
        
        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $rollCall->class_id)->exists();
            if ($ownsClass) {
                $canModify = true;
            }
        } elseif (in_array($user->role, ['admin', 'system_admin'])) {
            $canModify = true;
        } elseif ($user->role === 'student' && $user->student) {
            $admin = RollCallAdmin::where('student_id', $user->student->id)
                ->where('class_id', $rollCall->class_id)
                ->where('is_active', true)
                ->first();

            $debugInfo['is_class_admin'] = (bool) $user->student->is_class_admin;
            $debugInfo['admin_found'] = $admin ? true : false;
            $debugInfo['admin_can_modify'] = $admin?->can_modify_records;
            $debugInfo['admin_type_ids'] = $admin?->roll_call_type_ids;

            $canModify = self::canStudentModifyRollCallRecords($user, $rollCall, $admin);
        }

        \Log::info('updateRecord permission check', $debugInfo + ['canModify' => $canModify]);

        if (!$canModify) {
            return response()->json(['error' => '您没有修改点名记录的权限', 'debug' => $debugInfo], 403);
        }

        if ((int) $record->roll_call_id !== (int) $rollCall->id) {
            return response()->json(['error' => '点名记录不属于当前点名'], 404);
        }

        // 学生点名员/班级学生管理员严禁覆盖已有正式或待审批请假，但允许调整迟到/早退记录
        if ($user->role === 'student' && self::isRollCallRecordLockedForStudent($record)) {
            return response()->json(['error' => '该学生已有请假记录，点名员与学生管理员不可修改'], 403);
        }

        $validated = $request->validate([
            'status' => 'required|in:present,absent,on_leave,late,early_leave',
            'leave_type_id' => 'nullable|integer|exists:leave_types,id',
        ]);

        $targetStatus = $validated['status'];
        $requestedLeaveTypeId = isset($validated['leave_type_id']) ? (int) $validated['leave_type_id'] : null;

        $rollCall->loadMissing('rollCallType');
        $type = $rollCall->rollCallType;
        $periodIds = array_values(array_filter(
            array_map('intval', $type?->period_ids ?? []),
            fn ($pid) => $pid > 0
        ));
        $rollCallTimeLocal = $rollCall->roll_call_time->copy()->setTimezone('Asia/Shanghai');
        $rollCallDate = $rollCallTimeLocal->toDateString();
        $rollCallTimeLabel = $rollCallTimeLocal->format('H:i');

        $resolvedLeaveType = null;
        if (in_array($targetStatus, ['late', 'early_leave'], true)) {
            if ($requestedLeaveTypeId !== null) {
                $resolvedLeaveType = LeaveType::where('id', $requestedLeaveTypeId)
                    ->where('school_id', $rollCall->school_id)
                    ->first();
                if (!$resolvedLeaveType) {
                    return response()->json(['error' => '所选考勤类型无效或不属于当前学校'], 422);
                }
            } else {
                $resolvedLeaveType = LeaveType::where('school_id', $rollCall->school_id)
                    ->where('slug', $targetStatus)
                    ->first();
            }
        } elseif ($targetStatus === 'on_leave') {
            if ($requestedLeaveTypeId !== null) {
                $resolvedLeaveType = LeaveType::where('id', $requestedLeaveTypeId)
                    ->where('school_id', $rollCall->school_id)
                    ->first();
                if (!$resolvedLeaveType) {
                    return response()->json(['error' => '所选请假类型无效或不属于当前学校'], 422);
                }
            } else {
                if ($record->leave_type_id) {
                    $existingType = LeaveType::where('id', $record->leave_type_id)
                        ->where('school_id', $rollCall->school_id)
                        ->first();
                    if ($existingType && !in_array($existingType->slug, ['absent', 'late', 'early_leave'], true)) {
                        $resolvedLeaveType = $existingType;
                    }
                }
                if (!$resolvedLeaveType) {
                    $resolvedLeaveType = LeaveType::where('school_id', $rollCall->school_id)
                        ->where('is_active', true)
                        ->whereNotIn('slug', ['absent', 'late', 'early_leave'])
                        ->orderBy('id')
                        ->first();
                }
            }
        }

        DB::beginTransaction();
        try {
            if ($targetStatus === 'present') {
                if ($rollCall->status === 'completed') {
                    $this->cleanupRollCallAttendanceRecords($rollCall, (int) $record->student_id, $rollCallDate, $periodIds, true);
                }

                $record->update([
                    'status' => 'present',
                    'leave_type_id' => null,
                    'leave_detail' => null,
                    'leave_status' => 'manual_override',
                    'marked_at' => now(),
                    'marked_by' => $user->id,
                ]);
            } elseif ($targetStatus === 'absent') {
                if ($rollCall->status === 'completed') {
                    $this->cleanupRollCallAttendanceRecords($rollCall, (int) $record->student_id, $rollCallDate, $periodIds, false);
                    $absentMapping = $this->resolveAbsentAttendanceMapping($rollCall, $type);
                    $resolvedAbsentStatus = $absentMapping['status'];
                    $resolvedAbsentLeaveTypeId = $absentMapping['leave_type_id'];

                    // 如果配置了节次，为每个节次创建考勤记录
                    if (!empty($periodIds)) {
                        foreach ($periodIds as $index => $periodId) {
                            // 若该节次存在待审批或已批准的自主请假，不覆盖，仅附加点名信息待教师决定
                            $existingLeave = AttendanceRecord::withoutGlobalScope('day_attendance')
                                ->where('student_id', $record->student_id)
                                ->whereDate('date', $rollCallDate)
                                ->where(function ($q) use ($periodId) {
                                    $q->where('period_id', $periodId)
                                      ->orWhereNull('period_id');
                                })
                                ->where(function ($q) {
                                    $q->where('source_type', 'self_applied')
                                      ->orWhere('source_type', 'leave_request')
                                      ->orWhere('is_self_applied', true);
                                })
                                ->where(function ($q) {
                                    $q->whereIn('approval_status', ['pending', 'approved'])
                                      ->orWhereNull('approval_status');
                                })
                                ->first();

                            if ($existingLeave) {
                                $d = is_array($existingLeave->details) ? $existingLeave->details : (json_decode($existingLeave->details ?? '{}', true) ?? []);
                                if ($existingLeave->approval_status === 'pending') {
                                    $d['roll_call_pending'] = [
                                        'roll_call_type'      => $type?->name ?? '点名',
                                        'roll_call_time'      => $rollCallTimeLabel,
                                        'roll_call_id'        => $rollCall->id,
                                        'leave_type_id'       => $resolvedAbsentLeaveTypeId,
                                        'original_status'     => $resolvedAbsentStatus,
                                        'roll_call_record_id' => $record->id,
                                        'period_index'        => $index + 1,
                                        'total_periods'       => count($periodIds),
                                    ];
                                    $existingLeave->update(['details' => $d]);
                                }
                                continue;
                            }

                            AttendanceRecord::withoutGlobalScope('day_attendance')->updateOrCreate(
                                [
                                    'student_id' => $record->student_id,
                                    'date' => $rollCallDate,
                                    'period_id' => $periodId,
                                ],
                                [
                                    'school_id' => $rollCall->school_id,
                                    'class_id' => $rollCall->class_id,
                                    'status' => $resolvedAbsentStatus,
                                    'leave_type_id' => $resolvedAbsentLeaveTypeId,
                                    'source_type' => 'roll_call',
                                    'source_id' => $rollCall->id,
                                    'is_self_applied' => false,
                                    'approval_status' => null,
                                    'scene' => 'regular',
                                    'counts_in_day_stats' => true,
                                    'details' => [
                                        'roll_call_type' => $type?->name ?? '点名',
                                        'roll_call_time' => $rollCallTimeLabel,
                                        'original_status' => 'absent',
                                        'roll_call_record_id' => $record->id,
                                        'period_index' => $index + 1,
                                        'total_periods' => count($periodIds),
                                    ],
                                ]
                            );
                        }
                    } else {
                        // 未配置节次时，检查该学生当日是否有任何待审批或已批准的自主请假
                        $existingLeave = AttendanceRecord::withoutGlobalScope('day_attendance')
                            ->where('student_id', $record->student_id)
                            ->whereDate('date', $rollCallDate)
                            ->where(function ($q) {
                                $q->where('source_type', 'self_applied')
                                  ->orWhere('source_type', 'leave_request')
                                  ->orWhere('is_self_applied', true);
                            })
                            ->where(function ($q) {
                                $q->whereIn('approval_status', ['pending', 'approved'])
                                  ->orWhereNull('approval_status');
                            })
                            ->first();

                        if ($existingLeave) {
                            $d = is_array($existingLeave->details) ? $existingLeave->details : (json_decode($existingLeave->details ?? '{}', true) ?? []);
                            if ($existingLeave->approval_status === 'pending') {
                                $d['roll_call_pending'] = [
                                    'roll_call_type'      => $type?->name ?? '点名',
                                    'roll_call_time'      => $rollCallTimeLabel,
                                    'roll_call_id'        => $rollCall->id,
                                    'leave_type_id'       => $resolvedAbsentLeaveTypeId,
                                    'original_status'     => $resolvedAbsentStatus,
                                    'roll_call_record_id' => $record->id,
                                ];
                                $existingLeave->update(['details' => $d]);
                            }
                        } else {
                            AttendanceRecord::withoutGlobalScope('day_attendance')->updateOrCreate(
                                [
                                    'student_id' => $record->student_id,
                                    'date' => $rollCallDate,
                                    'period_id' => null,
                                    'source_type' => 'roll_call',
                                    'source_id' => $rollCall->id,
                                ],
                                [
                                    'school_id' => $rollCall->school_id,
                                    'class_id' => $rollCall->class_id,
                                    'status' => $resolvedAbsentStatus,
                                    'leave_type_id' => $resolvedAbsentLeaveTypeId,
                                    'is_self_applied' => false,
                                    'approval_status' => null,
                                    'scene' => 'regular',
                                    'counts_in_day_stats' => true,
                                    'details' => [
                                        'roll_call_type' => $type?->name ?? '点名',
                                        'roll_call_time' => $rollCallTimeLabel,
                                        'original_status' => 'absent',
                                        'roll_call_record_id' => $record->id,
                                    ],
                                ]
                            );
                        }
                    }
                }

                $record->update([
                    'status' => 'absent',
                    'leave_type_id' => null,
                    'leave_detail' => null,
                    'leave_status' => 'manual_override',
                    'marked_at' => null,
                    'marked_by' => $user->id,
                ]);
            } else {
                // targetStatus === 'on_leave' | 'late' | 'early_leave'
                $isExplicitLateOrEarly = in_array($targetStatus, ['late', 'early_leave'], true);
                $periodNameMap = $this->resolveRollCallPeriodNameMap($periodIds, $type);
                $periodNames = array_values($periodNameMap);
                $periodLabel = !empty($periodNames)
                    ? implode('、', $periodNames)
                    : (trim(str_replace('点名', '', $type?->name ?? '')) ?: ($type?->name ?? '点名'));
                $fallbackStatusName = match ($targetStatus) {
                    'late' => '迟到',
                    'early_leave' => '早退',
                    default => '请假',
                };
                $leaveTypeName = $resolvedLeaveType?->name ?? $fallbackStatusName;
                $leaveDetail = $leaveTypeName . '(' . $periodLabel . ')';
                $leaveStatusValue = $isExplicitLateOrEarly ? $targetStatus : 'manual_on_leave';
                $finalLeaveTypeId = $resolvedLeaveType?->id;

                if ($rollCall->status === 'completed') {
                    $this->cleanupRollCallAttendanceRecords($rollCall, (int) $record->student_id, $rollCallDate, $periodIds, false);

                    $student = Student::find($record->student_id);
                    $existingLeaveInfo = (!$isExplicitLateOrEarly && $requestedLeaveTypeId === null && $student)
                        ? $this->getStudentLeaveInfo($student, $rollCall->roll_call_time, $type, $rollCall->id)
                        : null;

                    if ($existingLeaveInfo) {
                        $finalLeaveTypeId = $existingLeaveInfo['leave_type_id'] ?? $finalLeaveTypeId;
                        $leaveDetail = $existingLeaveInfo['detail'] ?? $leaveDetail;
                        $leaveStatusValue = $existingLeaveInfo['status'] ?? 'leave';
                    } else {
                        $attendanceStatus = $isExplicitLateOrEarly
                            ? $targetStatus
                            : (($resolvedLeaveType && in_array($resolvedLeaveType->slug, ['absent', 'late', 'early_leave'], true))
                                ? $resolvedLeaveType->slug
                                : 'leave');

                        if (!empty($periodIds)) {
                            foreach ($periodIds as $periodId) {
                                $singlePeriodName = $periodNameMap[$periodId] ?? $periodLabel;
                                AttendanceRecord::withoutGlobalScope('day_attendance')->updateOrCreate(
                                    [
                                        'student_id' => $record->student_id,
                                        'date' => $rollCallDate,
                                        'period_id' => $periodId,
                                    ],
                                    [
                                        'school_id' => $rollCall->school_id,
                                        'class_id' => $rollCall->class_id,
                                        'status' => $attendanceStatus,
                                        'leave_type_id' => $finalLeaveTypeId,
                                        'source_type' => 'manual',
                                        'source_id' => null,
                                        'is_self_applied' => false,
                                        'approval_status' => 'approved',
                                        'approver_id' => $user->id,
                                        'approved_at' => now(),
                                        'scene' => 'regular',
                                        'counts_in_day_stats' => true,
                                        'period_name_snapshot' => $singlePeriodName,
                                        'details' => [
                                            'period_ids' => $periodIds,
                                            'period_names' => $periodNames,
                                            'display_label' => $periodLabel,
                                            'roll_call_type' => $type?->name ?? '点名',
                                            'roll_call_time' => $rollCallTimeLabel,
                                            'from_roll_call_id' => $rollCall->id,
                                            'from_roll_call_record_id' => $record->id,
                                        ],
                                    ]
                                );
                            }
                        } else {
                            AttendanceRecord::withoutGlobalScope('day_attendance')->create([
                                'student_id' => $record->student_id,
                                'date' => $rollCallDate,
                                'period_id' => null,
                                'school_id' => $rollCall->school_id,
                                'class_id' => $rollCall->class_id,
                                'status' => $attendanceStatus,
                                'leave_type_id' => $finalLeaveTypeId,
                                'source_type' => 'manual',
                                'source_id' => null,
                                'is_self_applied' => false,
                                'approval_status' => 'approved',
                                'approver_id' => $user->id,
                                'approved_at' => now(),
                                'scene' => 'regular',
                                'counts_in_day_stats' => true,
                                'period_name_snapshot' => $periodLabel,
                                'details' => [
                                    'period_names' => [$periodLabel],
                                    'display_label' => $periodLabel,
                                    'roll_call_type' => $type?->name ?? '点名',
                                    'roll_call_time' => $rollCallTimeLabel,
                                    'from_roll_call_id' => $rollCall->id,
                                    'from_roll_call_record_id' => $record->id,
                                ],
                            ]);
                        }
                        $leaveStatusValue = $attendanceStatus;
                    }
                }

                $record->update([
                    'status' => 'on_leave',
                    'leave_type_id' => $finalLeaveTypeId,
                    'leave_detail' => $leaveDetail,
                    'leave_status' => $leaveStatusValue,
                    'marked_at' => null,
                    'marked_by' => $user->id,
                ]);
            }

            // Recalculate counts
            $presentCount = RollCallRecord::where('roll_call_id', $rollCall->id)
                ->where('status', 'present')
                ->count();
            $onLeaveCount = RollCallRecord::where('roll_call_id', $rollCall->id)
                ->where('status', 'on_leave')
                ->count();

            $rollCall->update([
                'present_count' => $presentCount,
                'on_leave_count' => $onLeaveCount,
            ]);

            DB::commit();

            return response()->json($record->fresh()->load(['student.user', 'leaveType']));
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to update roll call record', [
                'roll_call_id' => $rollCall->id,
                'record_id' => $record->id,
                'status' => $targetStatus,
                'exception' => $e,
            ]);

            return response()->json(['error' => '更新点名记录失败，请重试'], 500);
        }
    }

    /**
     * Resolve whether a roll call record should be mutated when syncing against attendance_records in show().
     *
     * Rules:
     * 1. If leaveInfo exists:
     *    - Respect explicit manual_override from updateRecord unless attendance_records was updated strictly later.
     *    - Otherwise sync to on_leave when status/type/detail/leave_status differ.
     * 2. If leaveInfo is null:
     *    - Preserve manual_on_leave records (e.g. non-completed roll calls or fallback manual leave).
     *    - Otherwise restore on_leave back to pending (if in_progress & never marked) or present.
     */
    public static function resolveSyncedRecordMutation(
        RollCallRecord $record,
        string $rollCallStatus,
        ?array $leaveInfo
    ): ?array {
        if ($leaveInfo !== null) {
            if ($record->leave_status === 'manual_override') {
                $leaveUpdatedAt = $leaveInfo['updated_at'] ?? null;
                $recordUpdatedAt = $record->updated_at;

                if (!$leaveUpdatedAt || !$recordUpdatedAt) {
                    return null;
                }

                $leaveTime = $leaveUpdatedAt instanceof \DateTimeInterface
                    ? Carbon::instance($leaveUpdatedAt)
                    : Carbon::parse($leaveUpdatedAt);
                $recordTime = $recordUpdatedAt instanceof \DateTimeInterface
                    ? Carbon::instance($recordUpdatedAt)
                    : Carbon::parse($recordUpdatedAt);

                if (!$leaveTime->gt($recordTime)) {
                    return null;
                }
            }

            $newDetail = $leaveInfo['detail'] ?? null;
            $newLeaveTypeId = isset($leaveInfo['leave_type_id']) ? (int) $leaveInfo['leave_type_id'] : null;
            $newLeaveStatus = $leaveInfo['status'] ?? null;
            $currentLeaveTypeId = $record->leave_type_id !== null ? (int) $record->leave_type_id : null;

            if (
                $record->status !== 'on_leave'
                || $record->leave_detail !== $newDetail
                || $currentLeaveTypeId !== $newLeaveTypeId
                || $record->leave_status !== $newLeaveStatus
            ) {
                return [
                    'status' => 'on_leave',
                    'leave_type_id' => $newLeaveTypeId,
                    'leave_detail' => $newDetail,
                    'leave_status' => $newLeaveStatus,
                ];
            }

            return null;
        }

        if ($record->status === 'on_leave') {
            if ($record->leave_status === 'manual_on_leave') {
                return null;
            }

            if ($rollCallStatus === 'in_progress' && $record->marked_at === null) {
                $restoredStatus = 'pending';
            } elseif ($record->leave_status === 'pending_leave' && $record->marked_at === null) {
                // 待审批补请假被驳回/撤回且学生从未打过到场卡时，已完成点名应兜底回退为缺勤而非已到
                $restoredStatus = 'absent';
            } else {
                $restoredStatus = 'present';
            }

            return [
                'status' => $restoredStatus,
                'leave_type_id' => null,
                'leave_detail' => null,
                'leave_status' => null,
            ];
        }

        return null;
    }

    /**
     * Determine whether an attendance record should be removed when updating a roll call record.
     */
    public static function shouldDeleteAttendanceOnRollCallUpdate(
        AttendanceRecord $attendance,
        int $rollCallId,
        array $rollCallPeriodIds,
        bool $alsoDeleteExclusiveManual
    ): bool {
        if ($attendance->source_type === 'roll_call' && (int) $attendance->source_id === $rollCallId) {
            return true;
        }

        $details = is_array($attendance->details)
            ? $attendance->details
            : (json_decode($attendance->details ?? '{}', true) ?? []);

        if (isset($details['from_roll_call_id']) && (int) $details['from_roll_call_id'] === $rollCallId) {
            return true;
        }

        if (!$alsoDeleteExclusiveManual || empty($rollCallPeriodIds)) {
            return false;
        }

        if ($attendance->is_self_applied || !in_array($attendance->source_type, ['manual', 'manual_bulk'], true)) {
            return false;
        }

        if (!empty($details['time_slot_id']) || !empty($details['option'])) {
            return false;
        }

        $periodId = $attendance->period_id !== null ? (int) $attendance->period_id : null;
        if ($periodId === null || !in_array($periodId, $rollCallPeriodIds, true)) {
            return false;
        }

        $recordPeriodIds = [];
        if (!empty($details['period_ids']) && is_array($details['period_ids'])) {
            $recordPeriodIds = array_map('intval', $details['period_ids']);
        } elseif (!empty($details['periods']) && is_array($details['periods'])) {
            $recordPeriodIds = array_map('intval', $details['periods']);
        }

        if (!empty($recordPeriodIds)) {
            $outsidePeriods = array_diff($recordPeriodIds, $rollCallPeriodIds);
            if (!empty($outsidePeriods)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Cleanup attendance records previously generated by this roll call (and optionally exclusive single-period manual records).
     */
    private function cleanupRollCallAttendanceRecords(
        RollCall $rollCall,
        int $studentId,
        string $rollCallDate,
        array $rollCallPeriodIds,
        bool $alsoDeleteExclusiveManual
    ): void {
        $records = AttendanceRecord::withoutGlobalScope('day_attendance')
            ->where('student_id', $studentId)
            ->whereDate('date', $rollCallDate)
            ->get();

        foreach ($records as $att) {
            if (self::shouldDeleteAttendanceOnRollCallUpdate($att, (int) $rollCall->id, $rollCallPeriodIds, $alsoDeleteExclusiveManual)) {
                $att->delete();
            }
        }
    }

    /**
     * Resolve human-readable period name map [periodId => periodName] for a roll call type.
     */
    private function resolveRollCallPeriodNameMap(array $periodIds, ?RollCallType $type): array
    {
        if (empty($periodIds)) {
            return [];
        }

        $periodsJson = \App\Models\SystemSetting::where('key', 'attendance_periods')->value('value');
        $periodsConfig = $periodsJson ? json_decode($periodsJson, true) : [];
        $configMap = [];
        if (is_array($periodsConfig)) {
            foreach ($periodsConfig as $period) {
                if (isset($period['id'])) {
                    $configMap[(int) $period['id']] = $period['name'] ?? '';
                }
            }
        }

        $fallbackLabel = trim(str_replace('点名', '', $type?->name ?? '')) ?: ($type?->name ?? '点名');
        $result = [];
        foreach ($periodIds as $pid) {
            $name = $configMap[(int) $pid] ?? '';
            $result[(int) $pid] = $name !== '' ? $name : $fallbackLabel;
        }

        return $result;
    }

    /**
     * Delete a roll call and related records (teacher or roll call admin with modify permission)
     */
    public function destroy(Request $request, RollCall $rollCall)
    {
        $user = $request->user();

        // Check permission: teacher owns class, admin, or roll call admin with modify permission
        $canDelete = false;
        
        if ($user->role === 'teacher') {
            $ownsClass = $user->teacherClasses()->where('id', $rollCall->class_id)->exists();
            if ($ownsClass) {
                $canDelete = true;
            }
        } elseif (in_array($user->role, ['admin', 'system_admin'])) {
            $canDelete = true;
        } elseif ($user->role === 'student' && $user->student && (int) $rollCall->created_by === (int) $user->id) {
            if (self::canStudentManageOwnCourseRollCall($user, $rollCall)) {
                $canDelete = true;
            } else {
                // Student can delete their own roll call if they're an active roll call admin
                $admin = RollCallAdmin::where('student_id', $user->student->id)
                    ->where('class_id', $rollCall->class_id)
                    ->where('is_active', true)
                    ->first();
                
                if ($admin) {
                    $canDelete = true;
                }
            }
        }

        if (!$canDelete) {
            return response()->json(['error' => '您没有权限删除此点名'], 403);
        }

        DB::beginTransaction();
        try {
            // Delete related attendance records created by this roll call (both absent and roll-call-marked leave)
            AttendanceRecord::withoutGlobalScope('day_attendance')
                ->where('source_type', 'roll_call')
                ->where('source_id', $rollCall->id)
                ->delete();

            $rollCallDate = $rollCall->roll_call_time->copy()->setTimezone('Asia/Shanghai')->toDateString();
            $dayRecords = AttendanceRecord::withoutGlobalScope('day_attendance')
                ->where('class_id', $rollCall->class_id)
                ->whereDate('date', $rollCallDate)
                ->get();
            foreach ($dayRecords as $att) {
                $details = is_array($att->details) ? $att->details : (json_decode($att->details ?? '{}', true) ?? []);
                if (isset($details['from_roll_call_id']) && (int) $details['from_roll_call_id'] === (int) $rollCall->id) {
                    $att->delete();
                }
            }

            // Delete roll call records
            RollCallRecord::where('roll_call_id', $rollCall->id)->delete();

            // Delete roll call itself
            $rollCall->delete();

            DB::commit();

            return response()->json(['message' => 'Roll call deleted successfully']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Get student attendance info for roll call
     * 
     * Checks if the student already has an attendance record that covers any of the 
     * periods associated with the current roll call type.
     * 
     * For late/early_leave: requires exact period match
     * For absent/leave/excused: uses period intersection (any overlap counts)
     */
    private function getStudentLeaveInfo(
        Student $student,
        Carbon $rollCallTime,
        ?RollCallType $rollCallType = null,
        ?int $rollCallId = null
    ): ?array {
        // Get the period IDs for this roll call type
        $rollCallPeriodIds = $rollCallType?->period_ids ?? [];
        $rollCallPeriodIdsInt = !empty($rollCallPeriodIds) ? array_map('intval', $rollCallPeriodIds) : [];
        $rollCallDate = $rollCallTime->copy()->setTimezone('Asia/Shanghai')->toDateString();

        // Find all non-present attendance records for this date (exclude roll_call source to avoid duplicates)
        $attendanceRecords = AttendanceRecord::where('student_id', $student->id)
            ->whereDate('date', $rollCallDate)
            ->whereIn('status', ['leave', 'excused', 'absent', 'late', 'early_leave'])
            ->where(function ($q) {
                $q->whereNull('source_type')
                  ->orWhere('source_type', '!=', 'roll_call');
            })
            ->where(function ($q) {
                // Include approved leaves, teacher-marked records (null), and student pending applications (exclude rejected)
                $q->whereIn('status', ['absent', 'late', 'early_leave'])
                  ->orWhere(function ($q2) {
                      $q2->whereIn('status', ['leave', 'excused'])
                         ->where(function ($q3) {
                             $q3->whereIn('approval_status', ['approved', 'pending'])
                                ->orWhereNull('approval_status');
                         });
                  });
            })
            ->with('leaveType')
            // 优先匹配已批准或教师标记的记录，其次匹配待审批申请（同类按最新更新时间倒序）
            ->orderByRaw("CASE WHEN approval_status = 'pending' THEN 1 ELSE 0 END ASC")
            ->orderByDesc('updated_at')
            ->get();

        $rollCallTypeName = $rollCallType?->name ?? '';

        foreach ($attendanceRecords as $record) {
            $details = is_array($record->details) ? $record->details : (json_decode($record->details ?? '{}', true) ?? []);
            $status = $record->status;
            $isPendingApproval = $record->approval_status === 'pending';
            $effectiveLeaveStatus = $isPendingApproval ? 'pending_leave' : $status;
            
            // Get type name based on status
            $typeName = $record->leaveType?->name ?? match($status) {
                'absent' => '旷课',
                'late' => '迟到',
                'early_leave' => '早退',
                default => '请假',
            };
            $inputConfig = $record->leaveType?->input_config ?? [];
            
            // Get the period IDs from the record
            // Priority: details.periods/period_ids (full list) > record.period_id (single)
            $recordPeriodIds = [];
            
            // Check if details has period_ids array (time slot selection)
            if (!empty($details['period_ids']) && is_array($details['period_ids'])) {
                $recordPeriodIds = array_map('intval', $details['period_ids']);
            }
            // Check if details has periods array (旷课等)
            elseif (!empty($details['periods']) && is_array($details['periods'])) {
                $recordPeriodIds = array_map('intval', $details['periods']);
            }
            // Fallback: Check if record has period_id (single period)
            elseif ($record->period_id) {
                $recordPeriodIds = [(int)$record->period_id];
            }
            
            // Get display label for this record
            $displayLabel = $this->getLeaveDisplayLabel($record, $details, $inputConfig);
            $buildResult = fn (string $labelOverride) => [
                'leave_type_id' => $record->leave_type_id,
                'detail' => $this->buildRollCallLeaveDetail($record, $typeName, $labelOverride, $details, $isPendingApproval),
                'status' => $effectiveLeaveStatus,
                'updated_at' => $record->updated_at,
            ];

            // 若该考勤记录是在某场点名详情页直接改请假生成的，优先按 from_roll_call_id 精确归属，防止无节次点名间互相串扰
            $fromRollCallId = isset($details['from_roll_call_id']) ? (int) $details['from_roll_call_id'] : null;
            if ($fromRollCallId !== null && $rollCallId !== null) {
                if ($fromRollCallId === $rollCallId) {
                    return $buildResult($displayLabel);
                }
                if (empty($recordPeriodIds)) {
                    continue;
                }
            }
            
            // Different matching logic based on status
            if (in_array($status, ['late', 'early_leave'])) {
                // Late/Early Leave: require period match
                
                // Case 1: Both have period_ids - use intersection
                if (!empty($rollCallPeriodIdsInt) && !empty($recordPeriodIds)) {
                    $intersection = array_intersect($recordPeriodIds, $rollCallPeriodIdsInt);
                    if (!empty($intersection)) {
                        return $buildResult($displayLabel);
                    }
                    continue; // No intersection, skip
                }
                
                // Case 2: Roll call has no period_ids but record has period_ids
                // Use name-based matching (similar to absent/leave logic)
                if (empty($rollCallPeriodIdsInt) && !empty($recordPeriodIds)) {
                    // 获取节次名称：优先从 details 读取，否则从 SystemSetting 查询
                    $recordPeriodNames = $details['period_names'] ?? [];
                    if (empty($recordPeriodNames)) {
                        // 从 SystemSetting 查询节次名称
                        $periodsJson = \App\Models\SystemSetting::where('key', 'attendance_periods')->value('value');
                        $periodsConfig = $periodsJson ? json_decode($periodsJson, true) : [];
                        foreach ($recordPeriodIds as $pid) {
                            foreach ($periodsConfig as $period) {
                                if (isset($period['id']) && (int)$period['id'] === (int)$pid) {
                                    $recordPeriodNames[] = $period['name'] ?? '';
                                    break;
                                }
                            }
                        }
                    }
                    
                    if (!empty($recordPeriodNames)) {
                        $hasMatch = false;
                        foreach ($recordPeriodNames as $periodName) {
                            // 模糊匹配：去掉"操"字和"点名"
                            $normalizedPeriodName = str_replace('操', '', $periodName);
                            $normalizedRollCallName = str_replace(['点名', '操'], '', $rollCallTypeName);
                            
                            if ($normalizedPeriodName === $normalizedRollCallName ||
                                str_contains($rollCallTypeName, $periodName) ||
                                str_contains($periodName, $normalizedRollCallName)) {
                                $hasMatch = true;
                                break;
                            }
                        }
                        
                        if ($hasMatch) {
                            return $buildResult($displayLabel);
                        }
                    }
                    continue; // No name match, skip
                }
                
                // No match - skip this record
                continue;
            }
            
            // For absent/leave/excused: use period intersection (any overlap counts)
            if (!empty($rollCallPeriodIdsInt) && !empty($recordPeriodIds)) {
                $intersection = array_intersect($recordPeriodIds, $rollCallPeriodIdsInt);
                
                if (!empty($intersection)) {
                    // Record covers at least one period of this roll call
                    return $buildResult($displayLabel);
                }
                // No intersection - this record doesn't cover the roll call periods
                continue;
            }
            
            // 当记录有具体节次但点名类型没有配置节次时
            // 需要检查记录的节次名称是否与点名类型名称匹配
            if (!empty($recordPeriodIds) && empty($rollCallPeriodIdsInt)) {
                // 获取记录的节次名称
                $recordPeriodNames = $details['period_names'] ?? [];
                
                // 检查节次名称是否与点名类型匹配
                // 例如：记录是"早读+早操"，点名类型是"晚操"，则不匹配
                $hasMatch = false;
                foreach ($recordPeriodNames as $periodName) {
                    // 去掉"操"字进行模糊匹配，如"早操" -> "早", "晚操" -> "晚"
                    $normalizedPeriodName = str_replace('操', '', $periodName);
                    $normalizedRollCallName = str_replace(['点名', '操'], '', $rollCallTypeName);
                    
                    if ($normalizedPeriodName === $normalizedRollCallName ||
                        str_contains($rollCallTypeName, $periodName) ||
                        str_contains($periodName, $normalizedRollCallName)) {
                        $hasMatch = true;
                        break;
                    }
                }
                
                if ($hasMatch) {
                    return $buildResult($displayLabel);
                }
                
                // 节次名称与点名类型不匹配，跳过此记录
                continue;
            }
            
            // Format 1: Check for "option" field (e.g., {"option": "evening_exercise"})
            // This is used by leave types with duration_select input (like 生理假)
            $optionKey = $details['option'] ?? null;
            if ($optionKey && is_string($optionKey)) {
                $optionLabel = $details['option_label'] ?? null;
                
                // Fallback: Find the label for this option from input_config (for old records)
                if (!$optionLabel) {
                    $options = $inputConfig['options'] ?? [];
                    foreach ($options as $opt) {
                        if (($opt['key'] ?? '') === $optionKey) {
                            $optionLabel = $opt['label'] ?? $optionKey;
                            break;
                        }
                    }
                }
                
                $optionLabel = $optionLabel ?: $optionKey;
                
                // Check if this option matches the current roll call type
                $normalizedOptionLabel = str_replace('操', '', $optionLabel);
                $normalizedRollCallTypeName = str_replace(['点名', '操'], '', $rollCallTypeName);
                
                if ($normalizedOptionLabel === $normalizedRollCallTypeName || 
                    str_contains($rollCallTypeName, $optionLabel)) {
                    return $buildResult($optionLabel);
                }
                // Option doesn't match current roll call type - skip this record
                continue;
            }
            
            // Format 2: time_slot_id - check if time slot's periods overlap with roll call
            $timeSlotId = $details['time_slot_id'] ?? null;
            if ($timeSlotId) {
                $timeSlot = TimeSlot::find($timeSlotId);
                if ($timeSlot) {
                    $timeSlotPeriodIds = array_map('intval', $timeSlot->period_ids ?? []);
                    
                    // If roll call has periods, check intersection
                    if (!empty($rollCallPeriodIdsInt)) {
                        $intersection = array_intersect($timeSlotPeriodIds, $rollCallPeriodIdsInt);
                        
                        if (!empty($intersection)) {
                            return $buildResult($timeSlot->name);
                        }
                    } else {
                        // No roll call periods configured, use time-based check
                        $rollCallTimeOnly = $rollCallTime->copy()->setTimezone('Asia/Shanghai')->format('H:i:s');
                        $start = $timeSlot->time_start;
                        $end = $timeSlot->time_end;

                        if ($rollCallTimeOnly >= $start && $rollCallTimeOnly <= $end) {
                            return $buildResult($timeSlot->name);
                        }
                    }
                    continue;
                }
            }
            
            // Full day record (no specific period or time slot)
            if (empty($recordPeriodIds) && empty($details['option']) && empty($details['time_slot_id'])) {
                return $buildResult($displayLabel);
            }
        }

        return null;
    }

    /**
     * Build a complete human-readable leave summary for roll call cards, including
     * approval status (when pending), period/scope label, and full reason/remark/destination.
     */
    private function buildRollCallLeaveDetail(
        AttendanceRecord $record,
        string $typeName,
        string $scopeLabel,
        array $details,
        bool $isPendingApproval
    ): string {
        $cleanScope = trim($scopeLabel);
        $bracketParts = [];
        if ($isPendingApproval) {
            $bracketParts[] = '待审批';
        }
        if ($cleanScope !== '') {
            $bracketParts[] = $cleanScope;
        }
        $header = !empty($bracketParts)
            ? "{$typeName}(" . implode('·', $bracketParts) . ")"
            : $typeName;

        $remarkCandidates = [
            $details['text'] ?? null,
            $record->reason ?? null,
            $details['reason'] ?? null,
            $record->note ?? null,
            $details['note'] ?? null,
            $record->destination ?? null,
        ];
        $remarkParts = [];
        foreach ($remarkCandidates as $cand) {
            if (!is_string($cand)) {
                continue;
            }
            $val = trim($cand);
            if ($val === '' || $val === $cleanScope || str_contains($header, $val)) {
                continue;
            }
            $alreadyIncluded = false;
            foreach ($remarkParts as $existing) {
                if ($existing === $val || str_contains($existing, $val)) {
                    $alreadyIncluded = true;
                    break;
                }
            }
            if (!$alreadyIncluded) {
                $remarkParts[] = $val;
            }
        }

        $full = !empty($remarkParts)
            ? $header . ' - ' . implode(' · ', $remarkParts)
            : $header;

        return mb_strimwidth($full, 0, 240, '…', 'UTF-8');
    }

    /**
     * Resolve the attendance_records (status, leave_type_id) written when a roll-call student is absent.
     * Prevents ghost records (status='leave', leave_type_id=NULL) on one-off course roll calls without an explicit leave_type_id.
     */
    private function resolveAbsentAttendanceMapping(RollCall $rollCall, ?RollCallType $type): array
    {
        $resolvedStatus = 'leave';
        $resolvedLeaveTypeId = $type?->leave_type_id ? (int) $type->leave_type_id : null;

        if (!$resolvedLeaveTypeId) {
            $targetAbsent = $type?->absent_status ?: 'absent';
            if ($targetAbsent === 'absent') {
                $fallbackAbsentTypeId = LeaveType::where('school_id', $rollCall->school_id)
                    ->where('slug', 'absent')
                    ->value('id');
                if ($fallbackAbsentTypeId) {
                    $resolvedLeaveTypeId = (int) $fallbackAbsentTypeId;
                    $resolvedStatus = 'leave';
                } else {
                    $resolvedStatus = 'absent';
                }
            } elseif (in_array($targetAbsent, ['late', 'early_leave'], true)) {
                $resolvedStatus = $targetAbsent;
            }
        }

        return [
            'status' => $resolvedStatus,
            'leave_type_id' => $resolvedLeaveTypeId,
        ];
    }

    /**
     * Attach roll_call_pending metadata onto pending self-applied leave records covered by a completed roll call,
     * so teacher approval keeps on_leave and teacher rejection converts both attendance and roll_call record to absent.
     */
    private function attachPendingRollCallMetadata(
        RollCall $rollCall,
        ?RollCallType $type,
        RollCallRecord $record,
        array $periodIds
    ): void {
        $rollCallDate = $rollCall->roll_call_time->copy()->setTimezone('Asia/Shanghai')->toDateString();
        $rollCallTimeLabel = $rollCall->roll_call_time->copy()->setTimezone('Asia/Shanghai')->format('H:i');
        $absentMapping = $this->resolveAbsentAttendanceMapping($rollCall, $type);

        if (!empty($periodIds)) {
            foreach ($periodIds as $index => $periodId) {
                $existingLeave = AttendanceRecord::withoutGlobalScope('day_attendance')
                    ->where('student_id', $record->student_id)
                    ->whereDate('date', $rollCallDate)
                    ->where(function ($q) use ($periodId) {
                        $q->where('period_id', $periodId)
                          ->orWhereNull('period_id');
                    })
                    ->where('approval_status', 'pending')
                    ->where(function ($q) {
                        $q->where('source_type', 'self_applied')
                          ->orWhere('source_type', 'leave_request')
                          ->orWhere('is_self_applied', true);
                    })
                    ->first();

                if ($existingLeave) {
                    $d = is_array($existingLeave->details) ? $existingLeave->details : (json_decode($existingLeave->details ?? '{}', true) ?? []);
                    $d['roll_call_pending'] = [
                        'roll_call_type'      => $type?->name ?? '点名',
                        'roll_call_time'      => $rollCallTimeLabel,
                        'roll_call_id'        => $rollCall->id,
                        'leave_type_id'       => $absentMapping['leave_type_id'],
                        'original_status'     => $absentMapping['status'],
                        'roll_call_record_id' => $record->id,
                        'period_index'        => $index + 1,
                        'total_periods'       => count($periodIds),
                    ];
                    $existingLeave->update(['details' => $d]);
                }
            }
        } else {
            $existingLeave = AttendanceRecord::withoutGlobalScope('day_attendance')
                ->where('student_id', $record->student_id)
                ->whereDate('date', $rollCallDate)
                ->where('approval_status', 'pending')
                ->where(function ($q) {
                    $q->where('source_type', 'self_applied')
                      ->orWhere('source_type', 'leave_request')
                      ->orWhere('is_self_applied', true);
                })
                ->first();

            if ($existingLeave) {
                $d = is_array($existingLeave->details) ? $existingLeave->details : (json_decode($existingLeave->details ?? '{}', true) ?? []);
                $d['roll_call_pending'] = [
                    'roll_call_type'      => $type?->name ?? '点名',
                    'roll_call_time'      => $rollCallTimeLabel,
                    'roll_call_id'        => $rollCall->id,
                    'leave_type_id'       => $absentMapping['leave_type_id'],
                    'original_status'     => $absentMapping['status'],
                    'roll_call_record_id' => $record->id,
                ];
                $existingLeave->update(['details' => $d]);
            }
        }
    }
    
    /**
     * Get display label for a leave record
     */
    private function getLeaveDisplayLabel($record, $details, $inputConfig): string
    {
        // Priority 1: display_label from details
        if (!empty($details['display_label'])) {
            return $details['display_label'];
        }
        
        // Priority 2: text field (for text input types like "其他")
        if (!empty($details['text'])) {
            $textLabel = $details['text'];
            // If period_names exist, append them
            if (!empty($details['period_names']) && is_array($details['period_names'])) {
                $textLabel .= '-' . implode('、', $details['period_names']);
            }
            return $textLabel;
        }
        
        // Priority 3: explicit period_names from details (preferred over stale time_slot_name)
        if (!empty($details['period_names']) && is_array($details['period_names'])) {
            $cleanNames = array_values(array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : '', $details['period_names'])));
            if (!empty($cleanNames)) {
                return implode('、', $cleanNames);
            }
        }
        
        // Priority 4: option_label from details
        if (!empty($details['option_label'])) {
            return $details['option_label'];
        }
        
        // Priority 5: time_slot_name from details
        if (!empty($details['time_slot_name'])) {
            return $details['time_slot_name'];
        }
        
        // Priority 6: Look up option in input_config
        $optionKey = $details['option'] ?? null;
        if ($optionKey && is_string($optionKey)) {
            $options = $inputConfig['options'] ?? [];
            foreach ($options as $opt) {
                if (($opt['key'] ?? '') === $optionKey) {
                    return $opt['label'] ?? $optionKey;
                }
            }
            return $optionKey;
        }
        
        // Priority 7: Look up period names from period IDs using SystemSetting
        $periodIds = $details['period_ids'] ?? $details['periods'] ?? [];
        if (!empty($periodIds) && is_array($periodIds)) {
            // Get attendance_periods from SystemSetting
            $periodsJson = \App\Models\SystemSetting::where('key', 'attendance_periods')->value('value');
            $periodsConfig = $periodsJson ? json_decode($periodsJson, true) : [];
            
            if (!empty($periodsConfig)) {
                $periodNames = [];
                foreach ($periodIds as $pid) {
                    foreach ($periodsConfig as $period) {
                        if (isset($period['id']) && (int)$period['id'] === (int)$pid) {
                            $periodNames[] = $period['name'] ?? '';
                            break;
                        }
                    }
                }
                if (!empty($periodNames)) {
                    return implode('、', array_filter($periodNames));
                }
            }
        }
        
        // Default
        return '全天';
    }
}
