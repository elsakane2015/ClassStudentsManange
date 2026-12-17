package com.litotime.smartcampus.data.model

import com.litotime.smartcampus.core.util.PeriodFormatter
import com.litotime.smartcampus.core.util.SCDateFormatter
import com.litotime.smartcampus.core.util.arrOrEmpty
import com.litotime.smartcampus.core.util.asObjectOrNull
import com.litotime.smartcampus.core.util.boolVal
import com.litotime.smartcampus.core.util.doubleVal
import com.litotime.smartcampus.core.util.intList
import com.litotime.smartcampus.core.util.intOrNull
import com.litotime.smartcampus.core.util.intVal
import com.litotime.smartcampus.core.util.objOrNull
import com.litotime.smartcampus.core.util.str
import com.litotime.smartcampus.core.util.strList
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.intOrNull

// MARK: - User & Notifications

data class DepartmentRef(
    val id: Int,
    val name: String
) {
    companion object {
        fun fromJson(o: JsonObject) = DepartmentRef(
            id = o.intVal("id"),
            name = o.str("name").orEmpty()
        )
    }
}

data class StudentProfile(
    val id: Int,
    val userId: Int?,
    val schoolId: Int?,
    val classId: Int?,
    val studentNo: String?,
    val isClassAdmin: Boolean,
    val isRollCallAdmin: Boolean,
    val isBoarding: Boolean,
    val gender: String?
) {
    companion object {
        fun fromJson(o: JsonObject) = StudentProfile(
            id = o.intVal("id"),
            userId = o.intOrNull("user_id"),
            schoolId = o.intOrNull("school_id"),
            classId = o.intOrNull("class_id"),
            studentNo = o.str("student_no"),
            isClassAdmin = o.boolVal("is_class_admin"),
            isRollCallAdmin = o.boolVal("is_roll_call_admin"),
            isBoarding = o.boolVal("is_boarding"),
            gender = o.str("gender")
        )
    }
}

data class ParentChildSummary(
    val id: Int,
    val name: String,
    val studentNo: String?,
    val gender: String?,
    val isBoarding: Boolean,
    val classId: Int?,
    val className: String?,
    val departmentName: String?,
    val teacherName: String?,
    val isGraduated: Boolean,
    val todayAnomalyCount: Int = 0,
    val pendingLeaveCount: Int = 0
) {
    companion object {
        fun fromJson(o: JsonObject) = ParentChildSummary(
            id = o.intVal("id"),
            name = o.str("name").orEmpty(),
            studentNo = o.str("student_no"),
            gender = o.str("gender"),
            isBoarding = o.boolVal("is_boarding"),
            classId = o.intOrNull("class_id"),
            className = o.str("class_name"),
            departmentName = o.str("department_name"),
            teacherName = o.str("teacher_name"),
            isGraduated = o.boolVal("is_graduated"),
            todayAnomalyCount = o.intVal("today_anomaly_count"),
            pendingLeaveCount = o.intVal("pending_leave_count")
        )
    }
}

data class StudentParentAccount(
    val id: Int,
    val name: String,
    val email: String,
    val role: String,
    val isStaffAccount: Boolean,
    val status: Boolean,
    val childrenCount: Int,
    val deviceCount: Int,
    val pushReady: Boolean,
    val canResetPassword: Boolean
) {
    companion object {
        fun fromJson(o: JsonObject): StudentParentAccount {
            val isStaff = o.boolVal("is_staff_account")
            return StudentParentAccount(
                id = o.intVal("id"),
                name = o.str("name").orEmpty(),
                email = o.str("email").orEmpty(),
                role = o.str("role").orEmpty(),
                isStaffAccount = isStaff,
                status = o.boolVal("status", true),
                childrenCount = o.intVal("children_count", 1),
                deviceCount = o.intVal("device_count"),
                pushReady = o.boolVal("push_ready"),
                canResetPassword = o.boolVal("can_reset_password", !isStaff)
            )
        }
    }
}

data class ParentChildOverview(
    val child: ParentChildSummary,
    val scope: String,
    val stats: StudentStats,
    val pendingRequests: Int,
    val leaveTypes: List<LeaveType>
) {
    companion object {
        fun fromJson(o: JsonObject): ParentChildOverview {
            val statsObj = o.objOrNull("stats") ?: JsonObject(emptyMap())
            return ParentChildOverview(
                child = ParentChildSummary.fromJson(o.objOrNull("child") ?: JsonObject(emptyMap())),
                scope = o.str("scope") ?: "month",
                stats = StudentStats.fromJson(statsObj),
                pendingRequests = statsObj.intVal("pending_requests"),
                leaveTypes = o.arrOrEmpty("leave_types").mapNotNull { it.asObjectOrNull()?.let(LeaveType::fromJson) }
            )
        }
    }
}

data class ParentLeaveRequestItem(
    val id: Int,
    val studentId: Int?,
    val typeName: String,
    val color: String?,
    val dateRangeText: String,
    val periodLabel: String?,
    val eveningStudyLabel: String?,
    val destination: String?,
    val reason: String?,
    val status: String,
    val approverName: String?,
    val approvedAt: String? = null,
    val rejectionReason: String?,
    val createdAt: String? = null
) {
    val statusDisplayText: String
        get() = when (status) {
            "pending" -> "待审批"
            "approved" -> "已通过"
            "rejected" -> "已驳回"
            else -> status
        }

    companion object {
        fun fromJson(o: JsonObject) = ParentLeaveRequestItem(
            id = o.intVal("id"),
            studentId = o.intOrNull("student_id"),
            typeName = o.str("type_name") ?: "请假",
            color = o.str("color"),
            dateRangeText = o.str("date_range_text") ?: o.str("start_date").orEmpty(),
            periodLabel = o.str("period_label"),
            eveningStudyLabel = o.str("evening_study_label"),
            destination = o.str("destination"),
            reason = o.str("reason"),
            status = o.str("approval_status") ?: o.str("status") ?: "approved",
            approverName = o.str("approver_name"),
            approvedAt = o.str("approved_at"),
            rejectionReason = o.str("rejection_reason"),
            createdAt = o.str("created_at")
        )
    }
}

data class ParentRecordItem(
    val id: Int,
    val date: String,
    val scene: String,
    val status: String,
    val typeName: String,
    val color: String?,
    val isSelfApplied: Boolean,
    val sourceType: String?,
    val detailLabel: String?,
    val recordTime: String?,
    val reason: String?,
    val note: String?
) {
    val sourceDisplayText: String
        get() = when {
            isSelfApplied -> "自主申请"
            sourceType == "roll_call" -> "点名标记"
            scene == "evening_study" -> "夜自习"
            else -> "老师标记"
        }

    companion object {
        fun fromJson(o: JsonObject) = ParentRecordItem(
            id = o.intVal("id"),
            date = o.str("date").orEmpty(),
            scene = o.str("scene") ?: "regular",
            status = o.str("status").orEmpty(),
            typeName = o.str("type_name") ?: o.str("status").orEmpty(),
            color = o.str("color"),
            isSelfApplied = o.boolVal("is_self_applied"),
            sourceType = o.str("source_type"),
            detailLabel = o.str("detail_label"),
            recordTime = o.str("record_time"),
            reason = o.str("reason"),
            note = o.str("note")
        )
    }
}

data class User(
    val id: Int,
    val name: String,
    val email: String?,
    val role: String,
    val student: StudentProfile?,
    val dutyDepartments: List<DepartmentRef>,
    val permissions: List<String>,
    val unreadNotificationsCount: Int,
    val parentChildren: List<ParentChildSummary> = emptyList(),
    val hasParentChildren: Boolean = false
) {
    val isParent: Boolean get() = role == "parent"
    val hasLinkedChildren: Boolean get() = hasParentChildren || parentChildren.isNotEmpty()
    val isStudent: Boolean get() = role == "student"
    val isDutyTeacher: Boolean get() = role == "duty_teacher"
    val isAdminTier: Boolean get() = role in setOf("system_admin", "school_admin", "department_manager", "admin", "manager")
    val isTeacherOrAdmin: Boolean get() = role == "teacher" || isAdminTier
    val isClassAdminStudent: Boolean get() = isStudent && (student?.isClassAdmin == true)
    val isRollCallAdminStudent: Boolean get() = isStudent && (student?.isRollCallAdmin == true)
    val canTakeEveningStudy: Boolean
        get() = role in setOf("duty_teacher", "system_admin", "school_admin", "department_manager", "manager") ||
            dutyDepartments.isNotEmpty()

    val roleDisplayName: String
        get() = when (role) {
            "parent" -> "家长"
            "system_admin" -> "系统管理员"
            "school_admin", "admin" -> "校级管理员"
            "department_manager", "manager" -> "院系管理员"
            "duty_teacher" -> "值班教师"
            "teacher" -> "教师"
            "student" -> when {
                isClassAdminStudent && isRollCallAdminStudent -> "学生（班级考勤员 · 点名员）"
                isClassAdminStudent -> "学生（班级考勤员）"
                isRollCallAdminStudent -> "学生（点名员）"
                else -> "学生"
            }
            else -> role
        }

    fun hasPermission(permission: String): Boolean =
        role == "system_admin" || permissions.contains(permission)

    companion object {
        fun fromJson(o: JsonObject): User {
            val children = o.arrOrEmpty("parent_children").mapNotNull { it.asObjectOrNull()?.let(ParentChildSummary::fromJson) }
            return User(
                id = o.intVal("id"),
                name = o.str("name").orEmpty(),
                email = o.str("email"),
                role = o.str("role").orEmpty(),
                student = o.objOrNull("student")?.let { StudentProfile.fromJson(it) },
                dutyDepartments = o.arrOrEmpty("duty_departments").mapNotNull { it.asObjectOrNull()?.let(DepartmentRef::fromJson) },
                permissions = o.strList("permissions"),
                unreadNotificationsCount = o.intVal("unread_notifications_count"),
                parentChildren = children,
                hasParentChildren = o.boolVal("has_parent_children", children.isNotEmpty())
            )
        }
    }
}

