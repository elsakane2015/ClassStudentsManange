<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\RollCall;
use App\Models\RollCallRecord;
use App\Models\TimeSlot;
use Illuminate\Support\Collection;

class RollCallAttendanceSyncService
{
    /**
     * Build roll_call_pending metadata from an existing roll-call absence attendance record,
     * so converting a roll-call absence into a self-applied makeup leave preserves rollback info on rejection.
     */
    public static function buildRollCallPendingPayloadFromAttendance(AttendanceRecord $rollCallAttendance): array
    {
        $details = is_array($rollCallAttendance->details)
            ? $rollCallAttendance->details
            : (json_decode($rollCallAttendance->details ?? '{}', true) ?? []);

        $payload = [
            'roll_call_type'      => $details['roll_call_type'] ?? '点名',
            'roll_call_time'      => $details['roll_call_time'] ?? '',
            'roll_call_id'        => $rollCallAttendance->source_id ? (int) $rollCallAttendance->source_id : null,
            'leave_type_id'       => $rollCallAttendance->leave_type_id ? (int) $rollCallAttendance->leave_type_id : null,
            'roll_call_record_id' => isset($details['roll_call_record_id']) ? (int) $details['roll_call_record_id'] : null,
            'original_status'     => $rollCallAttendance->status ?: ($details['original_status'] ?? 'leave'),
        ];

        if (isset($details['period_index'])) {
            $payload['period_index'] = (int) $details['period_index'];
            $payload['total_periods'] = (int) ($details['total_periods'] ?? 1);
        }

        return $payload;
    }

    /**
     * Build the AttendanceRecord update payload to restore a pending self-applied leave
     * back to its original roll-call absence record (on rejection, student cancel, or edit).
     */
    public static function buildRestoredRollCallAttendanceUpdate(array $rcp, array $extra = []): array
    {
        $rollCallDetails = [
            'roll_call_type'      => $rcp['roll_call_type'] ?? '点名',
            'roll_call_time'      => $rcp['roll_call_time'] ?? '',
            'original_status'     => 'absent',
            'roll_call_record_id' => $rcp['roll_call_record_id'] ?? null,
        ];
        if (isset($rcp['period_index'])) {
            $rollCallDetails['period_index'] = (int) $rcp['period_index'];
            $rollCallDetails['total_periods'] = (int) ($rcp['total_periods'] ?? 1);
        }

        return array_merge([
            'source_type'     => 'roll_call',
            'source_id'       => $rcp['roll_call_id'] ?? null,
            'is_self_applied' => false,
            'approval_status' => null,
            'leave_type_id'   => $rcp['leave_type_id'] ?? null,
            'status'          => $rcp['original_status'] ?? 'leave',
            'details'         => $rollCallDetails,
        ], $extra);
    }

