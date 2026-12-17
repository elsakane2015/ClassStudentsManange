import Foundation

struct RollCallClassRef: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let departmentId: Int?

    enum CodingKeys: String, CodingKey {
        case id, name
        case departmentId = "department_id"
    }
}

struct RollCallType: Decodable, Identifiable, Hashable {
    let id: Int
    let classId: Int?
    let name: String
    let description: String?
    let absentStatus: String?
    private let periodIdsRaw: [FlexibleInt]?
    let leaveTypeId: Int?
    let isActive: FlexibleBool?
    let sortOrder: Int?
    let schoolClass: RollCallClassRef?
    let leaveType: LeaveType?

    enum CodingKeys: String, CodingKey {
        case id, name, description
        case classId = "class_id"
        case absentStatus = "absent_status"
        case periodIdsRaw = "period_ids"
        case leaveTypeId = "leave_type_id"
        case isActive = "is_active"
        case sortOrder = "sort_order"
        case schoolClass = "class"
        case leaveType = "leave_type"
    }

    var isActiveFlag: Bool { isActive?.value ?? true }
    var periodIds: [Int] { (periodIdsRaw ?? []).map(\.value) }

    var absentStatusDisplayName: String {
        switch absentStatus {
        case "late": return "迟到"
        case "leave": return "请假"
        default: return "旷课"
        }
    }

    func periodSummary(using periods: [ClassPeriod]) -> String? {
        let ids = periodIds
        guard !ids.isEmpty else { return nil }
        let map = Dictionary(uniqueKeysWithValues: periods.map { ($0.id, $0.name) })
        let names = ids.compactMap { map[$0] ?? "第\($0)节" }
        return names.isEmpty ? nil : names.joined(separator: "、")
    }
}

enum RollCallPeriodNamingHelper {
    /// 判断是否为固定特殊活动节次（如早读、早操、晚操等），正课「第X节」返回 false
    static func isFixedActivityPeriod(_ period: ClassPeriod) -> Bool {
        if (period.type ?? "").trimmingCharacters(in: .whitespacesAndNewlines).lowercased() == "special" {
            return true
        }
        let s = period.name.trimmingCharacters(in: .whitespacesAndNewlines)
        if s.hasPrefix("第"), s.hasSuffix("节"), Int(s.dropFirst().dropLast()) != nil {
            return false
        }
        let fixedKeywords = ["早读", "早操", "晚操", "晨读", "升旗", "集会", "跑操", "眼保健操"]
        return fixedKeywords.contains { s.contains($0) }
    }

    static func normalizeActivityName(_ raw: String) -> String {
        var s = raw.trimmingCharacters(in: .whitespacesAndNewlines)
        if s.hasSuffix("点名") {
            s = String(s.dropLast(2))
        }
        return s.trimmingCharacters(in: .whitespacesAndNewlines)
    }

    /// 方案 B：返回某班级已被已有启用点名类型占用的固定活动节次 ID 集合（正课节次永远不禁用）
    static func occupiedFixedPeriodIds(
        in types: [RollCallType],
        classId: Int,
        excludingTypeId: Int? = nil,
        periods: [ClassPeriod]
    ) -> Set<Int> {
        guard classId > 0 else { return [] }
        let classTypes = types.filter { t in
            t.isActiveFlag && t.classId == classId && (excludingTypeId == nil || t.id != excludingTypeId)
        }
        guard !classTypes.isEmpty else { return [] }

        var result = Set<Int>()
        for period in periods where isFixedActivityPeriod(period) {
            let pNorm = normalizeActivityName(period.name)
            let isOccupied = classTypes.contains { t in
                if t.periodIds.contains(period.id) {
                    return true
                }
                if t.periodIds.isEmpty {
                    let tNorm = normalizeActivityName(t.name)
                    if !pNorm.isEmpty && (tNorm == pNorm || tNorm.contains(pNorm)) {
                        return true
                    }
                }
                return false
            }
            if isOccupied {
                result.insert(period.id)
            }
        }
        return result
    }