data class AppNotificationItem(
    val id: Int,
    val type: String,
    val title: String,
    val body: String,
    val route: String?,
    val studentId: Int?,
    val readAt: String?,
    val createdAt: String?
) {
    val isUnread: Boolean get() = readAt.isNullOrBlank()

    companion object {
        fun fromJson(o: JsonObject): AppNotificationItem {
            val dataObj = o.objOrNull("data")
            return AppNotificationItem(
                id = o.intVal("id"),
                type = o.str("type").orEmpty(),
                title = o.str("title").orEmpty(),
                body = o.str("body").orEmpty(),
                route = dataObj?.str("route"),
                studentId = dataObj?.intOrNull("student_id"),
                readAt = o.str("read_at"),
                createdAt = o.str("created_at")
            )
        }
    }
}

data class NotificationsPage(
    val items: List<AppNotificationItem>,
    val unreadCount: Int
)

data class MobileDeviceItem(
    val id: Int,
    val platform: String,
    val deviceName: String?,
    val osVersion: String?,
    val pushToken: String?,
    val lastActiveAt: String?
) {
    companion object {
        fun fromJson(o: JsonObject) = MobileDeviceItem(
            id = o.intVal("id"),
            platform = o.str("platform").orEmpty(),
            deviceName = o.str("device_name"),
            osVersion = o.str("os_version"),
            pushToken = o.str("push_token"),
            lastActiveAt = o.str("last_active_at")
        )
    }
}

// MARK: - Basic Config & Attendance Models

data class LeaveTypeOption(
    val key: String,
    val label: String
)

data class LeaveType(
    val id: Int,
    val name: String,
    val slug: String,
    val description: String?,
    val inputType: String?,
    val options: List<LeaveTypeOption>,
    val placeholder: String?,
    val isActive: Boolean,
    val studentRequestable: Boolean,
    val genderRestriction: String,
    val color: String,
    val displayUnit: String,
    val countsAsAbsence: Boolean = true,
    val limitDays: Int?,
    val limitTimes: Int?
) {
    /** 映射为后端 /attendance/bulk 所需的 status（对齐 Web AttendanceUpdateModal） */
    val mappedAttendanceStatus: String
        get() = if (slug in setOf("late", "absent", "early_leave")) slug else "leave"

    /** 考勤类型徽标色值（未配置或配置为中性灰时按类型语义给醒目默认色） */
    val resolvedColorKey: String
        get() {
            val neutral = setOf("", "gray", "grey", "slate", "zinc", "neutral", "default")
            val c = color.trim()
            if (c.lowercase() !in neutral && c.lowercase() != "blue") return c
            return when {
                slug == "absent" || name.contains("旷课") || name.contains("缺勤") -> "red"
                slug == "late" || name.contains("迟到") -> "orange"
                slug == "early_leave" || name.contains("早退") -> "orange"
                name.contains("病假") -> "purple"
                name.contains("生理") -> "pink"
                c.lowercase() !in neutral -> c
                else -> "blue"
            }
        }

    companion object {
        fun fromJson(o: JsonObject): LeaveType {
            val config = o.objOrNull("input_config")
            val opts = config?.arrOrEmpty("options")?.mapNotNull { el ->
                when (el) {
                    is JsonPrimitive -> el.content.let { LeaveTypeOption(it, it) }
                    is JsonObject -> {
                        val k = el.str("key") ?: return@mapNotNull null
                        LeaveTypeOption(k, el.str("label") ?: k)
                    }
                    else -> null
                }
            }.orEmpty()
            return LeaveType(
                id = o.intVal("id"),
                name = o.str("name").orEmpty(),
                slug = o.str("slug").orEmpty(),
                description = o.str("description"),
                inputType = o.str("input_type"),
                options = opts,
                placeholder = config?.str("placeholder"),
                isActive = o.boolVal("is_active", true),
                studentRequestable = o.boolVal("student_requestable", false),
                genderRestriction = o.str("gender_restriction") ?: "all",
                color = o.str("color") ?: "blue",
                displayUnit = o.str("display_unit") ?: "次",
                countsAsAbsence = o.boolVal("counts_as_absence", true),
                limitDays = o.intOrNull("limit_days"),
                limitTimes = o.intOrNull("limit_times")
            )
        }
    }
}

data class TimeSlot(
    val id: Int,
    val name: String,
    val timeStart: String?,
    val timeEnd: String?,
    val periodIds: List<Int>
) {
    companion object {
        fun fromJson(o: JsonObject) = TimeSlot(
            id = o.intVal("id"),
            name = o.str("name").orEmpty(),
            timeStart = o.str("time_start"),
            timeEnd = o.str("time_end"),
            periodIds = o.intList("period_ids")
        )
    }
}

data class ClassPeriod(
    val id: Int,
    val name: String,
    val type: String? = null,
    val scene: String,
    val audienceScope: String,
    val isActive: Boolean
) {
    val isEveningStudy: Boolean get() = scene == "evening_study"
    val isBoardingOnly: Boolean get() = audienceScope == "boarding"

    /** 是否为固定特殊活动节次（如早读、早操、晚操等），正课「第X节」返回 false */
    val isFixedActivity: Boolean
        get() {
            if (type?.trim()?.lowercase() == "special") return true
            val s = name.trim()
            if (s.startsWith("第") && s.endsWith("节") && s.substring(1, s.length - 1).toIntOrNull() != null) {
                return false
            }
            val keywords = listOf("早读", "早操", "晚操", "晨读", "升旗", "集会", "跑操", "眼保健操")
            return keywords.any { s.contains(it) }
        }

    companion object {
        fun fromJson(o: JsonObject) = ClassPeriod(
            id = o.intVal("id"),
            name = o.str("name").orEmpty(),
            type = o.str("type"),
            scene = o.str("scene") ?: "regular",
            audienceScope = o.str("audience_scope") ?: "all",
            isActive = o.boolVal("is_active", true)
        )
    }
}

data class Semester(
    val id: Int,
    val name: String,
    val startDate: String?,
    val totalWeeks: Int,
    val holidays: List<String>,
    val isCurrent: Boolean
) {
    companion object {
        fun fromJson(o: JsonObject) = Semester(
            id = o.intVal("id"),
            name = o.str("name").orEmpty(),
            startDate = o.str("start_date"),
            totalWeeks = o.intVal("total_weeks", 20),
            holidays = o.strList("holidays"),
            isCurrent = o.boolVal("is_current", false)
        )
    }
}

data class CalendarSummaryRecord(
    val id: Int,
    val recordIds: List<Int> = emptyList(),
    val studentId: Int? = null,
    val type: String,
    val option: String?,
    val note: String? = null,
    val studentName: String,
    val studentNo: String?,
    val time: String?,
    val status: String,
    val isSelfApplied: Boolean,
    val approvalStatus: String?
) {
    val allRecordIds: List<Int>
        get() = if (recordIds.isNotEmpty()) recordIds else listOf(id)
    val approvalPrefix: String
        get() = if (!isSelfApplied) "" else when (approvalStatus) {
            "pending" -> "待审:"
            "approved" -> "批准:"
            "rejected" -> "驳回:"
            else -> ""
        }

    /** 是否为正常出勤/夜自习正常点名记录（不应计入异常汇总，兼容旧版后端返回） */
    val isNormalPresentRecord: Boolean
        get() {
            if (status != "present") return false
            if (isSelfApplied && !approvalStatus.isNullOrBlank()) return false
            val cleanType = type.trim()
            if (cleanType.isNotEmpty() && cleanType !in setOf("未知", "正常", "出勤")) {
                return false
            }
            return true
        }

    val compactDisplay: Pair<String, String?>
        get() = PeriodFormatter.compactCalendarOption(option, note)

    val displayNote: String?
        get() = compactDisplay.second

    val typeWithOption: String
        get() {
            val cleanType = type.trim()
            val cleanOpt = compactDisplay.first
            if (cleanType.isEmpty() || cleanType == "未知") {
                if (cleanOpt.isNotEmpty()) return cleanOpt
                return when (status) {
                    "absent" -> "旷课"
                    "late" -> "迟到"
                    "early_leave" -> "早退"
                    "excused", "leave" -> "请假"
                    else -> cleanType.ifEmpty { "考勤记录" }
                }
            }
            return if (cleanOpt.isNotEmpty()) "$cleanType($cleanOpt)" else cleanType
        }

    val studentShortLabel: String
        get() = if (!studentNo.isNullOrBlank() && studentNo.length >= 2) {
            "${studentNo.takeLast(2)} $studentName"
        } else studentName

    /** 优先按具体异常类型语义取色（如点名旷课底层 status 为 leave，应醒目标红） */
    val displayColorKey: String
        get() = when {
            type.contains("旷课") || type.contains("缺勤") -> "absent"
            type.contains("迟到") -> "late"
            type.contains("早退") -> "early_leave"
            type.contains("病假") -> "purple"
            type.contains("生理") -> "pink"
            else -> status
        }

    companion object {
        fun fromJson(o: JsonObject) = CalendarSummaryRecord(
            id = o.intVal("id"),
            recordIds = o.intList("record_ids"),
            studentId = o.intOrNull("student_id"),
            type = o.str("type").orEmpty(),
            option = o.str("option"),
            note = o.str("note"),
            studentName = o.str("student_name").orEmpty(),
            studentNo = o.str("student_no"),
            time = o.str("time"),
            status = o.str("status").orEmpty(),
            isSelfApplied = o.boolVal("is_self_applied"),
            approvalStatus = o.str("approval_status")
        )
    }
}

