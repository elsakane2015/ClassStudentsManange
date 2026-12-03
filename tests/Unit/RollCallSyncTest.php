<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\RollCallController;
use App\Http\Controllers\Api\RollCallTypeController;
use App\Models\AttendanceRecord;
use App\Models\RollCall;
use App\Models\RollCallAdmin;
use App\Models\RollCallRecord;
use App\Models\RollCallType;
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
}