    /// 查找同班级是否已有完全相同节次集合的启用点名类型（用于长期类型管理时的柔和提示）
    static func matchingExistingType(
        for selectedIds: Set<Int>,
        in types: [RollCallType],
        classId: Int,
        excludingTypeId: Int? = nil
    ) -> RollCallType? {
        guard !selectedIds.isEmpty, classId > 0 else { return nil }
        return types.first { t in
            t.isActiveFlag
                && t.classId == classId
                && (excludingTypeId == nil || t.id != excludingTypeId)
                && !t.periodIds.isEmpty
                && Set(t.periodIds) == selectedIds
        }
    }

    /// 根据多选的节次智能生成建议的点名活动名称（例如：第1节 -> 第1节点名；第1节+第2节 -> 第1-2节点名）
    static func suggestedName(for selectedIds: Set<Int>, in periods: [ClassPeriod]) -> String {
        let ordered = periods.filter { selectedIds.contains($0.id) }
        guard !ordered.isEmpty else { return "" }

        if ordered.count == 1 {
            let n = ordered[0].name.trimmingCharacters(in: .whitespacesAndNewlines)
            return n.hasSuffix("点名") ? n : "\(n)点名"
        }

        // 检查是否全为「第X节」格式
        let nums: [Int] = ordered.compactMap { p in
            let s = p.name.trimmingCharacters(in: .whitespacesAndNewlines)
            guard s.hasPrefix("第"), s.hasSuffix("节") else { return nil }
            let mid = s.dropFirst().dropLast()
            return Int(mid)
        }
        if nums.count == ordered.count {
            let sortedNums = nums.sorted()
            let isContiguous = zip(sortedNums, sortedNums.dropFirst()).allSatisfy { $1 == $0 + 1 }
            if isContiguous, let first = sortedNums.first, let last = sortedNums.last {
                return "第\(first)-\(last)节点名"
            }
            return "第\(sortedNums.map(String.init).joined(separator: "、"))节点名"
        }

        return ordered.map(\.name).joined(separator: "、") + "点名"
    }
}

struct RollCallStudentRef: Decodable, Identifiable, Hashable {
    let id: Int
    let studentNo: String?
    let gender: String?
    let user: User?

    enum CodingKeys: String, CodingKey {
        case id, gender, user
        case studentNo = "student_no"
    }

    var name: String { user?.name ?? "学生 #\(id)" }

    /// 两位数短学号（取尾号两位，一位数字补前导 0）
    var shortStudentNo: String? {
        let trimmed = (studentNo ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        guard !trimmed.isEmpty else { return nil }
        if trimmed.count >= 2 {
            return String(trimmed.suffix(2))
        }
        return trimmed.allSatisfy(\.isNumber) ? "0\(trimmed)" : trimmed
    }
}

struct RollCallRecord: Decodable, Identifiable, Hashable {
    let id: Int
    let rollCallId: Int?
    let studentId: Int
    var status: String // pending, present, absent, on_leave
    var leaveTypeId: Int?
    var leaveDetail: String?
    var leaveStatus: String?
    var markedAt: String?
    var markedAtLocal: String?
    let student: RollCallStudentRef?
    var leaveType: LeaveType?

    enum CodingKeys: String, CodingKey {
        case id, status, student
        case rollCallId = "roll_call_id"
        case studentId = "student_id"
        case leaveTypeId = "leave_type_id"
        case leaveDetail = "leave_detail"
        case leaveStatus = "leave_status"
        case markedAt = "marked_at"
        case markedAtLocal = "marked_at_local"
        case leaveType = "leave_type"
    }

    /// 是否为迟到记录
    var isLate: Bool {
        status == "on_leave" && (leaveStatus == "late" || leaveType?.slug == "late")
    }

    /// 是否为早退记录
    var isEarlyLeave: Bool {
        status == "on_leave" && (leaveStatus == "early_leave" || leaveType?.slug == "early_leave")
    }