data class AttendanceRecord(
    val id: Int,
    val studentId: Int?,
    val date: String?,
    val periodId: Int?,
    val status: String,
    val leaveBatchId: String?,
    val approvalStatus: String?,
    val reason: String?,
    val note: String?,
    val leaveTypeName: String?,
    val leaveTypeSlug: String? = null,
    val leaveTypeColor: String?,
    val eveningStudyStatusName: String?,
    val eveningStudyLabel: String?,
    val recordTime: String?,
    val periodIdsInDetails: List<Int>,
    val detailText: String,
    val isSelfApplied: Boolean = false,
    val leaveTypeId: Int? = null,
    val scene: String? = null,
    val sourceType: String? = null,
    val sourceId: Int? = null,
    val periodNameSnapshot: String? = null,
    val rollCallType: String? = null,
    val rollCallTime: String? = null,
    val detailsOriginalStatus: String? = null,
    val detailsIsCustom: Boolean = false,
    val detailsText: String? = null,
    val detailsOption: String? = null,
    val detailsOptionLabel: String? = null,
    val detailsTimeSlotName: String? = null,
    val detailsDisplayLabel: String? = null,
    val detailsPeriodNames: List<String> = emptyList(),
    val detailsPeriods: List<Int> = emptyList(),
    val detailsOptionPeriods: Int? = null,
    val destination: String? = null,
    val images: List<String> = emptyList()
) {
    val dateKey: String get() = SCDateFormatter.normalizeDateKey(date)

    val isNormalPresentRecord: Boolean
        get() {
            if (status != "present") return false
            if (isSelfApplied && !approvalStatus.isNullOrBlank()) return false
            if (leaveTypeId != null || !leaveTypeName.isNullOrBlank()) return false
            return true
        }

    val titleText: String
        get() = when {
            !leaveTypeName.isNullOrBlank() -> leaveTypeName
            !eveningStudyStatusName.isNullOrBlank() -> eveningStudyStatusName
            sourceType == "roll_call" -> when (detailsOriginalStatus?.trim()) {
                "late" -> "迟到"
                "early_leave" -> "早退"
                "absent", null, "" -> "旷课"
                else -> when (status) {
                    "present" -> "出勤"
                    "absent" -> "缺勤"
                    "late" -> "迟到"
                    "early_leave" -> "早退"
                    "excused", "leave" -> "请假"
                    else -> status
                }
            }
            status == "present" -> "出勤"
            status == "absent" -> "缺勤"
            status == "late" -> "迟到"
            status == "early_leave" -> "早退"
            status == "excused" || status == "leave" -> "请假"
            else -> status
        }

    val badgeColorKey: String
        get() {
            val c = leaveTypeColor?.trim()
            if (!c.isNullOrEmpty()) return c
            if (leaveTypeSlug == "absent" || titleText.contains("旷课") || titleText.contains("缺勤")) return "absent"
            if (leaveTypeSlug == "late" || titleText.contains("迟到")) return "late"
            if (leaveTypeSlug == "early_leave" || titleText.contains("早退")) return "early_leave"
            if (titleText.contains("病假")) return "purple"
            if (titleText.contains("生理")) return "pink"
            return status
        }

    val sourceBadgeText: String?
        get() = when {
            isSelfApplied || sourceType == "self_applied" || sourceType == "leave_request" -> "自请"
            sourceType == "roll_call" -> "点名"
            sourceType == "manual" || sourceType == "manual_bulk" -> "登记"
            sourceType == "teacher_evening_leave" -> "夜自习"
            else -> null
        }

    val displayTimeText: String?
        get() = rollCallTime?.takeIf { it.isNotBlank() } ?: recordTime?.takeIf { it.isNotBlank() }

    fun extractedPeriodIds(classPeriods: List<ClassPeriod>): List<Int> {
        val ids = linkedSetOf<Int>()
        ids.addAll(periodIdsInDetails)
        ids.addAll(detailsPeriods)
        periodId?.let { ids.add(it) }
        if (ids.isEmpty() && !rollCallType.isNullOrBlank()) {
            val rc = rollCallType.trim()
            classPeriods.firstOrNull { it.name == rc || rc.contains(it.name) }?.let { ids.add(it.id) }
        }
        return ids.sorted()
    }

    fun concisePeriodLabel(classPeriods: List<ClassPeriod>, timeSlots: List<TimeSlot>): String {
        rollCallType?.trim()?.takeIf { it.isNotEmpty() }?.let { return it }
        val ids = extractedPeriodIds(classPeriods)
        if (ids.isNotEmpty()) {
            val formatted = PeriodFormatter.formatPeriodNames(ids, classPeriods, timeSlots)
            if (formatted.isNotBlank()) return formatted
        }
        if (detailsPeriodNames.isNotEmpty()) {
            val merged = PeriodFormatter.mergePeriodNames(detailsPeriodNames)
            if (merged.isNotBlank()) return merged
        }
        for (candidate in listOf(detailsTimeSlotName, detailsOptionLabel, detailsDisplayLabel, periodNameSnapshot)) {
            val raw = candidate?.trim().orEmpty()
            if (raw.isNotEmpty()) {
                if (raw.startsWith("$titleText(") && raw.endsWith(")")) {
                    val inner = raw.removePrefix("$titleText(").removeSuffix(")")
                    if (inner.isNotBlank()) return inner
                }
                return raw
            }
        }
        return when (detailsOption) {
            "morning_half" -> "上午"
            "afternoon_half" -> "下午"
            "full_day", "all_day" -> "全天"
            "morning_exercise" -> "早操"
            "evening_exercise" -> "晚操"
            else -> "全天"
        }
    }

    companion object {
        fun fromJson(o: JsonObject): AttendanceRecord {
            val details = o.objOrNull("details")
            val lt = o.objOrNull("leave_type")
            val es = o.objOrNull("evening_study_status")
            val detailCandidate = listOfNotNull(
                o.str("detail_label"),
                o.str("period_names_display"),
                o.str("display_label"),
                o.str("detail"),
                details?.str("display_label"),
                details?.str("time_slot_name"),
                details?.str("option_label"),
                o.str("period_name_snapshot")
            ).firstOrNull { it.isNotBlank() }.orEmpty()

            return AttendanceRecord(
                id = o.intVal("id"),
                studentId = o.intOrNull("student_id"),
                date = o.str("date"),
                periodId = o.intOrNull("period_id"),
                status = o.str("status").orEmpty(),
                leaveBatchId = o.str("leave_batch_id"),
                approvalStatus = o.str("approval_status"),
                reason = o.str("reason"),
                note = o.str("note"),
                leaveTypeName = lt?.str("name"),
                leaveTypeSlug = lt?.str("slug"),
                leaveTypeColor = lt?.str("color") ?: es?.str("color"),
                eveningStudyStatusName = es?.str("name"),
                eveningStudyLabel = o.str("evening_study_label"),
                recordTime = o.str("record_time"),
                periodIdsInDetails = details?.intList("period_ids").orEmpty(),
                detailText = detailCandidate,
                isSelfApplied = o.boolVal("is_self_applied"),
                leaveTypeId = o.intOrNull("leave_type_id"),
                scene = o.str("scene"),
                sourceType = o.str("source_type"),
                sourceId = o.intOrNull("source_id"),
                periodNameSnapshot = o.str("period_name_snapshot"),
                rollCallType = details?.str("roll_call_type"),
                rollCallTime = details?.str("roll_call_time"),
                detailsOriginalStatus = details?.str("original_status"),
                detailsIsCustom = details?.boolVal("is_custom") == true,
                detailsText = details?.str("text"),
                detailsOption = details?.str("option"),
                detailsOptionLabel = details?.str("option_label"),
                detailsTimeSlotName = details?.str("time_slot_name"),
                detailsDisplayLabel = details?.str("display_label") ?: o.str("display_label"),
                detailsPeriodNames = details?.strList("period_names").orEmpty(),
                detailsPeriods = details?.intList("periods").orEmpty(),
                detailsOptionPeriods = details?.intOrNull("option_periods"),
                destination = o.str("destination"),
                images = o.strList("images")
            )
        }
    }
}

/** 合并同一学生当日同类型的多条节次记录，用于「全班登记」清晰展示「类型 · 节次」 */
data class DayAttendanceBadgeGroup(
    val id: String,
    val title: String,
    val periodSummary: String,
    val colorKey: String
) {
    val badgeText: String get() = if (periodSummary.isBlank()) title else "$title · $periodSummary"

    companion object {
        fun build(
            records: List<AttendanceRecord>,
            classPeriods: List<ClassPeriod>,
            timeSlots: List<TimeSlot>
        ): List<DayAttendanceBadgeGroup> {
            val valid = records.filterNot { it.isNormalPresentRecord }
            if (valid.isEmpty()) return emptyList()
            val grouped = linkedMapOf<String, MutableList<AttendanceRecord>>()
            valid.forEach { rec ->
                val key = "${rec.titleText}|${rec.leaveTypeId ?: -1}|${rec.leaveBatchId.orEmpty()}|${rec.sourceType.orEmpty()}"
                grouped.getOrPut(key) { mutableListOf() }.add(rec)
            }
            return grouped.map { (key, items) ->
                val first = items.first()
                val allIds = items.flatMap { it.extractedPeriodIds(classPeriods) }.distinct().sorted()
                val periodText = if (allIds.isNotEmpty()) {
                    PeriodFormatter.formatPeriodNames(allIds, classPeriods, timeSlots)
                        .ifBlank { first.concisePeriodLabel(classPeriods, timeSlots) }
                } else {
                    items.map { it.concisePeriodLabel(classPeriods, timeSlots) }
                        .filter { it.isNotBlank() }
                        .distinct()
                        .joinToString("、")
                }
                DayAttendanceBadgeGroup(
                    id = key,
                    title = first.titleText,
                    periodSummary = periodText,
                    colorKey = first.badgeColorKey
                )
            }
        }
    }
}