    /**
     * Format human-readable leave detail for roll-call cards.
     * Prioritizes explicit display_label / period_names over stale time_slot_name.
     */
    public static function formatLeaveDetail(
        AttendanceRecord $record,
        array $details,
        bool $isPendingApproval = false
    ): string {
        $periodNames = !empty($details['period_names']) && is_array($details['period_names'])
            ? array_values(array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : '', $details['period_names'])))
            : [];
        $periodNamesLabel = !empty($periodNames) ? implode('、', $periodNames) : null;

        $optionLabel = null;
        foreach ([
            $details['display_label'] ?? null,
            $periodNamesLabel,
            $details['option_label'] ?? null,
            $details['time_slot_name'] ?? null,
            $details['option'] ?? null,
        ] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $optionLabel = trim($candidate);
                break;
            }
        }

        $record->loadMissing('leaveType');
        $leaveTypeName = $record->leaveType?->name ?? '请假';
        $bracketParts = [];
        if ($isPendingApproval) {
            $bracketParts[] = '待审批';
        }
        if ($optionLabel !== null && $optionLabel !== '') {
            $bracketParts[] = $optionLabel;
        }
        $header = !empty($bracketParts)
            ? "{$leaveTypeName}(" . implode('·', $bracketParts) . ")"
            : $leaveTypeName;

        $remarkParts = [];
        foreach ([$details['text'] ?? null, $record->reason ?? null, $details['reason'] ?? null, $record->note ?? null, $details['note'] ?? null] as $cand) {
            if (!is_string($cand)) {
                continue;
            }
            $val = trim($cand);
            if ($val === '' || $val === $optionLabel || str_contains($header, $val) || in_array($val, $remarkParts, true)) {
                continue;
            }
            $remarkParts[] = $val;
        }

        $full = !empty($remarkParts) ? $header . ' - ' . implode(' · ', $remarkParts) : $header;

        return mb_strimwidth($full, 0, 240, '…', 'UTF-8');
    }

    /**
     * Immediately reflect a newly submitted (pending) student makeup leave onto overlapping
     * in-progress or completed roll-call records so absences turn into pending leave right away.
     */
    public function syncPendingLeaveToRollCalls(AttendanceRecord $record, ?array $rollCallPending = null): void
    {
        $details = is_array($record->details)
            ? $record->details
            : (json_decode($record->details ?? '{}', true) ?? []);
        $periodIds = $this->resolvePeriodIds($record, $details);
        $isFullDay = in_array($details['option'] ?? null, ['全天', 'full_day'], true);

        $rollCallRecordIds = collect();
        $rollCallPending = $rollCallPending ?? ($details['roll_call_pending'] ?? null);
        if (!empty($rollCallPending['roll_call_record_id'])) {
            $rollCallRecordIds->push((int) $rollCallPending['roll_call_record_id']);
        }

        $rollCallRecordIds = $rollCallRecordIds
            ->merge($this->findOverlappingRollCallRecordIds($record, $periodIds, $isFullDay))
            ->filter()
            ->unique()
            ->values();

        if ($rollCallRecordIds->isEmpty()) {
            return;
        }

        $leaveDetail = self::formatLeaveDetail($record, $details, true);

        // 仅更新缺勤、待点名或同样处于待审批状态的点名记录，不覆盖已经正式批准的请假记录
        RollCallRecord::whereIn('id', $rollCallRecordIds)
            ->where(function ($q) {
                $q->whereIn('status', ['absent', 'pending'])
                    ->orWhere(function ($q2) {
                        $q2->where('status', 'on_leave')
                            ->where('leave_status', 'pending_leave');
                    });
            })
            ->update([
                'status'        => 'on_leave',
                'leave_type_id' => $record->leave_type_id,
                'leave_detail'  => $leaveDetail,
                'leave_status'  => 'pending_leave',
            ]);

        $rollCallIds = RollCallRecord::whereIn('id', $rollCallRecordIds)
            ->pluck('roll_call_id')
            ->unique();

        foreach ($rollCallIds as $rollCallId) {
            $this->recalculateCounts((int) $rollCallId);
        }
    }

    /**
     * Revert pending_leave roll-call records back to absent/pending when a student's makeup leave is rejected
     * and no other active leave covers that roll call.
     */
    public function revertPendingLeaveOnRejection(
        AttendanceRecord $record,
        ?array $rollCallPending = null,
        ?array $originalDetails = null
    ): void {
        $details = $originalDetails ?? (
            is_array($record->details)
                ? $record->details
                : (json_decode($record->details ?? '{}', true) ?? [])
        );
        $periodIds = $this->resolvePeriodIds($record, $details);
        $isFullDay = in_array($details['option'] ?? null, ['全天', 'full_day'], true);

        $rollCallRecordIds = collect();
        $rollCallPending = $rollCallPending ?? ($details['roll_call_pending'] ?? null);
        if (!empty($rollCallPending['roll_call_record_id'])) {
            $rollCallRecordIds->push((int) $rollCallPending['roll_call_record_id']);
        }

        $rollCallRecordIds = $rollCallRecordIds
            ->merge($this->findOverlappingRollCallRecordIds($record, $periodIds, $isFullDay))
            ->filter()
            ->unique()
            ->values();

        if ($rollCallRecordIds->isEmpty()) {
            return;
        }

        $candidates = RollCallRecord::with('rollCall')
            ->whereIn('id', $rollCallRecordIds)
            ->where('status', 'on_leave')
            ->where('leave_status', 'pending_leave')
            ->get();

        $affectedRollCallIds = collect();
        foreach ($candidates as $rcRec) {
            $rcStatus = $rcRec->rollCall?->status ?? 'completed';
            $revertedStatus = ($rcStatus === 'in_progress' && $rcRec->marked_at === null)
                ? 'pending'
                : 'absent';

            $rcRec->update([
                'status'        => $revertedStatus,
                'leave_type_id' => null,
                'leave_detail'  => null,
                'leave_status'  => null,
            ]);
            $affectedRollCallIds->push((int) $rcRec->roll_call_id);
        }

        foreach ($affectedRollCallIds->unique() as $rollCallId) {
            $this->recalculateCounts((int) $rollCallId);
        }
    }

    /**
     * Replace overlapping roll-call absences with an approved/manual leave record.
     */
    public function replaceAbsenceWithLeave(AttendanceRecord $record, ?array $rollCallPending = null): void
    {
        $details = is_array($record->details)
            ? $record->details
            : (json_decode($record->details ?? '{}', true) ?? []);
        $periodIds = $this->resolvePeriodIds($record, $details);
        $isFullDay = in_array($details['option'] ?? null, ['全天', 'full_day'], true);
        $rollCallRecordIds = collect();

        $rollCallPending = $rollCallPending ?? ($details['roll_call_pending'] ?? null);
        if (!empty($rollCallPending['roll_call_record_id'])) {
            $rollCallRecordIds->push((int) $rollCallPending['roll_call_record_id']);
        }

        $attendanceQuery = AttendanceRecord::withoutGlobalScope('day_attendance')
            ->where('student_id', $record->student_id)
            ->whereDate('date', $record->date)
            ->where('source_type', 'roll_call')
            ->where('id', '!=', $record->id)
            ->where(function ($query) {
                $query->whereNull('approval_status')
                    ->orWhere('is_self_applied', false);
            });

        if (!empty($periodIds)) {
            $attendanceQuery->whereIn('period_id', $periodIds);
        } elseif (!$isFullDay) {
            $attendanceQuery->whereNull('period_id');
        }

        $rollCallAttendanceRecords = $attendanceQuery->get();
        foreach ($rollCallAttendanceRecords as $rollCallAttendance) {
            $rollCallDetails = is_array($rollCallAttendance->details)
                ? $rollCallAttendance->details
                : (json_decode($rollCallAttendance->details ?? '{}', true) ?? []);

            if (!empty($rollCallDetails['roll_call_record_id'])) {
                $rollCallRecordIds->push((int) $rollCallDetails['roll_call_record_id']);
            }
        }

        if ($rollCallAttendanceRecords->isNotEmpty()) {
            AttendanceRecord::withoutGlobalScope('day_attendance')
                ->whereIn('id', $rollCallAttendanceRecords->pluck('id'))
                ->delete();
        }

        // 始终合并扫描同日同节次所有点名（含进行中与已完成），避免找到某 1 条关联后遗漏同日其他重叠点名
        $rollCallRecordIds = $rollCallRecordIds
            ->merge($this->findOverlappingRollCallRecordIds($record, $periodIds, $isFullDay))
            ->filter()
            ->unique()
            ->values();

        if ($rollCallRecordIds->isEmpty()) {
            return;
        }

        $leaveDetail = self::formatLeaveDetail($record, $details, false);

        RollCallRecord::whereIn('id', $rollCallRecordIds)
            ->whereIn('status', ['absent', 'pending', 'on_leave'])
            ->update([
                'status'        => 'on_leave',
                'leave_type_id' => $record->leave_type_id,
                'leave_detail'  => $leaveDetail,
                'leave_status'  => 'approved',
            ]);

        $rollCallIds = RollCallRecord::whereIn('id', $rollCallRecordIds)
            ->pluck('roll_call_id')
            ->unique();

        foreach ($rollCallIds as $rollCallId) {
            $this->recalculateCounts((int) $rollCallId);
        }
    }

    private function findOverlappingRollCallRecordIds(
        AttendanceRecord $record,
        array $periodIds,
        bool $isFullDay
    ): Collection {
        $classId = $record->class_id ?: $record->student?->class_id;
        if (!$classId) {
            return collect();
        }

        $candidateRollCalls = RollCall::where('class_id', $classId)
            ->whereDate('roll_call_time', $record->date)
            ->whereIn('status', ['in_progress', 'completed'])
            ->with('rollCallType')
            ->get();

        $matchedIds = collect();
        foreach ($candidateRollCalls as $rollCall) {
            $rollCallPeriodIds = array_map('intval', $rollCall->rollCallType?->period_ids ?? []);
            $overlaps = $isFullDay
                || empty($periodIds)
                || empty($rollCallPeriodIds)
                || !empty(array_intersect($periodIds, $rollCallPeriodIds));

            if (!$overlaps) {
                continue;
            }

            $matchingRecordId = RollCallRecord::where('roll_call_id', $rollCall->id)
                ->where('student_id', $record->student_id)
                ->whereIn('status', ['absent', 'pending', 'on_leave'])
                ->value('id');
            if ($matchingRecordId) {
                $matchedIds->push((int) $matchingRecordId);
            }
        }

        return $matchedIds;
    }

    private function resolvePeriodIds(AttendanceRecord $record, array $details): array
    {
        if ($record->period_id !== null) {
            return [(int) $record->period_id];
        }

        if (!empty($details['period_ids']) && is_array($details['period_ids'])) {
            return array_values(array_unique(array_map('intval', $details['period_ids'])));
        }

        $timeSlotId = $details['time_slot_id'] ?? null;
        if (!$timeSlotId && !empty($details['option']) && preg_match('/^time_slot_(\d+)$/', $details['option'], $matches)) {
            $timeSlotId = (int) $matches[1];
        }

        if ($timeSlotId) {
            $timeSlot = TimeSlot::find($timeSlotId);
            if ($timeSlot) {
                return array_values(array_unique(array_map('intval', $timeSlot->period_ids ?? [])));
            }
        }

        // 兜底历史失效时段选项（例如 time_slot_6 对应 label「早读」）：从 leaveType.input_config.options 反查节次
        $optionKey = isset($details['option']) && is_string($details['option']) ? trim($details['option']) : '';
        if ($optionKey !== '') {
            $record->loadMissing('leaveType');
            $config = $record->leaveType?->input_config;
            if (is_string($config)) {
                $config = json_decode($config, true) ?: [];
            }
            $options = is_array($config) ? ($config['options'] ?? []) : [];
            $optionLabel = null;
            foreach ($options as $opt) {
                if (is_array($opt) && (string) ($opt['key'] ?? '') === $optionKey) {
                    $lbl = trim((string) ($opt['label'] ?? ''));
                    if ($lbl !== '') {
                        $optionLabel = $lbl;
                    }
                    break;
                }
            }
            if ($optionLabel !== null) {
                $periodsJson = \App\Models\SystemSetting::where('key', 'attendance_periods')->value('value');
                $periodsConfig = $periodsJson ? (json_decode($periodsJson, true) ?: []) : [];
                foreach ($periodsConfig as $p) {
                    if (is_array($p) && trim((string) ($p['name'] ?? '')) === $optionLabel && isset($p['id'])) {
                        return [(int) $p['id']];
                    }
                }
            }
        }

        return [];
    }

    private function recalculateCounts(int $rollCallId): void
    {
        RollCall::where('id', $rollCallId)->update([
            'present_count' => RollCallRecord::where('roll_call_id', $rollCallId)
                ->where('status', 'present')
                ->count(),
            'on_leave_count' => RollCallRecord::where('roll_call_id', $rollCallId)
                ->where('status', 'on_leave')
                ->count(),
        ]);
    }
}