    /// 是否为迟到或早退记录（区别于正式请假，允许班主任/班级管理员/发起点名员继续修改）
    var isLateOrEarlyLeave: Bool {
        isLate || isEarlyLeave
    }

    /// 是否为学生已提交、尚未审批的请假申请
    var isPendingApprovalLeave: Bool {
        if isLateOrEarlyLeave { return false }
        if leaveStatus == "pending_leave" { return true }
        if let detail = leaveDetail, detail.contains("待审批") { return true }
        return false
    }

    /// 卡片状态主标题（如「迟到」「早退」「病假」「特殊」「请假」）
    var leaveTitleText: String {
        if let name = leaveType?.name, !name.isEmpty { return name }
        if isLate { return "迟到" }
        if isEarlyLeave { return "早退" }
        return "请假"
    }

    /// 完整的请假去向/事由备注文本
    var leaveDetailDisplayText: String {
        let trimmed = (leaveDetail ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        return trimmed.isEmpty ? leaveTitleText : trimmed
    }

    /// 审批状态说明
    var leaveStatusSummaryText: String {
        if isLate { return "迟到记录（可在点名页再次调整状态）" }
        if isEarlyLeave { return "早退记录（可在点名页再次调整状态）" }
        return isPendingApprovalLeave ? "待审批请假（学生已申请，等待班主任审批）" : "已生效请假 / 考勤标记"
    }
}

struct RollCall: Decodable, Identifiable, Hashable {
    let id: Int
    let classId: Int?
    let rollCallTypeId: Int?
    let rollCallTime: String?
    let status: String // in_progress, completed, cancelled
    private let totalStudentsRaw: FlexibleInt?
    private let presentCountRaw: FlexibleInt?
    private let onLeaveCountRaw: FlexibleInt?
    let notes: String?
    let completedAt: String?
    let canModifyRecords: FlexibleBool?
    let rollCallType: RollCallType?
    let schoolClass: RollCallClassRef?
    let creator: User?
    let records: [RollCallRecord]?

    enum CodingKeys: String, CodingKey {
        case id, status, notes, creator, records
        case classId = "class_id"
        case rollCallTypeId = "roll_call_type_id"
        case rollCallTime = "roll_call_time"
        case totalStudentsRaw = "total_students"
        case presentCountRaw = "present_count"
        case onLeaveCountRaw = "on_leave_count"
        case completedAt = "completed_at"
        case canModifyRecords = "can_modify_records"
        case rollCallType = "roll_call_type"
        case schoolClass = "class"
    }

    var totalStudents: Int { totalStudentsRaw?.value ?? (records?.count ?? 0) }
    var presentCount: Int { presentCountRaw?.value ?? 0 }
    var onLeaveCount: Int { onLeaveCountRaw?.value ?? 0 }

    var absentCount: Int {
        max(0, totalStudents - presentCount - onLeaveCount)
    }

    var statusDisplayName: String {
        switch status {
        case "in_progress": return "点名中"
        case "completed": return "已完成"
        case "cancelled": return "已取消"
        default: return status
        }
    }
}

struct RollCallStatsItem: Decodable, Identifiable {
    var id: Int { typeId }
    let typeId: Int
    let typeName: String
    let count: Int
    let absentTotal: FlexibleInt

    enum CodingKeys: String, CodingKey {
        case count
        case typeId = "type_id"
        case typeName = "type_name"
        case absentTotal = "absent_total"
    }
}

struct RollCallAdminItem: Decodable, Identifiable, Hashable {
    let id: Int
    let classId: Int
    let studentId: Int
    let rollCallTypeIds: [Int]?
    let isActive: FlexibleBool?
    let canModifyRecords: FlexibleBool?
    let student: RollCallStudentRef?
    let authorizedTypes: [RollCallType]?

    enum CodingKeys: String, CodingKey {
        case id, student
        case classId = "class_id"
        case studentId = "student_id"
        case rollCallTypeIds = "roll_call_type_ids"
        case isActive = "is_active"
        case canModifyRecords = "can_modify_records"
        case authorizedTypes = "authorized_types"
    }
}