/** 将同一天同批次/同类型的多条节次考勤合并为 1 条逻辑记录（用于单生维护弹窗「当日已有标记」与「近期历史异常」） */
data class DayRecordGroup(
    val id: String,
    val dateKey: String,
    val primary: AttendanceRecord,
    val records: List<AttendanceRecord>,
    val periodIds: List<Int>,
    val periodDetailText: String,
    val remark: String?
) {
    val recordIdSet: Set<Int> get() = records.map { it.id }.toSet()
    val isEveningStudy: Boolean get() = records.any { (it.scene ?: "regular") == "evening_study" }

    fun contains(recordId: Int?): Boolean = recordId != null && records.any { it.id == recordId }

    companion object {
        fun build(
            records: List<AttendanceRecord>,
            classPeriods: List<ClassPeriod>,
            timeSlots: List<TimeSlot>,
            groupByDate: Boolean = false
        ): List<DayRecordGroup> {
            val valid = records.filterNot { it.isNormalPresentRecord }
            if (valid.isEmpty()) return emptyList()

            val grouped = linkedMapOf<String, MutableList<AttendanceRecord>>()
            valid.forEach { rec ->
                val datePrefix = if (groupByDate) "${rec.dateKey}|" else ""
                val sceneKey = rec.scene ?: "regular"
                val remarkKey = (rec.detailsText ?: rec.reason ?: rec.note)?.trim().orEmpty()
                val key = when {
                    !rec.leaveBatchId.isNullOrBlank() ->
                        "${datePrefix}batch|${rec.leaveBatchId}|$sceneKey|${rec.leaveTypeId ?: -1}|${rec.status}|${rec.approvalStatus.orEmpty()}"
                    rec.sourceType == "roll_call" && rec.sourceId != null ->
                        "${datePrefix}rc|${rec.sourceId}|${rec.leaveTypeId ?: -1}|${rec.status}"
                    rec.periodId != null && sceneKey != "evening_study" ->
                        "${datePrefix}multi|$sceneKey|${rec.leaveTypeId ?: -1}|${rec.status}|${rec.approvalStatus.orEmpty()}|${rec.sourceType.orEmpty()}|$remarkKey"
                    else -> "${datePrefix}single|${rec.id}"
                }
                grouped.getOrPut(key) { mutableListOf() }.add(rec)
            }

            return grouped.mapNotNull { (key, items) ->
                val first = items.firstOrNull() ?: return@mapNotNull null
                val allIds = items.flatMap { it.extractedPeriodIds(classPeriods) }.distinct().sorted()
                val preferredSlotName = items.firstNotNullOfOrNull { item ->
                    if (item.detailsIsCustom) null
                    else item.detailsTimeSlotName?.trim()?.takeIf { s -> s.isNotEmpty() }
                }
                val detailLabel = if (allIds.isNotEmpty()) {
                    PeriodFormatter.formatDetailedPeriodSummary(allIds, classPeriods, timeSlots, preferredSlotName)
                        .ifBlank { first.concisePeriodLabel(classPeriods, timeSlots) }
                } else {
                    items.map { it.concisePeriodLabel(classPeriods, timeSlots) }
                        .filter { it.isNotBlank() }
                        .distinct()
                        .joinToString("/")
                }
                val remark = items.firstNotNullOfOrNull { (it.detailsText ?: it.reason ?: it.note)?.trim()?.takeIf { s -> s.isNotEmpty() } }
                DayRecordGroup(
                    id = key,
                    dateKey = first.dateKey,
                    primary = first,
                    records = items,
                    periodIds = allIds,
                    periodDetailText = detailLabel,
                    remark = remark
                )
            }
        }
    }
}

data class StudentStats(
    val present: Int,
    val workingDays: Int,
    val isRestDay: Boolean,
    val leaveCounts: Map<String, Int>,
    val displayUnits: Map<String, String>
) {
    companion object {
        fun fromJson(o: JsonObject): StudentStats {
            val reserved = setOf(
                "present", "working_days", "absent_lessons_as_day",
                "is_rest_day", "pending_requests", "_leave_types_config"
            )
            val counts = mutableMapOf<String, Int>()
            for ((k, v) in o) {
                if (k !in reserved && v is JsonPrimitive) {
                    val iv = v.intOrNull ?: v.content.toIntOrNull()
                    if (iv != null) counts[k] = iv
                }
            }
            val units = mutableMapOf<String, String>()
            o.objOrNull("_leave_types_config")?.forEach { (slug, cfgEl) ->
                cfgEl.asObjectOrNull()?.str("display_unit")?.let { units[slug] = it }
            }
            return StudentStats(
                present = o.intVal("present"),
                workingDays = o.intVal("working_days"),
                isRestDay = o.boolVal("is_rest_day"),
                leaveCounts = counts,
                displayUnits = units
            )
        }
    }
}

data class StudentDetailItem(
    val id: Int,
    val date: String,
    val typeName: String,
    val detailLabel: String,
    val note: String?
) {
    companion object {
        fun fromJson(o: JsonObject) = StudentDetailItem(
            id = o.intVal("id"),
            date = o.str("date").orEmpty(),
            typeName = o.str("type_name").orEmpty(),
            detailLabel = o.str("detail_label").orEmpty(),
            note = o.str("note")
        )
    }
}

data class TeacherStats(
    val totalStudents: Int,
    val schoolTotalStudents: Int,
    val departmentTotalStudents: Int?,
    val classTotalStudents: Int?,
    val presentCount: Int,
    val presentStudentsCount: Double?,
    val attendanceRate: Double,
    val pendingRequests: Int,
    val absentPeriods: Int,
    val latePeriods: Int,
    val leavesBreakdown: Map<String, String>
) {
    companion object {
        fun fromJson(o: JsonObject): TeacherStats {
            val periodStats = o.objOrNull("period_stats")
            val leaves = mutableMapOf<String, String>()
            o.objOrNull("details")?.objOrNull("leaves")?.forEach { (k, v) ->
                (v as? JsonPrimitive)?.content?.let { leaves[k] = it }
            }
            return TeacherStats(
                totalStudents = o.intVal("total_students"),
                schoolTotalStudents = o.intVal("school_total_students"),
                departmentTotalStudents = o.intOrNull("department_total_students"),
                classTotalStudents = o.intOrNull("class_total_students"),
                presentCount = o.intVal("present_count"),
                presentStudentsCount = o["present_students_count"]?.let { o.doubleVal("present_students_count") },
                attendanceRate = o.doubleVal("attendance_rate"),
                pendingRequests = o.intVal("pending_requests"),
                absentPeriods = periodStats?.intVal("absent_periods") ?: 0,
                latePeriods = periodStats?.intVal("late_periods") ?: 0,
                leavesBreakdown = leaves
            )
        }
    }
}

data class OverviewStudent(
    val id: Int,
    val name: String,
    val studentNo: String?,
    val classId: Int?,
    val attendance: List<AttendanceRecord>,
    val hasRecords: Boolean
) {
    companion object {
        fun fromJson(o: JsonObject) = OverviewStudent(
            id = o.intVal("id"),
            name = o.objOrNull("user")?.str("name") ?: "学生 #${o.intVal("id")}",
            studentNo = o.str("student_no"),
            classId = o.intOrNull("class_id"),
            attendance = o.arrOrEmpty("attendance").mapNotNull { it.asObjectOrNull()?.let(AttendanceRecord::fromJson) },
            hasRecords = o.objOrNull("attendance_summary")?.boolVal("has_records") ?: false
        )
    }
}

data class OverviewClass(
    val id: Int,
    val name: String,
    val students: List<OverviewStudent>
) {
    companion object {
        fun fromJson(o: JsonObject) = OverviewClass(
            id = o.intVal("id"),
            name = o.str("name").orEmpty(),
            students = o.arrOrEmpty("students").mapNotNull { it.asObjectOrNull()?.let(OverviewStudent::fromJson) }
        )
    }
}

data class OverviewDepartment(
    val id: String,
    val name: String,
    val classes: List<OverviewClass>
) {
    companion object {
        fun fromJson(o: JsonObject) = OverviewDepartment(
            id = o.str("id") ?: o.intVal("id").toString(),
            name = o.str("name").orEmpty(),
            classes = o.arrOrEmpty("classes").mapNotNull { it.asObjectOrNull()?.let(OverviewClass::fromJson) }
        )
    }
}

data class PresentDetailRecordItem(
    val date: String? = null,
    val typeName: String? = null,
    val periodText: String? = null,
    val label: String,
    val color: String? = null,
    val status: String? = null,
    val approvalStatus: String? = null,
    val note: String? = null,
    val countsAsAbsence: Boolean = true
) {
    val normalizedTypeName: String
        get() {
            typeName?.trim()?.takeIf { it.isNotEmpty() }?.let { return it }
            var raw = label.trim()
            if (raw.startsWith("待审·")) raw = raw.removePrefix("待审·")
            val idx = raw.indexOfFirst { it == '（' || it == '(' }
            if (idx > 0) {
                val prefix = raw.substring(0, idx).trim()
                if (prefix.isNotEmpty()) return prefix
            }
            return raw.ifEmpty { "考勤记录" }
        }

    val resolvedColorKey: String
        get() {
            val neutral = setOf("", "gray", "grey", "slate", "zinc", "neutral", "default")
            val c = color?.trim().orEmpty()
            if (c.lowercase() !in neutral) return c
            if (approvalStatus == "pending") return "orange"
            val name = normalizedTypeName
            return when {
                status == "absent" || name.contains("旷课") || name.contains("缺勤") -> "red"
                status == "late" || name.contains("迟到") -> "orange"
                status == "early_leave" || name.contains("早退") -> "orange"
                name.contains("病假") -> "purple"
                name.contains("生理") -> "pink"
                else -> "blue"
            }
        }

    fun displayText(scopeKey: String): String {
        if (scopeKey == "today") return label
        val cleanDate = SCDateFormatter.normalizeDateKey(date)
        if (cleanDate.length >= 10) {
            return "${cleanDate.drop(5)} $label"
        }
        return label
    }

    companion object {
        fun fromJson(o: JsonObject): PresentDetailRecordItem? {
            val label = o.str("label")?.trim().orEmpty()
            if (label.isEmpty()) return null
            return PresentDetailRecordItem(
                date = o.str("date"),
                typeName = o.str("type_name"),
                periodText = o.str("period_text"),
                label = label,
                color = o.str("color"),
                status = o.str("status"),
                approvalStatus = o.str("approval_status"),
                note = o.str("note")?.takeIf { it.isNotBlank() },
                countsAsAbsence = o.boolVal("counts_as_absence", true)
            )
        }
    }
}

