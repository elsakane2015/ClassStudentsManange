<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\LeaveRequestController;
use App\Http\Controllers\Api\RollCallController;
use App\Http\Controllers\Api\RollCallTypeController;
use App\Models\AttendanceRecord;
use App\Models\LeaveType;
use App\Models\RollCall;
use App\Models\RollCallAdmin;
use App\Models\RollCallRecord;
use App\Models\RollCallType;
use App\Services\RollCallAttendanceSyncService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class RollCallSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        date_default_timezone_set('Asia/Shanghai');
    }

    private function makeRollCallRecord(array $attributes): RollCallRecord
    {
        $record = new RollCallRecord();
        $record->setDateFormat('Y-m-d H:i:s');
        $record->setRawAttributes($attributes, true);
        return $record;
    }

    public function test_manual_override_present_is_not_reverted_by_older_leave_record(): void
    {
        $record = $this->makeRollCallRecord([
            'status' => 'present',
            'leave_type_id' => null,
            'leave_detail' => null,
            'leave_status' => 'manual_override',
            'marked_at' => '2026-11-22 19:50:00',
            'updated_at' => '2026-11-22 19:50:00',
        ]);

        $olderLeaveInfo = [
            'leave_type_id' => 2,
            'detail' => '病假(全天)',
            'status' => 'leave',
            'updated_at' => Carbon::parse('2026-11-20 08:00:00', 'Asia/Shanghai'),
        ];

        $mutation = RollCallController::resolveSyncedRecordMutation($record, 'completed', $olderLeaveInfo);

        $this->assertNull($mutation);
    }

    public function test_manual_override_absent_is_not_reverted_by_same_second_or_older_leave_record(): void
    {
        $record = $this->makeRollCallRecord([
            'status' => 'absent',
            'leave_type_id' => null,
            'leave_detail' => null,
            'leave_status' => 'manual_override',
            'marked_at' => null,
            'updated_at' => '2026-11-22 19:51:00',
        ]);

        $leaveInfo = [
            'leave_type_id' => 3,
            'detail' => '事假(早操)',
            'status' => 'leave',
            'updated_at' => Carbon::parse('2026-11-22 19:51:00', 'Asia/Shanghai'),
        ];

        $this->assertNull(RollCallController::resolveSyncedRecordMutation($record, 'completed', $leaveInfo));
    }

    public function test_newer_attendance_record_after_manual_override_still_syncs_to_on_leave(): void
    {
        $record = $this->makeRollCallRecord([
            'status' => 'present',
            'leave_type_id' => null,
            'leave_detail' => null,
            'leave_status' => 'manual_override',
            'marked_at' => '2026-11-22 19:50:00',
            'updated_at' => '2026-11-22 19:50:00',
        ]);

        $newerLeaveInfo = [
            'leave_type_id' => 2,
            'detail' => '病假(早操)',
            'status' => 'leave',
            'updated_at' => Carbon::parse('2026-11-22 19:55:00', 'Asia/Shanghai'),
        ];

        $mutation = RollCallController::resolveSyncedRecordMutation($record, 'completed', $newerLeaveInfo);

        $this->assertSame([
            'status' => 'on_leave',
            'leave_type_id' => 2,
            'leave_detail' => '病假(早操)',
            'leave_status' => 'leave',
        ], $mutation);
    }

    public function test_manual_on_leave_fallback_is_not_reverted_when_no_attendance_record_exists(): void
    {
        $record = new RollCallRecord([
            'status' => 'on_leave',
            'leave_type_id' => 2,
            'leave_detail' => '病假(早操)',
            'leave_status' => 'manual_on_leave',
        ]);

        $this->assertNull(RollCallController::resolveSyncedRecordMutation($record, 'completed', null));
    }

    public function test_synced_on_leave_without_changes_returns_null(): void
    {
        $record = new RollCallRecord([
            'status' => 'on_leave',
            'leave_type_id' => 2,
            'leave_detail' => '病假(早操)',
            'leave_status' => 'leave',
        ]);

        $leaveInfo = [
            'leave_type_id' => 2,
            'detail' => '病假(早操)',
            'status' => 'leave',
            'updated_at' => Carbon::parse('2026-11-22 19:52:00', 'Asia/Shanghai'),
        ];

        $this->assertNull(RollCallController::resolveSyncedRecordMutation($record, 'completed', $leaveInfo));
    }

    public function test_revoked_leave_restores_completed_record_to_present_and_in_progress_unmarked_to_pending(): void
    {
        $completedRecord = new RollCallRecord([
            'status' => 'on_leave',
            'leave_type_id' => 2,
            'leave_detail' => '病假(早操)',
            'leave_status' => 'leave',
            'marked_at' => null,
        ]);

        $this->assertSame([
            'status' => 'present',
            'leave_type_id' => null,
            'leave_detail' => null,
            'leave_status' => null,
        ], RollCallController::resolveSyncedRecordMutation($completedRecord, 'completed', null));

        $inProgressRecord = new RollCallRecord([
            'status' => 'on_leave',
            'leave_type_id' => 2,
            'leave_detail' => '病假(早操)',
            'leave_status' => 'leave',
            'marked_at' => null,
        ]);

        $this->assertSame([
            'status' => 'pending',
            'leave_type_id' => null,
            'leave_detail' => null,
            'leave_status' => null,
        ], RollCallController::resolveSyncedRecordMutation($inProgressRecord, 'in_progress', null));
    }

    public function test_attendance_cleanup_rules_preserve_multi_period_and_self_applied_leaves(): void
    {
        $rollCallId = 88;
        $rollCallPeriods = [2]; // 早操

        // 1. 本次点名产生的旷课记录：必须删除
        $ownRollCallRecord = new AttendanceRecord([
            'source_type' => 'roll_call',
            'source_id' => 88,
            'period_id' => 2,
        ]);
        $this->assertTrue(RollCallController::shouldDeleteAttendanceOnRollCallUpdate($ownRollCallRecord, $rollCallId, $rollCallPeriods, false));

        // 2. 其他点名产生的旷课记录：不能删除
        $otherRollCallRecord = new AttendanceRecord([
            'source_type' => 'roll_call',
            'source_id' => 99,
            'period_id' => 9,
        ]);
        $this->assertFalse(RollCallController::shouldDeleteAttendanceOnRollCallUpdate($otherRollCallRecord, $rollCallId, $rollCallPeriods, true));

        // 3. 本次点名页改请假生成的手动记录：必须删除
        $fromRollCallLeave = new AttendanceRecord([
            'source_type' => 'manual',
            'period_id' => 2,
            'details' => ['from_roll_call_id' => 88, 'period_ids' => [2]],
        ]);
        $this->assertTrue(RollCallController::shouldDeleteAttendanceOnRollCallUpdate($fromRollCallLeave, $rollCallId, $rollCallPeriods, false));

        // 4. 仅针对早操的单节手动记录：改为已到时应同步删除，改为缺勤时留给后续 updateOrCreate
        $exclusiveManual = new AttendanceRecord([
            'source_type' => 'manual',
            'is_self_applied' => false,
            'period_id' => 2,
            'details' => ['period_ids' => [2]],
        ]);
        $this->assertTrue(RollCallController::shouldDeleteAttendanceOnRollCallUpdate($exclusiveManual, $rollCallId, $rollCallPeriods, true));
        $this->assertFalse(RollCallController::shouldDeleteAttendanceOnRollCallUpdate($exclusiveManual, $rollCallId, $rollCallPeriods, false));

        // 5. 跨多节次的手动记录（如早操 + 第1-2节）：绝不误删
        $multiPeriodManual = new AttendanceRecord([
            'source_type' => 'manual',
            'is_self_applied' => false,
            'period_id' => 2,
            'details' => ['period_ids' => [2, 3, 4]],
        ]);
        $this->assertFalse(RollCallController::shouldDeleteAttendanceOnRollCallUpdate($multiPeriodManual, $rollCallId, $rollCallPeriods, true));

        // 6. 学生自主请假 / 请假审批记录：绝不误删
        $selfApplied = new AttendanceRecord([
            'source_type' => 'self_applied',
            'is_self_applied' => true,
            'period_id' => 2,
            'details' => ['period_ids' => [2]],
        ]);
        $this->assertFalse(RollCallController::shouldDeleteAttendanceOnRollCallUpdate($selfApplied, $rollCallId, $rollCallPeriods, true));

        // 7. 全天请假（period_id = null）：绝不误删
        $fullDayManual = new AttendanceRecord([
            'source_type' => 'manual',
            'is_self_applied' => false,
            'period_id' => null,
            'details' => [],
        ]);
        $this->assertFalse(RollCallController::shouldDeleteAttendanceOnRollCallUpdate($fullDayManual, $rollCallId, $rollCallPeriods, true));
    }

    public function test_class_admin_student_can_start_own_class_one_off_course_roll_call_but_regular_roll_call_admin_cannot(): void
    {
        $classAdmin = (object) [
            'id' => 10,
            'role' => 'student',
            'student' => (object) ['id' => 101, 'class_id' => 5, 'is_class_admin' => true],
        ];
        $regularRollCallAdmin = (object) [
            'id' => 11,
            'role' => 'student',
            'student' => (object) ['id' => 102, 'class_id' => 5, 'is_class_admin' => false],
        ];

        // 1. 创建单次课程点名类型权限
        $this->assertTrue(RollCallTypeController::canStudentCreateOneOffCourseType($classAdmin, 5, false));
        $this->assertFalse(RollCallTypeController::canStudentCreateOneOffCourseType($classAdmin, 5, true)); // 严禁新建固定类型
        $this->assertFalse(RollCallTypeController::canStudentCreateOneOffCourseType($classAdmin, 6, false)); // 严禁跨班
        $this->assertFalse(RollCallTypeController::canStudentCreateOneOffCourseType($regularRollCallAdmin, 5, false)); // 普通点名员禁止

        $oneOffType = new RollCallType();
        $oneOffType->setRawAttributes(['id' => 301, 'class_id' => 5, 'is_active' => false], true);

        $otherClassOneOff = new RollCallType();
        $otherClassOneOff->setRawAttributes(['id' => 302, 'class_id' => 6, 'is_active' => false], true);

        $fixedAuthorizedType = new RollCallType();
        $fixedAuthorizedType->setRawAttributes(['id' => 10, 'class_id' => 5, 'is_active' => true], true);

        $fixedUnauthorizedType = new RollCallType();
        $fixedUnauthorizedType->setRawAttributes(['id' => 11, 'class_id' => 5, 'is_active' => true], true);

        $activeAdminRecord = new RollCallAdmin();
        $activeAdminRecord->setRawAttributes([
            'id' => 1,
            'student_id' => 102,
            'class_id' => 5,
            'is_active' => true,
            'roll_call_type_ids' => json_encode([10]),
        ], true);

        // 2. 发起点名权限
        // 班级考勤员（即使不是点名员）：可发起本班单次课程点名，不可跨班，不可发起未授权固定活动
        $this->assertTrue(RollCallController::canStudentStartRollCall($classAdmin, $oneOffType, null));
        $this->assertFalse(RollCallController::canStudentStartRollCall($classAdmin, $otherClassOneOff, null));
        $this->assertFalse(RollCallController::canStudentStartRollCall($classAdmin, $fixedUnauthorizedType, null));

        // 普通点名员：仅可发起授权白名单内的固定活动，严禁发起单次课程点名
        $this->assertTrue(RollCallController::canStudentStartRollCall($regularRollCallAdmin, $fixedAuthorizedType, $activeAdminRecord));
        $this->assertFalse(RollCallController::canStudentStartRollCall($regularRollCallAdmin, $fixedUnauthorizedType, $activeAdminRecord));
        $this->assertFalse(RollCallController::canStudentStartRollCall($regularRollCallAdmin, $oneOffType, $activeAdminRecord));

        // 3. 班级考勤员可管理自己发起的本班单次课程点名，不可管理别人发起的或固定类型点名
        $ownCourseRollCall = new RollCall();
        $ownCourseRollCall->setRawAttributes(['id' => 501, 'class_id' => 5, 'created_by' => 10, 'roll_call_type_id' => 301], true);
        $this->assertTrue(RollCallController::canStudentManageOwnCourseRollCall($classAdmin, $ownCourseRollCall, $oneOffType));
        $this->assertFalse(RollCallController::canStudentManageOwnCourseRollCall($regularRollCallAdmin, $ownCourseRollCall, $oneOffType));
        $this->assertFalse(RollCallController::canStudentManageOwnCourseRollCall($classAdmin, $ownCourseRollCall, $fixedAuthorizedType));

        $teacherCourseRollCall = new RollCall();
        $teacherCourseRollCall->setRawAttributes(['id' => 502, 'class_id' => 5, 'created_by' => 1, 'roll_call_type_id' => 301], true);
        $this->assertFalse(RollCallController::canStudentManageOwnCourseRollCall($classAdmin, $teacherCourseRollCall, $oneOffType));
    }

    public function test_format_leave_detail_prioritizes_display_label_and_period_names_over_stale_time_slot_name(): void
    {
        $sickLeave = new LeaveType();
        $sickLeave->setRawAttributes(['id' => 2, 'name' => '病假', 'slug' => 'sick'], true);

        $record = new AttendanceRecord();
        $record->setRawAttributes([
            'leave_type_id' => 2,
            'reason' => '肚子疼',
        ], true);
        $record->setRelation('leaveType', $sickLeave);

        // 还原真实线上场景：学生请第1节但 details 中残留 time_slot_name = "早操"
        $detailsWithStaleSlot = [
            'display_label' => '第1节',
            'period_names' => ['第1节'],
            'time_slot_name' => '早操',
            'option_label' => '早操',
        ];
        $this->assertSame(
            '病假(第1节) - 肚子疼',
            RollCallAttendanceSyncService::formatLeaveDetail($record, $detailsWithStaleSlot, false)
        );
        $this->assertSame(
            '病假(待审批·第1节) - 肚子疼',
            RollCallAttendanceSyncService::formatLeaveDetail($record, $detailsWithStaleSlot, true)
        );

        // 无 display_label 时优先 period_names 而非残留 time_slot_name
        $detailsWithoutDisplayLabel = [
            'period_names' => ['第1节', '第2节'],
            'time_slot_name' => '早操',
        ];
        $this->assertSame(
            '病假(第1节、第2节) - 肚子疼',
            RollCallAttendanceSyncService::formatLeaveDetail($record, $detailsWithoutDisplayLabel, false)
        );
    }

    public function test_build_roll_call_pending_payload_and_restore_attributes_round_trip(): void
    {
        $rollCallAbsence = new AttendanceRecord();
        $rollCallAbsence->setRawAttributes([
            'source_type' => 'roll_call',
            'source_id' => 313,
            'status' => 'leave',
            'leave_type_id' => 11,
            'details' => json_encode([
                'roll_call_type' => '第1节点名',
                'roll_call_time' => '08:48',
                'original_status' => 'absent',
                'roll_call_record_id' => 11823,
                'period_index' => 1,
                'total_periods' => 1,
            ], JSON_UNESCAPED_UNICODE),
        ], true);

        $rcp = RollCallAttendanceSyncService::buildRollCallPendingPayloadFromAttendance($rollCallAbsence);
        $this->assertSame([
            'roll_call_type' => '第1节点名',
            'roll_call_time' => '08:48',
            'roll_call_id' => 313,
            'leave_type_id' => 11,
            'roll_call_record_id' => 11823,
            'original_status' => 'leave',
            'period_index' => 1,
            'total_periods' => 1,
        ], $rcp);

        $restored = RollCallAttendanceSyncService::buildRestoredRollCallAttendanceUpdate($rcp, [
            'rejection_reason' => '未提交假条证明',
        ]);
        $this->assertSame('roll_call', $restored['source_type']);
        $this->assertSame(313, $restored['source_id']);
        $this->assertFalse($restored['is_self_applied']);
        $this->assertNull($restored['approval_status']);
        $this->assertSame(11, $restored['leave_type_id']);
        $this->assertSame('leave', $restored['status']);
        $this->assertSame('未提交假条证明', $restored['rejection_reason']);
        $this->assertSame(11823, $restored['details']['roll_call_record_id']);
        $this->assertSame(1, $restored['details']['period_index']);
        $this->assertSame(1, $restored['details']['total_periods']);
    }

    public function test_completed_absent_record_syncs_to_pending_leave_and_reverts_to_absent_when_pending_leave_disappears(): void
    {
        $absentRecord = $this->makeRollCallRecord([
            'status' => 'absent',
            'leave_type_id' => null,
            'leave_detail' => null,
            'leave_status' => null,
            'marked_at' => null,
            'updated_at' => '2026-12-16 08:49:48',
        ]);

        $pendingLeaveInfo = [
            'leave_type_id' => 2,
            'detail' => '病假(待审批·第1节) - 肚子疼',
            'status' => 'pending_leave',
            'updated_at' => Carbon::parse('2026-12-16 08:52:00', 'Asia/Shanghai'),
        ];

        $this->assertSame([
            'status' => 'on_leave',
            'leave_type_id' => 2,
            'leave_detail' => '病假(待审批·第1节) - 肚子疼',
            'leave_status' => 'pending_leave',
        ], RollCallController::resolveSyncedRecordMutation($absentRecord, 'completed', $pendingLeaveInfo));

        $pendingOnLeaveCompleted = $this->makeRollCallRecord([
            'status' => 'on_leave',
            'leave_type_id' => 2,
            'leave_detail' => '病假(待审批·第1节) - 肚子疼',
            'leave_status' => 'pending_leave',
            'marked_at' => null,
        ]);

        // 待审批补请假消失（被驳回/删除）且学生从未打卡：已完成点名回退为 absent，进行中点名回退为 pending
        $this->assertSame([
            'status' => 'absent',
            'leave_type_id' => null,
            'leave_detail' => null,
            'leave_status' => null,
        ], RollCallController::resolveSyncedRecordMutation($pendingOnLeaveCompleted, 'completed', null));

        $this->assertSame([
            'status' => 'pending',
            'leave_type_id' => null,
            'leave_detail' => null,
            'leave_status' => null,
        ], RollCallController::resolveSyncedRecordMutation($pendingOnLeaveCompleted, 'in_progress', null));
    }

    public function test_normalize_period_slot_details_clears_stale_morning_exercise_slot_on_custom_period(): void
    {
        // 还原雷珊真实场景：前端默认带了「早操(time_slot_1)」，用户改选自定义「第2节(id=4)」
        $staleInput = [
            'option' => 'time_slot_1',
            'option_label' => '早操',
            'time_slot_id' => 1,
            'time_slot_name' => '早操',
            'display_label' => '早操',
        ];

        $customResult = LeaveRequestController::normalizePeriodSlotDetails(
            $staleInput,
            [4],
            null,
            ['第2节'],
            '第2节'
        );

        $this->assertTrue($customResult['is_custom']);
        $this->assertSame('第2节', $customResult['display_label']);
        $this->assertSame([4], $customResult['period_ids']);
        $this->assertSame(['第2节'], $customResult['period_names']);
        $this->assertSame(1, $customResult['option_periods']);
        $this->assertArrayNotHasKey('time_slot_id', $customResult);
        $this->assertArrayNotHasKey('time_slot_name', $customResult);
        $this->assertArrayNotHasKey('option', $customResult);
        $this->assertArrayNotHasKey('option_label', $customResult);

        // 严格匹配到另一时段（如「上午」[1..5]）时自动更新为正确时段名
        $matchedSlotResult = LeaveRequestController::normalizePeriodSlotDetails(
            $staleInput,
            [1, 2, 3, 4, 5],
            ['id' => 2, 'name' => '上午'],
            ['早读', '早操', '第1节', '第2节', '第3节'],
            '早读、早操、第1-3节'
        );

        $this->assertFalse($matchedSlotResult['is_custom']);
        $this->assertSame(2, $matchedSlotResult['time_slot_id']);
        $this->assertSame('上午', $matchedSlotResult['time_slot_name']);
        $this->assertSame('time_slot_2', $matchedSlotResult['option']);
        $this->assertSame('上午', $matchedSlotResult['option_label']);
        $this->assertSame('上午', $matchedSlotResult['display_label']);
    }

    public function test_roll_call_access_modify_and_late_early_lock_permissions_for_class_admin_and_roll_call_admin(): void
    {
        $classAdmin = (object) [
            'id' => 10,
            'role' => 'student',
            'student' => (object) ['id' => 101, 'class_id' => 5, 'is_class_admin' => true],
        ];
        $regularAdmin = (object) [
            'id' => 11,
            'role' => 'student',
            'student' => (object) ['id' => 102, 'class_id' => 5, 'is_class_admin' => false],
        ];
        $otherClassAdmin = (object) [
            'id' => 12,
            'role' => 'student',
            'student' => (object) ['id' => 103, 'class_id' => 6, 'is_class_admin' => true],
        ];

        $teacherRollCall = new RollCall();
        $teacherRollCall->setRawAttributes(['id' => 601, 'class_id' => 5, 'created_by' => 1, 'roll_call_type_id' => 10], true);

        $regularOwnRollCall = new RollCall();
        $regularOwnRollCall->setRawAttributes(['id' => 602, 'class_id' => 5, 'created_by' => 11, 'roll_call_type_id' => 10], true);

        $regularAdminRecord = new RollCallAdmin();
        $regularAdminRecord->setRawAttributes([
            'id' => 1,
            'student_id' => 102,
            'class_id' => 5,
            'is_active' => true,
            'can_modify_records' => false,
            'roll_call_type_ids' => json_encode([10]),
        ], true);

        // 1. 班级学生管理员可查看并修改本班所有点名（包括班主任或普通点名员发起的点名），严禁跨班
        $this->assertTrue(RollCallController::canStudentAccessRollCall($classAdmin, $teacherRollCall));
        $this->assertTrue(RollCallController::canStudentAccessRollCall($classAdmin, $regularOwnRollCall));
        $this->assertTrue(RollCallController::canStudentModifyRollCallRecords($classAdmin, $teacherRollCall, null));
        $this->assertTrue(RollCallController::canStudentModifyRollCallRecords($classAdmin, $regularOwnRollCall, null));
        $this->assertFalse(RollCallController::canStudentAccessRollCall($otherClassAdmin, $teacherRollCall));
        $this->assertFalse(RollCallController::canStudentModifyRollCallRecords($otherClassAdmin, $teacherRollCall, null));

        // 2. 普通点名员仅可查看并修改自己发起的授权点名，不可查看/修改他人发起的点名
        $this->assertTrue(RollCallController::canStudentAccessRollCall($regularAdmin, $regularOwnRollCall));
        $this->assertTrue(RollCallController::canStudentModifyRollCallRecords($regularAdmin, $regularOwnRollCall, $regularAdminRecord));
        $this->assertFalse(RollCallController::canStudentAccessRollCall($regularAdmin, $teacherRollCall));
        $this->assertFalse(RollCallController::canStudentModifyRollCallRecords($regularAdmin, $teacherRollCall, $regularAdminRecord));

        // 3. 记录锁定规则：正式请假与待审批请假对学生锁定；缺勤、迟到、早退允许再次调整
        $sickType = new LeaveType();
        $sickType->setRawAttributes(['id' => 4, 'name' => '病假', 'slug' => 'sick_leave'], true);
        $lateType = new LeaveType();
        $lateType->setRawAttributes(['id' => 1, 'name' => '迟到', 'slug' => 'late'], true);
        $earlyType = new LeaveType();
        $earlyType->setRawAttributes(['id' => 3, 'name' => '早退', 'slug' => 'early_leave'], true);

        $approvedLeaveRec = $this->makeRollCallRecord(['status' => 'on_leave', 'leave_status' => 'leave']);
        $approvedLeaveRec->setRelation('leaveType', $sickType);
        $this->assertTrue(RollCallController::isRollCallRecordLockedForStudent($approvedLeaveRec));

        $pendingLeaveRec = $this->makeRollCallRecord(['status' => 'on_leave', 'leave_status' => 'pending_leave']);
        $pendingLeaveRec->setRelation('leaveType', $sickType);
        $this->assertTrue(RollCallController::isRollCallRecordLockedForStudent($pendingLeaveRec));

        $lateRec = $this->makeRollCallRecord(['status' => 'on_leave', 'leave_status' => 'late']);
        $lateRec->setRelation('leaveType', $lateType);
        $this->assertFalse(RollCallController::isRollCallRecordLockedForStudent($lateRec));

        $earlyRec = $this->makeRollCallRecord(['status' => 'on_leave', 'leave_status' => 'early_leave']);
        $earlyRec->setRelation('leaveType', $earlyType);
        $this->assertFalse(RollCallController::isRollCallRecordLockedForStudent($earlyRec));

        $absentRec = $this->makeRollCallRecord(['status' => 'absent', 'leave_status' => null]);
        $this->assertFalse(RollCallController::isRollCallRecordLockedForStudent($absentRec));
    }

    public function test_resolve_orphan_time_slot_option_maps_deleted_morning_reading_slot_to_concrete_period(): void
    {
        // 还原崔若涵 2026-12-18 真实场景：time_slot_6 已被删除，但病假 options 仍残留 {"key":"time_slot_6","label":"早读"}
        $leaveTypeOptions = [
            ['key' => 'time_slot_1', 'label' => '早操', 'time_slot_id' => 1],
            ['key' => 'time_slot_6', 'label' => '早读'],
        ];
        $attendancePeriods = [
            ['id' => 1, 'name' => '早读', 'is_active' => true, 'audience_scope' => 'all'],
            ['id' => 2, 'name' => '早操', 'is_active' => true, 'audience_scope' => 'all'],
            ['id' => 10, 'name' => '夜自习', 'is_active' => true, 'audience_scope' => 'boarding'],
        ];
        $activeTimeSlots = [
            ['id' => 1, 'name' => '早操', 'period_ids' => [2]],
            ['id' => 2, 'name' => '上午', 'period_ids' => [1, 2, 3, 4, 5]],
        ];

        $resolved = LeaveRequestController::resolveOrphanOptionPeriodIds(
            'time_slot_6',
            $leaveTypeOptions,
            $attendancePeriods,
            $activeTimeSlots,
            false
        );

        $this->assertSame([1], $resolved['period_ids']);
        $this->assertNull($resolved['matched_slot']);
        $this->assertSame('早读', $resolved['option_label']);

        // 若选项 label 同名对应某个活跃时段（如「上午」），优先匹配时段
        $slotMatched = LeaveRequestController::resolveOrphanOptionPeriodIds(
            'time_slot_99',
            [['key' => 'time_slot_99', 'label' => '上午']],
            $attendancePeriods,
            $activeTimeSlots,
            false
        );
        $this->assertSame([1, 2, 3, 4, 5], $slotMatched['period_ids']);
        $this->assertSame(['id' => 2, 'name' => '上午'], $slotMatched['matched_slot']);

        // 非住宿生严禁命中 boarding 专属节次（夜自习）
        $boardingOnly = LeaveRequestController::resolveOrphanOptionPeriodIds(
            'time_slot_88',
            [['key' => 'time_slot_88', 'label' => '夜自习']],
            $attendancePeriods,
            $activeTimeSlots,
            false
        );
        $this->assertSame([], $boardingOnly['period_ids']);
    }
}