data class PresentDetailStudent(
    val id: Int,
    val name: String,
    val studentNo: String?,
    val className: String?,
    val attendanceRate: Double,
    val presentDays: Int = 0,
    val absentDays: Int = 0,
    val totalDays: Int = 0,
    val isPresent: Boolean = attendanceRate >= 100.0,
    val hasRecords: Boolean = attendanceRate < 100.0,
    val hasNonAbsentRecords: Boolean? = null,
    val recordCount: Int = 0,
    val detailSummary: String = "",
    val recordItems: List<PresentDetailRecordItem> = emptyList()
) {
    val hasAnyRecordsEffective: Boolean
        get() = recordItems.isNotEmpty() || detailSummary.isNotBlank() || hasRecords || attendanceRate < 100.0

    /** 「有记录」筛选：排除达到缺勤标准以外的所有有考勤记录学生 */
    val hasNonAbsentRecordsEffective: Boolean
        get() = hasNonAbsentRecords ?: (isPresent && hasAnyRecordsEffective)

    val displayItems: List<PresentDetailRecordItem>
        get() = when {
            recordItems.isNotEmpty() -> recordItems
            detailSummary.isNotBlank() -> listOf(
                PresentDetailRecordItem(
                    label = detailSummary,
                    color = if (isPresent) "orange" else "red",
                    status = if (isPresent) "leave" else "absent"
                )
            )
            else -> emptyList()
        }

    companion object {
        fun fromJson(o: JsonObject): PresentDetailStudent {
            val rate = o.doubleVal("attendance_rate")
            val isPresent = if (o.containsKey("is_present")) o.boolVal("is_present", rate >= 100.0) else rate >= 100.0
            val items = o.arrOrEmpty("record_items").mapNotNull { it.asObjectOrNull()?.let(PresentDetailRecordItem::fromJson) }
            val detailSummary = o.str("detail_summary").orEmpty()
            val hasRecords = if (o.containsKey("has_records")) {
                o.boolVal("has_records", rate < 100.0)
            } else {
                items.isNotEmpty() || detailSummary.isNotBlank() || rate < 100.0
            }
            val hasNonAbsent = if (o.containsKey("has_non_absent_records")) {
                o.boolVal("has_non_absent_records", isPresent && hasRecords)
            } else {
                isPresent && hasRecords
            }
            return PresentDetailStudent(
                id = o.intVal("id"),
                name = o.str("name").orEmpty(),
                studentNo = o.str("student_no"),
                className = o.str("class_name"),
                attendanceRate = rate,
                presentDays = o.intVal("present_days"),
                absentDays = o.intVal("absent_days"),
                totalDays = o.intVal("total_days"),
                isPresent = isPresent,
                hasRecords = hasRecords,
                hasNonAbsentRecords = hasNonAbsent,
                recordCount = o.intVal("record_count", items.size),
                detailSummary = detailSummary,
                recordItems = items
            )
        }
    }
}

object PresentDetailLocalBuilder {
    fun buildRecordItems(
        records: List<AttendanceRecord>,
        dateKey: String,
        classPeriods: List<ClassPeriod>,
        timeSlots: List<TimeSlot>,
        leaveTypes: List<LeaveType>
    ): List<PresentDetailRecordItem> {
        val regularPeriods = classPeriods.filter { it.isActive && !it.isEveningStudy }.ifEmpty { classPeriods }
        val leaveTypeById = leaveTypes.associateBy { it.id }
        val dailyValid = records.filter { rec ->
            (rec.scene ?: "regular") != "evening_study" &&
                !rec.isNormalPresentRecord &&
                rec.status != "present" &&
                rec.approvalStatus != "rejected"
        }
        if (dailyValid.isEmpty()) return emptyList()

        val groups = DayRecordGroup.build(dailyValid, regularPeriods, timeSlots, groupByDate = false)
        return groups.map { group ->
            val primary = group.primary
            val matchedType = primary.leaveTypeId?.let { leaveTypeById[it] }
            val typeName = primary.leaveTypeName?.trim()?.takeIf { it.isNotEmpty() }
                ?: matchedType?.name?.trim()?.takeIf { it.isNotEmpty() }
                ?: when (primary.status) {
                    "absent" -> "旷课"
                    "late" -> "迟到"
                    "early_leave" -> "早退"
                    "leave", "excused" -> "请假"
                    else -> primary.titleText
                }

            val snapshotById = mutableMapOf<Int, String>()
            val snapshotNames = mutableListOf<String>()
            val detailNames = mutableListOf<String>()
            group.records.forEach { r ->
                r.periodNameSnapshot?.trim()?.takeIf { it.isNotEmpty() }?.let { snap ->
                    r.periodId?.let { snapshotById[it] = snap }
                    if (snap !in snapshotNames) snapshotNames.add(snap)
                }
                r.detailsPeriodNames.forEach { rawN ->
                    val clean = rawN.trim()
                    if (clean.isNotEmpty() && clean !in detailNames) detailNames.add(clean)
                }
            }

            val periodText = run {
                // 1. 优先从 classPeriods 按校园自然顺序精确映射
                if (group.periodIds.isNotEmpty()) {
                    val matchedFromConfig = regularPeriods.filter { it.id in group.periodIds }.map { it.name }.filter { it.isNotBlank() }
                    if (matchedFromConfig.isNotEmpty()) {
                        val merged = PeriodFormatter.mergePeriodNames(matchedFromConfig, separator = "/")
                        if (merged.isNotBlank()) return@run merged
                    }
                }
                // 2. 其次从记录快照或 details.period_names 还原真实课节名
                if (group.periodIds.isNotEmpty()) {
                    val fromSnap = group.periodIds.mapNotNull { snapshotById[it] }
                    if (fromSnap.isNotEmpty()) {
                        val merged = PeriodFormatter.mergePeriodNames(fromSnap, separator = "/")
                        if (merged.isNotBlank()) return@run merged
                    }
                }
                if (detailNames.isNotEmpty()) {
                    val merged = PeriodFormatter.mergePeriodNames(detailNames, separator = "/")
                    if (merged.isNotBlank()) return@run merged
                }
                if (snapshotNames.isNotEmpty()) {
                    val merged = PeriodFormatter.mergePeriodNames(snapshotNames, separator = "/")
                    if (merged.isNotBlank()) return@run merged
                }
                // 3. 其次从后端 overview 已生成的 display_label / option_label / time_slot_name 提取并转为 "/" 格式
                val candidates = listOf(
                    primary.detailsDisplayLabel,
                    primary.detailText,
                    primary.detailsOptionLabel,
                    primary.detailsTimeSlotName,
                    primary.rollCallType,
                    group.periodDetailText
                )
                for (cand in candidates) {
                    val cleaned = normalizePeriodSlashText(cand, typeName)
                    if (cleaned.isNotBlank()) return@run cleaned
                }
                // 4. 最后兜底 option 或 periodIds
                when (primary.detailsOption) {
                    "full_day", "all_day" -> return@run "全天"
                    "morning_half", "am" -> return@run "上午"
                    "afternoon_half", "pm" -> return@run "下午"
                    "morning_exercise" -> return@run "早操"
                    "evening_exercise" -> return@run "晚操"
                }
                if (group.periodIds.isNotEmpty()) {
                    val merged = PeriodFormatter.mergePeriodNames(group.periodIds.map { "第${it}节" }, separator = "/")
                    if (merged.isNotBlank()) return@run merged
                }
                "全天"
            }

            val isPending = primary.isSelfApplied && primary.approvalStatus == "pending"
            val label = "${if (isPending) "待审·" else ""}$typeName（$periodText）"
            val neutralColors = setOf("", "gray", "grey", "slate", "zinc", "neutral", "default")
            val colorKey = when {
                matchedType != null && matchedType.resolvedColorKey.lowercase() !in neutralColors -> matchedType.resolvedColorKey
                primary.badgeColorKey.lowercase() !in neutralColors -> primary.badgeColorKey
                primary.status == "absent" || typeName.contains("旷课") || typeName.contains("缺勤") -> "red"
                primary.status == "late" || typeName.contains("迟到") || primary.status == "early_leave" || typeName.contains("早退") -> "orange"
                typeName.contains("病假") -> "purple"
                typeName.contains("生理") -> "pink"
                else -> "blue"
            }
            val countsAsAbsence = primary.status in setOf("absent", "leave", "excused") && (matchedType?.countsAsAbsence ?: true)
            val cleanNote = group.remark?.trim()?.takeIf { it.isNotEmpty() && it != periodText && it != typeName }

            PresentDetailRecordItem(
                date = dateKey,
                typeName = typeName,
                periodText = periodText,
                label = label,
                color = colorKey,
                status = primary.status,
                approvalStatus = primary.approvalStatus,
                note = cleanNote,
                countsAsAbsence = countsAsAbsence
            )
        }
    }

    private val trailingCountRegex = Regex("""\s*[(（]\d+节[)）]$""")

    private fun normalizePeriodSlashText(raw: String?, typeName: String): String {
        var text = raw?.trim().orEmpty()
        if (text.isEmpty()) return ""
        listOf("(" to ")", "（" to "）").forEach { (open, close) ->
            val prefix = "$typeName$open"
            if (text.startsWith(prefix) && text.endsWith(close)) {
                text = text.removePrefix(prefix).removeSuffix(close).trim()
            }
        }
        val dotIdx = text.indexOf(" · ")
        if (dotIdx > 0) {
            val left = text.substring(0, dotIdx).trim()
            if (left.isNotEmpty()) text = left
        }
        text = text.replace(trailingCountRegex, "").trim()
        val compacted = PeriodFormatter.compactCalendarOption(text).first
        if (compacted.isNotEmpty()) {
            return compacted.replace(trailingCountRegex, "").trim().replace("、", "/")
        }
        return text.replace("、", "/")
    }

    fun evaluateIsAbsentToday(
        records: List<AttendanceRecord>,
        leaveTypes: List<LeaveType>,
        absentThreshold: Int = 6
    ): Boolean {
        val leaveTypeById = leaveTypes.associateBy { it.id }
        val fullDayOptions = setOf("full_day", "all_day", "morning_half", "afternoon_half")
        var countablePeriodCount = 0

        for (rec in records) {
            if ((rec.scene ?: "regular") == "evening_study") continue
            if (rec.approvalStatus == "rejected") continue
            if (rec.status !in setOf("absent", "leave", "excused")) continue
            val matchedType = rec.leaveTypeId?.let { leaveTypeById[it] }
            if (matchedType != null && !matchedType.countsAsAbsence) continue

            if (rec.periodId != null) {
                countablePeriodCount += 1
            } else {
                val pIds = rec.periodIdsInDetails
                val isFullDay = (rec.detailsOption ?: "") in fullDayOptions
                if (pIds.isNotEmpty() && !isFullDay) {
                    countablePeriodCount += pIds.size
                } else {
                    return true
                }
            }
        }
        return countablePeriodCount >= absentThreshold.coerceAtLeast(1)
    }

    fun enrichTodayStudents(
        students: List<PresentDetailStudent>,
        overview: List<OverviewDepartment>,
        dateKey: String,
        classPeriods: List<ClassPeriod>,
        timeSlots: List<TimeSlot>,
        leaveTypes: List<LeaveType>
    ): List<PresentDetailStudent> {
        val recordsByStudentId = mutableMapOf<Int, List<AttendanceRecord>>()
        overview.forEach { dept ->
            dept.classes.forEach { cls ->
                cls.students.forEach { st -> recordsByStudentId[st.id] = st.attendance }
            }
        }
        return students.map { s ->
            if (s.recordItems.isNotEmpty() || s.detailSummary.isNotBlank()) return@map s
            val rawRecs = recordsByStudentId[s.id].orEmpty()
            if (rawRecs.isEmpty()) return@map s
            val items = buildRecordItems(rawRecs, dateKey, classPeriods, timeSlots, leaveTypes)
            if (items.isEmpty()) return@map s
            s.copy(
                hasRecords = true,
                hasNonAbsentRecords = s.isPresent,
                recordCount = items.size,
                detailSummary = items.joinToString(" · ") { it.label },
                recordItems = items
            )
        }
    }

    fun buildTodayStudentsFromOverview(
        overview: List<OverviewDepartment>,
        dateKey: String,
        classPeriods: List<ClassPeriod>,
        timeSlots: List<TimeSlot>,
        leaveTypes: List<LeaveType>,
        absentThreshold: Int = 6
    ): List<PresentDetailStudent> {
        val result = mutableListOf<PresentDetailStudent>()
        overview.forEach { dept ->
            dept.classes.forEach { cls ->
                cls.students.forEach { st ->
                    val rawRecs = st.attendance
                    val items = buildRecordItems(rawRecs, dateKey, classPeriods, timeSlots, leaveTypes)
                    val isAbsent = evaluateIsAbsentToday(rawRecs, leaveTypes, absentThreshold)
                    val isPresent = !isAbsent
                    val hasRec = items.isNotEmpty()
                    result.add(
                        PresentDetailStudent(
                            id = st.id,
                            name = st.name,
                            studentNo = st.studentNo,
                            className = cls.name,
                            attendanceRate = if (isPresent) 100.0 else 0.0,
                            presentDays = if (isPresent) 1 else 0,
                            absentDays = if (isAbsent) 1 else 0,
                            totalDays = 1,
                            isPresent = isPresent,
                            hasRecords = hasRec,
                            hasNonAbsentRecords = isPresent && hasRec,
                            recordCount = items.size,
                            detailSummary = items.joinToString(" · ") { it.label },
                            recordItems = items
                        )
                    )
                }
            }
        }
        return result.sortedBy { it.studentNo.orEmpty() }
    }
}

data class NonPresentDetailStudent(
    val id: Int,
    val studentNo: String? = null,
    val name: String,
    val className: String?,
    val detail: String?,
    val records: List<AttendanceRecord> = emptyList()
) {
    val displayTitle: String
        get() = if (!studentNo.isNullOrBlank() && studentNo.length >= 2) {
            "${studentNo.takeLast(2)} $name"
        } else name

    companion object {
        fun fromJson(o: JsonObject) = NonPresentDetailStudent(
            id = o.intVal("id"),
            studentNo = o.str("student_no"),
            name = o.str("name").orEmpty(),
            className = o.str("class"),
            detail = o.str("detail"),
            records = o.arrOrEmpty("records").mapNotNull { it.asObjectOrNull()?.let(AttendanceRecord::fromJson) }
        )
    }
}

// MARK: - Leave Requests

data class LeaveSubRecord(
    val id: Int,
    val date: String,
    val label: String?,
    val scene: String?,
    val approvalStatus: String?,
    val destination: String?
) {
    companion object {
        fun fromJson(o: JsonObject) = LeaveSubRecord(
            id = o.intVal("id"),
            date = o.str("date").orEmpty(),
            label = o.str("label"),
            scene = o.str("scene"),
            approvalStatus = o.str("approval_status"),
            destination = o.str("destination")
        )
    }
}

data class LeaveRequestGroup(
    val id: Int,
    val studentId: Int? = null,
    val studentName: String,
    val studentNo: String?,
    val className: String?,
    val leaveTypeId: Int? = null,
    val leaveTypeName: String,
    val leaveTypeColor: String,
    val dateRangeText: String,
    val totalDays: Int,
    val periodLabel: String?,
    val eveningStudyLabel: String?,
    val destination: String?,
    val reason: String?,
    val detailsText: String? = null,
    val detailsReason: String? = null,
    val note: String? = null,
    val images: List<String>,
    val status: String,
    val approverName: String?,
    val approvedAt: String?,
    val createdAt: String?,
    val records: List<LeaveSubRecord>
) {
    val statusDisplayName: String
        get() = when (status) {
            "pending" -> "待审批"
            "approved" -> "已通过"
            "rejected" -> "已驳回"
            else -> status
        }

    /** 统一提取请假原因/补充说明（兼容 reason、details.text、details.reason、note） */
    val displayReason: String?
        get() {
            val cleanReason = reason?.trim().orEmpty()
            val cleanDetailText = detailsText?.trim().orEmpty()
            val cleanDetailReason = detailsReason?.trim().orEmpty()
            val cleanNote = note?.trim().orEmpty()

            val primaryReason = cleanReason.ifEmpty { cleanDetailReason }
            val primaryText = cleanDetailText

            if (primaryText.isNotEmpty() && primaryReason.isNotEmpty()) {
                return when {
                    primaryText == primaryReason || primaryReason.contains(primaryText) -> primaryReason
                    primaryText.contains(primaryReason) -> primaryText
                    else -> "$primaryText · $primaryReason"
                }
            }
            if (primaryReason.isNotEmpty()) return primaryReason
            if (primaryText.isNotEmpty()) return primaryText
            if (cleanNote.isNotEmpty()) return cleanNote
            return null
        }

    companion object {
        private val lenientJson = Json { ignoreUnknownKeys = true }

        fun fromJson(o: JsonObject): LeaveRequestGroup {
            val studentObj = o.objOrNull("student")
            val ltObj = o.objOrNull("leave_type")
            val detailsObj = o.objOrNull("details") ?: o.str("details")?.let { raw ->
                runCatching { lenientJson.parseToJsonElement(raw).asObjectOrNull() }.getOrNull()
            }
            val start = o.str("start_date").orEmpty()
            val end = o.str("end_date").orEmpty()
            val range = o.str("date_range_text").takeUnless { it.isNullOrBlank() }
                ?: if (start == end) start else "$start 至 $end"
            return LeaveRequestGroup(
                id = o.intVal("id"),
                studentId = o.intOrNull("student_id") ?: studentObj?.intOrNull("id"),
                studentName = studentObj?.objOrNull("user")?.str("name") ?: "学生",
                studentNo = studentObj?.str("student_no"),
                className = o.objOrNull("class")?.str("name"),
                leaveTypeId = ltObj?.intOrNull("id") ?: o.intOrNull("leave_type_id"),
                leaveTypeName = ltObj?.str("name") ?: "请假",
                leaveTypeColor = ltObj?.str("color") ?: "blue",
                dateRangeText = range,
                totalDays = o.intVal("total_days"),
                periodLabel = o.str("half_day_label") ?: o.str("period_label"),
                eveningStudyLabel = o.str("evening_study_label"),
                destination = o.str("destination"),
                reason = o.str("reason"),
                detailsText = detailsObj?.str("text"),
                detailsReason = detailsObj?.str("reason"),
                note = o.str("note") ?: detailsObj?.str("note"),
                images = o.strList("images"),
                status = o.str("approval_status") ?: o.str("status") ?: "pending",
                approverName = o.str("approver_name"),
                approvedAt = o.str("approved_at"),
                createdAt = o.str("created_at"),
                records = o.arrOrEmpty("records").mapNotNull { it.asObjectOrNull()?.let(LeaveSubRecord::fromJson) }
            )
        }
    }
}

data class LeaveRequestsPageResult(
    val items: List<LeaveRequestGroup>,
    val currentPage: Int,
    val lastPage: Int,
    val total: Int,
    val hasMore: Boolean,
    val serverPaginated: Boolean
)

data class LeaveImageSettings(
    val enabled: Boolean = true,
    val maxCount: Int = 3,
    val maxSizeMB: Int = 5
) {
    companion object {
        fun fromJson(o: JsonObject) = LeaveImageSettings(
            enabled = o.boolVal("enabled", true),
            maxCount = o.intVal("max_count", 3),
            maxSizeMB = o.intVal("max_size_mb", 5)
        )
    }
}

// MARK: - Roll Calls

data class RollCallType(
    val id: Int,
    val classId: Int? = null,
    val name: String,
    val description: String? = null,
    val absentStatus: String = "absent",
    val leaveTypeId: Int? = null,
    val periodIds: List<Int> = emptyList(),
    val className: String? = null,
    val leaveTypeName: String? = null,
    val isActive: Boolean = true
) {
    val absentStatusDisplayName: String
        get() = when (absentStatus) {
            "late" -> "迟到"
            "leave" -> "请假"
            else -> "旷课"
        }

    fun periodSummary(periods: List<ClassPeriod>): String? {
        if (periodIds.isEmpty()) return null
        val map = periods.associate { it.id to it.name }
        return periodIds.joinToString("、") { map[it] ?: "第${it}节" }
    }

    companion object {
        fun fromJson(o: JsonObject): RollCallType {
            val rawPeriods = o.arrOrEmpty("period_ids").mapNotNull { el ->
                val p = el as? JsonPrimitive ?: return@mapNotNull null
                if (p is kotlinx.serialization.json.JsonNull) return@mapNotNull null
                p.intOrNull ?: p.content.trim().toIntOrNull()
            }
            return RollCallType(
                id = o.intVal("id"),
                classId = o.intOrNull("class_id"),
                name = o.str("name").orEmpty(),
                description = o.str("description"),
                absentStatus = o.str("absent_status")?.takeIf { it.isNotBlank() } ?: "absent",
                leaveTypeId = o.intOrNull("leave_type_id"),
                periodIds = rawPeriods,
                className = o.objOrNull("class")?.str("name"),
                leaveTypeName = o.objOrNull("leave_type")?.str("name"),
                isActive = o.boolVal("is_active", true)
            )
        }
    }
}

object RollCallPeriodNamingHelper {
    private fun normalizeActivityName(raw: String): String {
        val s = raw.trim()
        return (if (s.endsWith("点名")) s.dropLast(2) else s).trim()
    }

    /** 方案 B：返回某班级已被已有启用点名类型占用的固定活动节次 ID 集合（正课节次永远不禁用） */
    fun occupiedFixedPeriodIds(
        types: List<RollCallType>,
        classId: Int,
        excludingTypeId: Int? = null,
        periods: List<ClassPeriod>
    ): Set<Int> {
        if (classId <= 0) return emptySet()
        val classTypes = types.filter { t ->
            t.isActive && t.classId == classId && (excludingTypeId == null || t.id != excludingTypeId)
        }
        if (classTypes.isEmpty()) return emptySet()

        val result = mutableSetOf<Int>()
        for (period in periods) {
            if (!period.isFixedActivity) continue
            val pNorm = normalizeActivityName(period.name)
            val occupied = classTypes.any { t ->
                if (period.id in t.periodIds) {
                    true
                } else if (t.periodIds.isEmpty()) {
                    val tNorm = normalizeActivityName(t.name)
                    pNorm.isNotEmpty() && (tNorm == pNorm || tNorm.contains(pNorm))
                } else {
                    false
                }
            }
            if (occupied) result.add(period.id)
        }
        return result
    }

    /** 查找同班级是否已有完全相同节次集合的启用点名类型 */
    fun matchingExistingType(
        selectedIds: Set<Int>,
        types: List<RollCallType>,
        classId: Int,
        excludingTypeId: Int? = null
    ): RollCallType? {
        if (selectedIds.isEmpty() || classId <= 0) return null
        return types.firstOrNull { t ->
            t.isActive &&
                t.classId == classId &&
                (excludingTypeId == null || t.id != excludingTypeId) &&
                t.periodIds.isNotEmpty() &&
                t.periodIds.toSet() == selectedIds
        }
    }

    fun suggestedName(selectedIds: Set<Int>, periods: List<ClassPeriod>): String {
        val ordered = periods.filter { it.id in selectedIds }
        if (ordered.isEmpty()) return ""
        if (ordered.size == 1) {
            val n = ordered[0].name.trim()
            return if (n.endsWith("点名")) n else "${n}点名"
        }
        val nums = ordered.mapNotNull { p ->
            val s = p.name.trim()
            if (s.startsWith("第") && s.endsWith("节")) s.substring(1, s.length - 1).toIntOrNull() else null
        }
        if (nums.size == ordered.size) {
            val sorted = nums.sorted()
            val contiguous = sorted.zipWithNext().all { (a, b) -> b == a + 1 }
            return if (contiguous) {
                "第${sorted.first()}-${sorted.last()}节点名"
            } else {
                "第${sorted.joinToString("、")}节点名"
            }
        }
        return ordered.joinToString("、") { it.name } + "点名"
    }
}

data class RollCallRecord(
    val id: Int,
    val studentId: Int,
    val studentName: String,
    val studentNo: String?,
    val status: String, // pending, present, absent, on_leave
    val leaveTypeName: String?,
    val leaveTypeSlug: String? = null,
    val leaveDetail: String? = null,
    val leaveStatus: String? = null,
    val markedAt: String?,
    val markedAtLocal: String?
) {
    /** 两位数短学号（取尾号两位，一位数字补前导 0） */
    val shortStudentNo: String?
        get() {
            val trimmed = studentNo?.trim().orEmpty()
            if (trimmed.isEmpty()) return null
            if (trimmed.length >= 2) return trimmed.takeLast(2)
            return if (trimmed.all { it.isDigit() }) "0$trimmed" else trimmed
        }

    val isLate: Boolean
        get() = status == "on_leave" && (leaveStatus == "late" || leaveTypeSlug == "late")

    val isEarlyLeave: Boolean
        get() = status == "on_leave" && (leaveStatus == "early_leave" || leaveTypeSlug == "early_leave")

    val isLateOrEarlyLeave: Boolean
        get() = isLate || isEarlyLeave

    val isPendingApprovalLeave: Boolean
        get() = !isLateOrEarlyLeave && (leaveStatus == "pending_leave" || (leaveDetail?.contains("待审批") == true))

    val leaveTitleText: String
        get() = leaveTypeName?.takeIf { it.isNotBlank() } ?: when {
            isLate -> "迟到"
            isEarlyLeave -> "早退"
            else -> "请假"
        }

    val leaveDetailDisplayText: String
        get() = leaveDetail?.trim()?.takeIf { it.isNotEmpty() } ?: leaveTitleText

    val leaveStatusSummaryText: String
        get() = when {
            isLate -> "迟到记录（可在点名页再次调整状态）"
            isEarlyLeave -> "早退记录（可在点名页再次调整状态）"
            isPendingApprovalLeave -> "待审批请假（学生已申请，等待班主任审批）"
            else -> "已生效请假 / 考勤标记"
        }

    companion object {
        fun fromJson(o: JsonObject): RollCallRecord {
            val st = o.objOrNull("student")
            val lt = o.objOrNull("leave_type")
            return RollCallRecord(
                id = o.intVal("id"),
                studentId = o.intVal("student_id"),
                studentName = st?.objOrNull("user")?.str("name") ?: "学生 #${o.intVal("student_id")}",
                studentNo = st?.str("student_no"),
                status = o.str("status") ?: "pending",
                leaveTypeName = lt?.str("name"),
                leaveTypeSlug = lt?.str("slug"),
                leaveDetail = o.str("leave_detail"),
                leaveStatus = o.str("leave_status"),
                markedAt = o.str("marked_at"),
                markedAtLocal = o.str("marked_at_local")
            )
        }
    }
}

data class RollCall(
    val id: Int,
    val typeName: String,
    val className: String?,
    val rollCallTime: String?,
    val status: String,
    val totalStudents: Int,
    val presentCount: Int,
    val onLeaveCount: Int,
    val canModifyRecords: Boolean,
    val records: List<RollCallRecord>
) {
    val absentCount: Int get() = (totalStudents - presentCount - onLeaveCount).coerceAtLeast(0)
    val statusDisplayName: String
        get() = when (status) {
            "in_progress" -> "点名中"
            "completed" -> "已完成"
            "cancelled" -> "已取消"
            else -> status
        }

    companion object {
        fun fromJson(o: JsonObject) = RollCall(
            id = o.intVal("id"),
            typeName = o.objOrNull("roll_call_type")?.str("name") ?: "课堂点名",
            className = o.objOrNull("class")?.str("name"),
            rollCallTime = o.str("roll_call_time"),
            status = o.str("status").orEmpty(),
            totalStudents = o.intVal("total_students"),
            presentCount = o.intVal("present_count"),
            onLeaveCount = o.intVal("on_leave_count"),
            canModifyRecords = o.boolVal("can_modify_records"),
            records = o.arrOrEmpty("records").mapNotNull { it.asObjectOrNull()?.let(RollCallRecord::fromJson) }
        )
    }
}

data class RollCallAdminItem(
    val id: Int,
    val studentName: String,
    val canModifyRecords: Boolean,
    val authorizedTypeNames: List<String>
) {
    companion object {
        fun fromJson(o: JsonObject) = RollCallAdminItem(
            id = o.intVal("id"),
            studentName = o.objOrNull("student")?.objOrNull("user")?.str("name") ?: "学生 #${o.intVal("student_id")}",
            canModifyRecords = o.boolVal("can_modify_records"),
            authorizedTypeNames = o.arrOrEmpty("authorized_types").mapNotNull { it.asObjectOrNull()?.str("name") }
        )
    }
}

// MARK: - Evening Study, Boarding Suspensions & Students

data class StatusCountItem(
    val name: String,
    val color: String,
    val count: Int
) {
    companion object {
        fun fromJson(o: JsonObject) = StatusCountItem(
            name = o.str("name").orEmpty(),
            color = o.str("color") ?: "gray",
            count = o.intVal("count")
        )
    }
}

data class EveningStudyStatus(
    val id: Int,
    val name: String,
    val color: String,
    val baseStatus: String,
    val isDefault: Boolean,
    val studentRequestable: Boolean,
    val isActive: Boolean
) {
    companion object {
        fun fromJson(o: JsonObject) = EveningStudyStatus(
            id = o.intVal("id"),
            name = o.str("name").orEmpty(),
            color = o.str("color") ?: "gray",
            baseStatus = o.str("base_status") ?: "present",
            isDefault = o.boolVal("is_default"),
            studentRequestable = o.boolVal("student_requestable"),
            isActive = o.boolVal("is_active", true)
        )
    }
}

data class BoardingSuspension(
    val id: Int,
    val studentId: Int,
    val startDate: String,
    val endDate: String,
    val reason: String,
    val destination: String?,
    val revokedAt: String?
) {
    val isRevoked: Boolean get() = !revokedAt.isNullOrBlank()
    val startDateDisplay: String get() = SCDateFormatter.normalizeDateKey(startDate)
    val endDateDisplay: String get() = SCDateFormatter.normalizeDateKey(endDate)

    companion object {
        fun fromJson(o: JsonObject) = BoardingSuspension(
            id = o.intVal("id"),
            studentId = o.intVal("student_id"),
            startDate = o.str("start_date").orEmpty(),
            endDate = o.str("end_date").orEmpty(),
            reason = o.str("reason").orEmpty(),
            destination = o.str("destination"),
            revokedAt = o.str("revoked_at")
        )
    }
}

data class EveningStudySession(
    val id: Int,
    val classId: Int,
    val createdBy: Int?,
    val creatorName: String?,
    val className: String?,
    val periodName: String?,
    val attendanceDate: String,
    val status: String,
    val totalStudents: Int,
    val normalCount: Int,
    val exceptionCount: Int,
    val notes: String?,
    val statusCounts: List<StatusCountItem>
) {
    val isCompleted: Boolean get() = status == "completed"
    val dateDisplay: String get() = SCDateFormatter.normalizeDateKey(attendanceDate)

    companion object {
        fun fromJson(o: JsonObject): EveningStudySession {
            val creator = o.objOrNull("creator")
            return EveningStudySession(
                id = o.intVal("id"),
                classId = o.intVal("class_id"),
                createdBy = o.intOrNull("created_by") ?: creator?.intOrNull("id"),
                creatorName = creator?.str("name"),
                className = o.objOrNull("school_class")?.str("name"),
                periodName = o.str("period_name_snapshot"),
                attendanceDate = o.str("attendance_date").orEmpty(),
                status = o.str("status").orEmpty(),
                totalStudents = o.intVal("total_students"),
                normalCount = o.intVal("normal_count"),
                exceptionCount = o.intVal("exception_count"),
                notes = o.str("notes"),
                statusCounts = o.arrOrEmpty("status_counts").mapNotNull { it.asObjectOrNull()?.let(StatusCountItem::fromJson) }
            )
        }
    }
}

data class EveningStudyDeleteResult(
    val message: String,
    val deletedRecordCount: Int,
    val retainedLeaveCount: Int
)

data class EveningStudyClassItem(
    val id: Int,
    val name: String,
    val departmentName: String?,
    val boardingCount: Int,
    val session: EveningStudySession?
) {
    companion object {
        fun fromJson(o: JsonObject) = EveningStudyClassItem(
            id = o.intVal("id"),
            name = o.str("name").orEmpty(),
            departmentName = o.objOrNull("department")?.str("name"),
            boardingCount = o.intVal("boarding_count"),
            session = o.objOrNull("session")?.let(EveningStudySession::fromJson)
        )
    }
}

data class EveningStudySummary(
    val classCount: Int,
    val startedClassCount: Int,
    val completedClassCount: Int,
    val expectedCount: Int,
    val presentCount: Int,
    val statusCounts: List<StatusCountItem>
) {
    companion object {
        fun fromJson(o: JsonObject): EveningStudySummary {
            val overall = o.objOrNull("overall") ?: o
            return EveningStudySummary(
                classCount = overall.intVal("class_count"),
                startedClassCount = overall.intVal("started_class_count"),
                completedClassCount = overall.intVal("completed_class_count"),
                expectedCount = overall.intVal("expected_count"),
                presentCount = overall.intVal("present_count"),
                statusCounts = overall.arrOrEmpty("status_counts").mapNotNull { it.asObjectOrNull()?.let(StatusCountItem::fromJson) }
            )
        }
    }
}

data class EveningStudyRecordItem(
    val id: Int,
    val studentId: Int,
    val studentName: String,
    val studentNo: String?,
    val eveningStudyStatusId: Int?,
    val destination: String?,
    val note: String?,
    val isSelfApplied: Boolean,
    val approvalStatus: String?,
    val isSuspended: Boolean
) {
    companion object {
        fun fromJson(o: JsonObject): EveningStudyRecordItem {
            val st = o.objOrNull("student")
            return EveningStudyRecordItem(
                id = o.intVal("id"),
                studentId = o.intVal("student_id"),
                studentName = st?.objOrNull("user")?.str("name") ?: "学生 #${o.intVal("student_id")}",
                studentNo = st?.str("student_no"),
                eveningStudyStatusId = o.intOrNull("evening_study_status_id"),
                destination = o.str("destination"),
                note = o.str("note"),
                isSelfApplied = o.boolVal("is_self_applied"),
                approvalStatus = o.str("approval_status"),
                isSuspended = o.objOrNull("boarding_suspension") != null
            )
        }
    }
}

data class EveningStudySessionPayload(
    val session: EveningStudySession,
    val records: List<EveningStudyRecordItem>
) {
    companion object {
        fun fromJson(o: JsonObject) = EveningStudySessionPayload(
            session = EveningStudySession.fromJson(o.objOrNull("session") ?: JsonObject(emptyMap())),
            records = o.arrOrEmpty("records").mapNotNull { it.asObjectOrNull()?.let(EveningStudyRecordItem::fromJson) }
        )
    }
}

data class StudentListItem(
    val id: Int,
    val name: String,
    val studentNo: String?,
    val gender: String?,
    val email: String?,
    val classId: Int?,
    val className: String?,
    val isBoarding: Boolean,
    val isClassAdmin: Boolean,
    val parentContact: String?,
    val parentEmail: String?,
    val hasActiveSuspension: Boolean
) {
    val normalizedGender: String
        get() = when (gender) {
            "female", "other" -> gender
            else -> "male"
        }

    val genderDisplayText: String
        get() = when (normalizedGender) {
            "female" -> "女"
            "other" -> "其他"
            else -> "男"
        }

    companion object {
        fun fromJson(o: JsonObject) = StudentListItem(
            id = o.intVal("id"),
            name = o.str("name").orEmpty(),
            studentNo = o.str("student_no"),
            gender = o.str("gender"),
            email = o.str("email"),
            classId = o.intOrNull("class_id"),
            className = o.str("class_name"),
            isBoarding = o.boolVal("is_boarding"),
            isClassAdmin = o.boolVal("is_class_admin"),
            parentContact = o.str("parent_contact"),
            parentEmail = o.str("parent_email"),
            hasActiveSuspension = o.objOrNull("active_boarding_suspension") != null
        )
    }
}

data class ClassOptionItem(
    val id: Int,
    val name: String
) {
    companion object {
        fun fromJson(o: JsonObject) = ClassOptionItem(
            id = o.intVal("id"),
            name = o.str("name").orEmpty()
        )
    }
}

data class TeacherWechatConfigSummary(
    val id: Int,
    val useSystem: Boolean,
    val isVerified: Boolean,
    val pushEnabled: Boolean
) {
    companion object {
        fun fromJson(o: JsonObject) = TeacherWechatConfigSummary(
            id = o.intVal("id"),
            useSystem = o.boolVal("use_system", true),
            isVerified = o.boolVal("is_verified", false),
            pushEnabled = o.boolVal("push_enabled", true)
        )
    }
}

data class TeacherWechatBindingItem(
    val id: Int,
    val userName: String,
    val userRole: String,
    val nickname: String?,
    val pushEnabled: Boolean
) {
    val roleDisplayText: String
        get() = when (userRole) {
            "teacher" -> "班主任"
            "student" -> "班级考勤员"
            else -> userRole
        }

    companion object {
        fun fromJson(o: JsonObject) = TeacherWechatBindingItem(
            id = o.intVal("id"),
            userName = o.str("user_name") ?: "微信用户",
            userRole = o.str("user_role").orEmpty(),
            nickname = o.str("nickname"),
            pushEnabled = o.boolVal("push_enabled", true)
        )
    }
}

data class TeacherWechatConfigState(
    val useSystemEnabled: Boolean,
    val customConfigEnabled: Boolean,
    val config: TeacherWechatConfigSummary?,
    val bindings: List<TeacherWechatBindingItem>
) {
    val isAvailable: Boolean get() = useSystemEnabled || customConfigEnabled || config != null
    val bindingCount: Int get() = bindings.size

    companion object {
        fun fromJson(o: JsonObject) = TeacherWechatConfigState(
            useSystemEnabled = o.boolVal("use_system_enabled", false),
            customConfigEnabled = o.boolVal("custom_config_enabled", false),
            config = o.objOrNull("config")?.let(TeacherWechatConfigSummary::fromJson),
            bindings = o.arrOrEmpty("bindings").mapNotNull { it.asObjectOrNull()?.let(TeacherWechatBindingItem::fromJson) }
        )
    }
}
