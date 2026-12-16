import Foundation

struct LeaveTypeOption: Decodable, Identifiable, Hashable {
    var id: String { key }
    let key: String
    let label: String
    let isDefault: Bool?
    let fullDay: Bool?

    enum CodingKeys: String, CodingKey {
        case key, label
        case isDefault = "is_default"
        case fullDay = "full_day"
    }

    init(key: String, label: String, isDefault: Bool? = nil, fullDay: Bool? = nil) {
        self.key = key
        self.label = label
        self.isDefault = isDefault
        self.fullDay = fullDay
    }

    init(from decoder: Decoder) throws {
        if let str = try? decoder.singleValueContainer().decode(String.self) {
            self.key = str
            self.label = str
            self.isDefault = nil
            self.fullDay = nil
            return
        }
        let c = try decoder.container(keyedBy: CodingKeys.self)
        let k = (try? c.decode(String.self, forKey: .key)) ?? UUID().uuidString
        self.key = k
        self.label = (try? c.decode(String.self, forKey: .label)) ?? k
        self.isDefault = (try? c.decode(FlexibleBool.self, forKey: .isDefault))?.value
        self.fullDay = (try? c.decode(FlexibleBool.self, forKey: .fullDay))?.value
    }
}

struct LeaveTypeInputConfig: Decodable, Hashable {
    let options: [LeaveTypeOption]?
    let format: String?
    let maxPeriods: FlexibleInt?
    let placeholder: String?

    enum CodingKeys: String, CodingKey {
        case options, format, placeholder
        case maxPeriods = "max_periods"
    }
}

struct LeaveType: Decodable, Identifiable, Hashable {
    let id: Int
    let schoolId: Int?
    let name: String
    let slug: String
    let description: String?
    let inputType: String?
    let inputConfig: PHPObject<LeaveTypeInputConfig>?
    let isActive: FlexibleBool?
    let studentRequestable: FlexibleBool?
    let genderRestriction: String?
    let color: String?
    let displayUnit: String?
    let useConversion: FlexibleBool?
    let countsAsAbsence: FlexibleBool?
    let limitDays: FlexibleInt?
    let limitTimes: FlexibleInt?

    enum CodingKeys: String, CodingKey {
        case id, name, slug, description, color
        case schoolId = "school_id"
        case inputType = "input_type"
        case inputConfig = "input_config"
        case isActive = "is_active"
        case studentRequestable = "student_requestable"
        case genderRestriction = "gender_restriction"
        case displayUnit = "display_unit"
        case useConversion = "use_conversion"
        case countsAsAbsence = "counts_as_absence"
        case limitDays = "limit_days"
        case limitTimes = "limit_times"
    }

    var isActiveFlag: Bool { isActive?.value ?? true }
    var isStudentRequestable: Bool { studentRequestable?.value ?? false }
    var options: [LeaveTypeOption] { inputConfig?.value?.options ?? [] }

    /// 映射为后端 /attendance/bulk 所需的 status（对齐 Web AttendanceUpdateModal）
    var mappedAttendanceStatus: String {
        if ["late", "absent", "early_leave"].contains(slug) {
            return slug
        }
        return "leave"
    }

    /// 考勤类型徽标色值（未配置或配置为中性灰时按类型语义给醒目默认色）
    var resolvedColorKey: String {
        let neutral: Set<String> = ["", "gray", "grey", "slate", "zinc", "neutral", "default"]
        if let c = color?.trimmingCharacters(in: .whitespacesAndNewlines), !neutral.contains(c.lowercased()) {
            return c
        }
        if slug == "absent" || name.contains("旷课") || name.contains("缺勤") { return "red" }
        if slug == "late" || name.contains("迟到") { return "orange" }
        if slug == "early_leave" || name.contains("早退") { return "orange" }
        if name.contains("病假") { return "purple" }
        if name.contains("生理") { return "pink" }
        return "blue"
    }
}

struct TimeSlot: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let timeStart: String?
    let timeEnd: String?
    let periodIds: [Int]?
    let sortOrder: Int?
    let isActive: FlexibleBool?

    enum CodingKeys: String, CodingKey {
        case id, name
        case timeStart = "time_start"
        case timeEnd = "time_end"
        case periodIds = "period_ids"
        case sortOrder = "sort_order"
        case isActive = "is_active"
    }
}

struct ClassPeriod: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let type: String?
    let order: Int?
    let audienceScope: String?
    let scene: String?
    let countsInDayStats: FlexibleBool?
    let isActive: FlexibleBool?

    enum CodingKeys: String, CodingKey {
        case id, name, type, order, scene
        case audienceScope = "audience_scope"
        case countsInDayStats = "counts_in_day_stats"
        case isActive = "is_active"
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        self.id = (try? c.decode(FlexibleInt.self, forKey: .id))?.value ?? 0
        self.name = (try? c.decode(String.self, forKey: .name)) ?? ""
        self.type = try? c.decodeIfPresent(String.self, forKey: .type)
        self.order = (try? c.decodeIfPresent(FlexibleInt.self, forKey: .order))?.value
        self.audienceScope = try? c.decodeIfPresent(String.self, forKey: .audienceScope)
        self.scene = try? c.decodeIfPresent(String.self, forKey: .scene)
        self.countsInDayStats = try? c.decodeIfPresent(FlexibleBool.self, forKey: .countsInDayStats)
        self.isActive = try? c.decodeIfPresent(FlexibleBool.self, forKey: .isActive)
    }

    var isEveningStudy: Bool { scene == "evening_study" }
    var isBoardingOnly: Bool { audienceScope == "boarding" }
    var isActiveFlag: Bool { isActive?.value ?? true }
}

struct Semester: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let startDate: String?
    let totalWeeks: Int?
    let holidays: [String]?
    let isCurrent: FlexibleBool?

    enum CodingKeys: String, CodingKey {
        case id, name, holidays
        case startDate = "start_date"
        case totalWeeks = "total_weeks"
        case isCurrent = "is_current"
    }

    var isCurrentFlag: Bool { isCurrent?.value ?? false }
}

struct CalendarSummaryRecord: Decodable, Identifiable, Hashable {
    let id: Int
    let recordIds: [Int]?
    let studentId: Int?
    let type: String
    let option: String?
    let note: String?
    let studentName: String
    let studentNo: String?
    let time: String?
    let status: String
    let isSelfApplied: FlexibleBool?
    let approvalStatus: String?

    enum CodingKeys: String, CodingKey {
        case id, type, option, note, time, status
        case recordIds = "record_ids"
        case studentId = "student_id"
        case studentName = "student_name"
        case studentNo = "student_no"
        case isSelfApplied = "is_self_applied"
        case approvalStatus = "approval_status"
    }

    var allRecordIds: [Int] {
        if let ids = recordIds, !ids.isEmpty {
            return ids
        }
        return [id]
    }

    var approvalPrefix: String {
        guard isSelfApplied?.value == true else { return "" }
        switch approvalStatus {
        case "pending": return "待审:"
        case "approved": return "批准:"
        case "rejected": return "驳回:"
        default: return ""
        }
    }

    /// 是否为正常出勤/夜自习正常点名记录（不应计入异常汇总，兼容旧版后端返回）
    var isNormalPresentRecord: Bool {
        guard status == "present" else { return false }
        if isSelfApplied?.value == true, let ap = approvalStatus, !ap.isEmpty {
            return false
        }
        let cleanType = type.trimmingCharacters(in: .whitespacesAndNewlines)
        if !cleanType.isEmpty && !["未知", "正常", "出勤"].contains(cleanType) {
            return false
        }
        return true
    }

    var compactDisplay: (option: String, note: String?) {
        PeriodFormatter.compactCalendarOption(option, explicitNote: note)
    }

    var displayNote: String? {
        compactDisplay.note
    }

    var typeWithOption: String {
        let cleanType = type.trimmingCharacters(in: .whitespacesAndNewlines)
        let cleanOpt = compactDisplay.option
        if cleanType.isEmpty || cleanType == "未知" {
            if !cleanOpt.isEmpty {
                return cleanOpt
            }
            switch status {
            case "absent": return "旷课"
            case "late": return "迟到"
            case "early_leave": return "早退"
            case "excused", "leave": return "请假"
            default: return cleanType.isEmpty ? "考勤记录" : cleanType
            }
        }
        if !cleanOpt.isEmpty {
            return "\(cleanType)(\(cleanOpt))"
        }
        return cleanType
    }

    var studentShortLabel: String {
        if let no = studentNo, no.count >= 2 {
            return "\(no.suffix(2)) \(studentName)"
        }
        return studentName
    }

    /// 优先按具体异常类型语义取色（如点名旷课底层 status 为 leave，应醒目标红而非发灰）
    var displayColorKey: String {
        if type.contains("旷课") || type.contains("缺勤") { return "absent" }
        if type.contains("迟到") { return "late" }
        if type.contains("早退") { return "early_leave" }
        if type.contains("病假") { return "purple" }
        if type.contains("生理") { return "pink" }
        return status
    }
}

struct AttendanceDetails: Decodable, Hashable {
    let option: String?
    let optionLabel: String?
    let optionPeriods: FlexibleInt?
    let periodIds: [Int]?
    let periods: [Int]?
    let periodNames: [String]?
    let timeSlotId: FlexibleInt?
    let timeSlotName: String?
    let displayLabel: String?
    let text: String?
    let reason: String?
    let note: String?
    let rollCallType: String?
    let rollCallTime: String?
    let originalStatus: String?
    let isCustom: FlexibleBool?

    enum CodingKeys: String, CodingKey {
        case option, text, reason, note, periods
        case optionLabel = "option_label"
        case optionPeriods = "option_periods"
        case periodIds = "period_ids"
        case periodNames = "period_names"
        case timeSlotId = "time_slot_id"
        case timeSlotName = "time_slot_name"
        case displayLabel = "display_label"
        case rollCallType = "roll_call_type"
        case rollCallTime = "roll_call_time"
        case originalStatus = "original_status"
        case isCustom = "is_custom"
    }
}

struct NamedStatusRef: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let color: String?
    let baseStatus: String?

    enum CodingKeys: String, CodingKey {
        case id, name, color
        case baseStatus = "base_status"
    }
}

struct AttendanceRecord: Decodable, Identifiable, Hashable {
    let id: Int
    let studentId: Int?
    let classId: Int?
    let date: String?
    let periodId: Int?
    let scene: String?
    let periodNameSnapshot: String?
    let status: String
    let leaveTypeId: Int?
    let leaveBatchId: String?
    let details: PHPObject<AttendanceDetails>?
    let images: [String]?
    let isSelfApplied: FlexibleBool?
    let approvalStatus: String?
    let rejectionReason: String?
    let reason: String?
    let sourceType: String?
    let sourceId: Int?
    let note: String?
    let destination: String?
    let leaveType: LeaveType?
    let requestedEveningStatus: NamedStatusRef?
    let eveningStudyStatus: NamedStatusRef?
    let displayLabel: String?
    let detail: String?
    let detailLabel: String?
    let recordTime: String?
    let periodNamesDisplay: String?
    let eveningStudyLabel: String?
    let hasEveningStudy: FlexibleBool?

    enum CodingKeys: String, CodingKey {
        case id, date, scene, status, details, images, reason, note, destination, detail
        case studentId = "student_id"
        case classId = "class_id"
        case periodId = "period_id"
        case periodNameSnapshot = "period_name_snapshot"
        case leaveTypeId = "leave_type_id"
        case leaveBatchId = "leave_batch_id"
        case isSelfApplied = "is_self_applied"
        case approvalStatus = "approval_status"
        case rejectionReason = "rejection_reason"
        case sourceType = "source_type"
        case sourceId = "source_id"
        case leaveType = "leave_type"
        case requestedEveningStatus = "requested_evening_status"
        case eveningStudyStatus = "evening_study_status"
        case displayLabel = "display_label"
        case detailLabel = "detail_label"
        case recordTime = "record_time"
        case periodNamesDisplay = "period_names_display"
        case eveningStudyLabel = "evening_study_label"
        case hasEveningStudy = "has_evening_study"
    }

    var dateKey: String {
        SCDateFormatter.normalizeDateKey(date)
    }

    var titleText: String {
        if let name = leaveType?.name, !name.isEmpty { return name }
        if let es = eveningStudyStatus?.name, !es.isEmpty { return es }
        // 兼容未显式关联请假类型的点名缺勤记录（details.original_status = absent/late/early_leave）
        if sourceType == "roll_call" {
            let orig = details?.value?.originalStatus?.trimmingCharacters(in: .whitespacesAndNewlines)
            switch orig {
            case "late": return "迟到"
            case "early_leave": return "早退"
            case "absent", nil, "": return "旷课"
            default: break
            }
        }
        switch status {
        case "present": return "出勤"
        case "absent": return "缺勤"
        case "late": return "迟到"
        case "early_leave": return "早退"
        case "excused", "leave": return "请假"
        default: return status
        }
    }

    var resolvedDetailText: String {
        for candidate in [
            detailLabel,
            periodNamesDisplay,
            displayLabel,
            detail,
            details?.value?.displayLabel,
            details?.value?.timeSlotName,
            details?.value?.optionLabel,
            periodNameSnapshot
        ] {
            if let s = candidate?.trimmingCharacters(in: .whitespacesAndNewlines), !s.isEmpty {
                return s
            }
        }
        return ""
    }

    var badgeColorKey: String {
        if let c = leaveType?.color?.trimmingCharacters(in: .whitespacesAndNewlines), !c.isEmpty {
            return c
        }
        if leaveType?.slug == "absent" || titleText.contains("旷课") || titleText.contains("缺勤") {
            return "absent"
        }
        if leaveType?.slug == "late" || titleText.contains("迟到") {
            return "late"
        }
        if leaveType?.slug == "early_leave" || titleText.contains("早退") {
            return "early_leave"
        }
        if titleText.contains("病假") { return "purple" }
        if titleText.contains("生理") { return "pink" }
        return eveningStudyStatus?.color ?? status
    }

    /// 是否为纯正常出勤/夜自习正常点名记录（学生日历与全班异常登记仅展示请假与异常记录）
    var isNormalPresentRecord: Bool {
        guard status == "present" else { return false }
        if isSelfApplied?.value == true, let ap = approvalStatus, !ap.isEmpty {
            return false
        }
        if leaveTypeId != nil || leaveType != nil {
            return false
        }
        return true
    }

    var sourceBadgeText: String? {
        if isSelfApplied?.value == true || sourceType == "self_applied" || sourceType == "leave_request" {
            return "自请"
        }
        if sourceType == "roll_call" { return "点名" }
        if sourceType == "manual" || sourceType == "manual_bulk" { return "登记" }
        if sourceType == "teacher_evening_leave" { return "夜自习" }
        return nil
    }

    var displayTimeText: String? {
        if let t = details?.value?.rollCallTime, !t.isEmpty { return t }
        if let t = recordTime, !t.isEmpty { return t }
        return nil
    }

    /// 提取本条记录关联的节次 ID（兼容 period_id / details.period_ids / details.periods / 点名类型名匹配）
    func extractedPeriodIds(classPeriods: [ClassPeriod]) -> [Int] {
        var ids = Set<Int>()
        if let pIds = details?.value?.periodIds, !pIds.isEmpty {
            ids.formUnion(pIds)
        }
        if let pIds = details?.value?.periods, !pIds.isEmpty {
            ids.formUnion(pIds)
        }
        if let pid = periodId {
            ids.insert(pid)
        }
        if ids.isEmpty, let rcType = details?.value?.rollCallType?.trimmingCharacters(in: .whitespacesAndNewlines), !rcType.isEmpty {
            if let matched = classPeriods.first(where: { $0.name == rcType || rcType.contains($0.name) }) {
                ids.insert(matched.id)
            }
        }
        return ids.sorted()
    }

    /// 生成精简课节/时段文案（如 "早操" / "第1-2节" / "上午" / "全天"），用于全班登记与当日标记卡片
    func concisePeriodLabel(classPeriods: [ClassPeriod], timeSlots: [TimeSlot]) -> String {
        if let rcType = details?.value?.rollCallType?.trimmingCharacters(in: .whitespacesAndNewlines), !rcType.isEmpty {
            return rcType
        }
        let ids = extractedPeriodIds(classPeriods: classPeriods)
        if !ids.isEmpty {
            let formatted = PeriodFormatter.formatPeriodNames(periodIds: ids, periods: classPeriods, timeSlots: timeSlots)
            if !formatted.isEmpty { return formatted }
        }
        if let pNames = details?.value?.periodNames, !pNames.isEmpty {
            return PeriodFormatter.mergePeriodNames(pNames)
        }
        for candidate in [
            details?.value?.timeSlotName,
            details?.value?.optionLabel,
            details?.value?.displayLabel,
            displayLabel,
            periodNameSnapshot
        ] {
            if let raw = candidate?.trimmingCharacters(in: .whitespacesAndNewlines), !raw.isEmpty {
                // 去掉类似 "旷课(早操)" 中重复的类型前缀
                if raw.hasPrefix(titleText + "(") && raw.hasSuffix(")") {
                    let inner = String(raw.dropFirst(titleText.count + 1).dropLast())
                    if !inner.isEmpty { return inner }
                }
                return raw
            }
        }
        if let opt = details?.value?.option {
            switch opt {
            case "morning_half": return "上午"
            case "afternoon_half": return "下午"
            case "full_day", "all_day": return "全天"
            case "morning_exercise": return "早操"
            case "evening_exercise": return "晚操"
            default: break
            }
        }
        return "全天"
    }
}

/// 合并同一学生当日同类型的多条节次记录，用于「全班登记」清晰展示「类型 · 节次」
struct DayAttendanceBadgeGroup: Identifiable, Hashable {
    let id: String
    let title: String
    let periodSummary: String
    let colorKey: String

    var badgeText: String {
        periodSummary.isEmpty ? title : "\(title) · \(periodSummary)"
    }

    static func build(
        from records: [AttendanceRecord],
        classPeriods: [ClassPeriod],
        timeSlots: [TimeSlot]
    ) -> [DayAttendanceBadgeGroup] {
        let valid = records.filter { !$0.isNormalPresentRecord }
        guard !valid.isEmpty else { return [] }

        var order: [String] = []
        var grouped: [String: [AttendanceRecord]] = [:]
        for rec in valid {
            let key = "\(rec.titleText)|\(rec.leaveTypeId ?? -1)|\(rec.leaveBatchId ?? "")|\(rec.sourceType ?? "")"
            if grouped[key] == nil { order.append(key) }
            grouped[key, default: []].append(rec)
        }

        return order.compactMap { key in
            guard let items = grouped[key], let first = items.first else { return nil }
            let allIds = Array(Set(items.flatMap { $0.extractedPeriodIds(classPeriods: classPeriods) })).sorted()
            let periodText: String
            if !allIds.isEmpty {
                let formatted = PeriodFormatter.formatPeriodNames(periodIds: allIds, periods: classPeriods, timeSlots: timeSlots)
                periodText = formatted.isEmpty ? first.concisePeriodLabel(classPeriods: classPeriods, timeSlots: timeSlots) : formatted
            } else {
                var labels: [String] = []
                for item in items {
                    let lbl = item.concisePeriodLabel(classPeriods: classPeriods, timeSlots: timeSlots)
                    if !lbl.isEmpty && !labels.contains(lbl) { labels.append(lbl) }
                }
                periodText = labels.joined(separator: "、")
            }
            return DayAttendanceBadgeGroup(
                id: key,
                title: first.titleText,
                periodSummary: periodText,
                colorKey: first.badgeColorKey
            )
        }
    }
}

/// 将同一天同批次/同类型的多条节次考勤合并为 1 条逻辑记录（用于单生维护弹窗「当日已有标记」与「近期历史异常」）
struct DayRecordGroup: Identifiable, Hashable {
    let id: String
    let dateKey: String
    let primary: AttendanceRecord
    let records: [AttendanceRecord]
    let periodIds: [Int]
    let periodDetailText: String
    let remark: String?

    var recordIdSet: Set<Int> { Set(records.map(\.id)) }
    var isEveningStudy: Bool { records.contains { ($0.scene ?? "regular") == "evening_study" } }

    func contains(recordId: Int?) -> Bool {
        guard let recordId else { return false }
        return records.contains { $0.id == recordId }
    }

    static func build(
        from records: [AttendanceRecord],
        classPeriods: [ClassPeriod],
        timeSlots: [TimeSlot],
        groupByDate: Bool = false
    ) -> [DayRecordGroup] {
        let valid = records.filter { !$0.isNormalPresentRecord }
        guard !valid.isEmpty else { return [] }

        var order: [String] = []
        var grouped: [String: [AttendanceRecord]] = [:]

        for rec in valid {
            let datePrefix = groupByDate ? "\(rec.dateKey)|" : ""
            let sceneKey = rec.scene ?? "regular"
            let remarkKey = (rec.details?.value?.text ?? rec.reason ?? rec.note)?
                .trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
            let key: String
            if let batch = rec.leaveBatchId, !batch.isEmpty {
                key = "\(datePrefix)batch|\(batch)|\(sceneKey)|\(rec.leaveTypeId ?? -1)|\(rec.status)|\(rec.approvalStatus ?? "")"
            } else if rec.sourceType == "roll_call", let sid = rec.sourceId {
                key = "\(datePrefix)rc|\(sid)|\(rec.leaveTypeId ?? -1)|\(rec.status)"
            } else if rec.periodId != nil && sceneKey != "evening_study" {
                key = "\(datePrefix)multi|\(sceneKey)|\(rec.leaveTypeId ?? -1)|\(rec.status)|\(rec.approvalStatus ?? "")|\(rec.sourceType ?? "")|\(remarkKey)"
            } else {
                key = "\(datePrefix)single|\(rec.id)"
            }

            if grouped[key] == nil { order.append(key) }
            grouped[key, default: []].append(rec)
        }

        return order.compactMap { key in
            guard let items = grouped[key], let first = items.first else { return nil }
            let allIds = Array(Set(items.flatMap { $0.extractedPeriodIds(classPeriods: classPeriods) })).sorted()
            let preferredSlotName = items.compactMap { item -> String? in
                if item.details?.value?.isCustom?.value == true { return nil }
                let name = item.details?.value?.timeSlotName?.trimmingCharacters(in: .whitespacesAndNewlines)
                return (name?.isEmpty == false) ? name : nil
            }.first

            let detailLabel: String
            if !allIds.isEmpty {
                let formatted = PeriodFormatter.formatDetailedPeriodSummary(
                    periodIds: allIds,
                    periods: classPeriods,
                    timeSlots: timeSlots,
                    preferredSlotName: preferredSlotName
                )
                detailLabel = formatted.isEmpty ? first.concisePeriodLabel(classPeriods: classPeriods, timeSlots: timeSlots) : formatted
            } else {
                var labels: [String] = []
                for item in items {
                    let lbl = item.concisePeriodLabel(classPeriods: classPeriods, timeSlots: timeSlots)
                    if !lbl.isEmpty && !labels.contains(lbl) { labels.append(lbl) }
                }
                detailLabel = labels.joined(separator: "/")
            }

            let remark = items.compactMap { item -> String? in
                let text = (item.details?.value?.text ?? item.reason ?? item.note)?
                    .trimmingCharacters(in: .whitespacesAndNewlines)
                return (text?.isEmpty == false) ? text : nil
            }.first

            return DayRecordGroup(
                id: key,
                dateKey: first.dateKey,
                primary: first,
                records: items,
                periodIds: allIds,
                periodDetailText: detailLabel,
                remark: remark
            )
        }
    }
}

struct StudentCalendarResponse: Decodable {
    let attendance: [AttendanceRecord]
}

struct StudentStatsLeaveConfig: Decodable {
    let displayUnit: String?
    let useConversion: FlexibleBool?
    let rawCount: FlexibleInt?

    enum CodingKeys: String, CodingKey {
        case displayUnit = "display_unit"
        case useConversion = "use_conversion"
        case rawCount = "raw_count"
    }
}

struct StudentStatsResponse: Decodable {
    let present: Int
    let workingDays: Int
    let absentLessonsAsDay: Int
    let isRestDay: Bool
    let pendingRequests: Int?
    let leaveCounts: [String: Int]
    let leaveConfigs: [String: StudentStatsLeaveConfig]

    private struct DynamicKey: CodingKey {
        var stringValue: String
        var intValue: Int?
        init?(stringValue: String) { self.stringValue = stringValue }
        init?(intValue: Int) { self.intValue = intValue; self.stringValue = "\(intValue)" }
    }

    init(from decoder: Decoder) throws {
        let container = try decoder.container(keyedBy: DynamicKey.self)
        let reserved: Set<String> = [
            "present", "working_days", "absent_lessons_as_day",
            "is_rest_day", "pending_requests", "_leave_types_config"
        ]

        func decodeInt(_ key: String) -> Int {
            guard let k = DynamicKey(stringValue: key) else { return 0 }
            return (try? container.decode(FlexibleInt.self, forKey: k).value) ?? 0
        }

        self.present = decodeInt("present")
        self.workingDays = decodeInt("working_days")
        self.absentLessonsAsDay = decodeInt("absent_lessons_as_day")
        self.isRestDay = DynamicKey(stringValue: "is_rest_day")
            .flatMap { try? container.decode(FlexibleBool.self, forKey: $0).value } ?? false
        self.pendingRequests = DynamicKey(stringValue: "pending_requests")
            .flatMap { try? container.decodeIfPresent(FlexibleInt.self, forKey: $0)?.value }
        self.leaveConfigs = DynamicKey(stringValue: "_leave_types_config")
            .flatMap { try? container.decode(PHPMap<StudentStatsLeaveConfig>.self, forKey: $0).dictionary } ?? [:]

        var counts: [String: Int] = [:]
        for key in container.allKeys where !reserved.contains(key.stringValue) {
            if let val = try? container.decode(FlexibleInt.self, forKey: key) {
                counts[key.stringValue] = val.value
            }
        }
        self.leaveCounts = counts
    }
}

struct StudentDetailItem: Decodable, Identifiable {
    let id: Int
    let date: String?
    let time: String?
    let typeName: String?
    let detailLabel: String?
    let note: String?
    let approvalStatus: String?
    let isSelfApplied: FlexibleBool?

    enum CodingKeys: String, CodingKey {
        case id, date, time, note
        case typeName = "type_name"
        case detailLabel = "detail_label"
        case approvalStatus = "approval_status"
        case isSelfApplied = "is_self_applied"
    }
}

struct StudentDetailsResponse: Decodable {
    let status: String?
    let message: String?
    let records: [StudentDetailItem]
}

struct TeacherStatsDetails: Decodable {
    let stats: PHPMap<FlexibleInt>?
    let leaves: PHPMap<FlexibleString>?
}

struct TeacherPeriodStats: Decodable {
    let totalPeriods: FlexibleInt?
    let presentPeriods: FlexibleInt?
    let latePeriods: FlexibleInt?
    let absentPeriods: FlexibleInt?
    let excusedPeriods: FlexibleInt?
    let earlyLeavePeriods: FlexibleInt?
    let fullDayRecords: FlexibleInt?
    let attendanceRate: FlexibleDouble?

    enum CodingKeys: String, CodingKey {
        case totalPeriods = "total_periods"
        case presentPeriods = "present_periods"
        case latePeriods = "late_periods"
        case absentPeriods = "absent_periods"
        case excusedPeriods = "excused_periods"
        case earlyLeavePeriods = "early_leave_periods"
        case fullDayRecords = "full_day_records"
        case attendanceRate = "attendance_rate"
    }
}

struct TeacherStatsResponse: Decodable {
    let totalStudents: FlexibleInt?
    let schoolTotalStudents: FlexibleInt?
    let departmentTotalStudents: FlexibleInt?
    let classTotalStudents: FlexibleInt?
    let presentCount: FlexibleInt?
    let presentStudentsCount: FlexibleDouble?
    let attendanceRate: FlexibleDouble?
    let pendingRequests: FlexibleInt?
    let scope: String?
    let details: TeacherStatsDetails?
    let periodStats: TeacherPeriodStats?

    enum CodingKeys: String, CodingKey {
        case scope, details
        case totalStudents = "total_students"
        case schoolTotalStudents = "school_total_students"
        case departmentTotalStudents = "department_total_students"
        case classTotalStudents = "class_total_students"
        case presentCount = "present_count"
        case presentStudentsCount = "present_students_count"
        case attendanceRate = "attendance_rate"
        case pendingRequests = "pending_requests"
        case periodStats = "period_stats"
    }
}

struct AttendanceOverviewSummary: Decodable, Hashable {
    let hasRecords: FlexibleBool?
    let type: String?
    let defaultStatus: String?
    let periodCount: FlexibleInt?
    let statuses: [String]?

    enum CodingKeys: String, CodingKey {
        case type, statuses
        case hasRecords = "has_records"
        case defaultStatus = "default_status"
        case periodCount = "period_count"
    }
}

struct AttendanceOverviewStudent: Decodable, Identifiable, Hashable {
    let id: Int
    let userId: Int?
    let classId: Int?
    let studentNo: String?
    let gender: String?
    let isClassAdmin: FlexibleBool?
    let isBoarding: FlexibleBool?
    let user: User?
    let attendance: [AttendanceRecord]?
    let attendanceSummary: AttendanceOverviewSummary?

    enum CodingKeys: String, CodingKey {
        case id, gender, user, attendance
        case userId = "user_id"
        case classId = "class_id"
        case studentNo = "student_no"
        case isClassAdmin = "is_class_admin"
        case isBoarding = "is_boarding"
        case attendanceSummary = "attendance_summary"
    }

    var displayName: String { user?.name ?? "学生 #\(id)" }
}

struct AttendanceOverviewClass: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let departmentId: Int?
    let enrollmentYear: FlexibleString?
    let isGraduated: FlexibleBool?
    let students: [AttendanceOverviewStudent]?

    enum CodingKeys: String, CodingKey {
        case id, name, students
        case departmentId = "department_id"
        case enrollmentYear = "enrollment_year"
        case isGraduated = "is_graduated"
    }
}

struct AttendanceOverviewDepartment: Decodable, Identifiable, Hashable {
    var id: String { rawId.value }
    let rawId: FlexibleString
    let name: String
    let classes: [AttendanceOverviewClass]?

    enum CodingKeys: String, CodingKey {
        case rawId = "id"
        case name, classes
    }
}

struct PresentDetailRecordItem: Decodable, Identifiable, Hashable {
    var id: String { "\(date ?? "")|\(label)|\(note ?? "")" }
    let date: String?
    let typeName: String?
    let periodText: String?
    let label: String
    let color: String?
    let status: String?
    let approvalStatus: String?
    let note: String?
    let countsAsAbsence: FlexibleBool?

    enum CodingKeys: String, CodingKey {
        case date, label, color, status, note
        case typeName = "type_name"
        case periodText = "period_text"
        case approvalStatus = "approval_status"
        case countsAsAbsence = "counts_as_absence"
    }

    init(
        date: String? = nil,
        typeName: String? = nil,
        periodText: String? = nil,
        label: String,
        color: String? = nil,
        status: String? = nil,
        approvalStatus: String? = nil,
        note: String? = nil,
        countsAsAbsence: FlexibleBool? = nil
    ) {
        self.date = date
        self.typeName = typeName
        self.periodText = periodText
        self.label = label
        self.color = color
        self.status = status
        self.approvalStatus = approvalStatus
        self.note = note
        self.countsAsAbsence = countsAsAbsence
    }

    var normalizedTypeName: String {
        if let t = typeName?.trimmingCharacters(in: .whitespacesAndNewlines), !t.isEmpty {
            return t
        }
        var raw = label.trimmingCharacters(in: .whitespacesAndNewlines)
        if raw.hasPrefix("待审·") { raw = String(raw.dropFirst(3)) }
        if let idx = raw.firstIndex(where: { $0 == "（" || $0 == "(" }) {
            let prefix = String(raw[..<idx]).trimmingCharacters(in: .whitespacesAndNewlines)
            if !prefix.isEmpty { return prefix }
        }
        return raw.isEmpty ? "考勤记录" : raw
    }

    var resolvedColorKey: String {
        let neutral: Set<String> = ["", "gray", "grey", "slate", "zinc", "neutral", "default"]
        if let c = color?.trimmingCharacters(in: .whitespacesAndNewlines), !neutral.contains(c.lowercased()) {
            return c
        }
        if approvalStatus == "pending" { return "orange" }
        let name = normalizedTypeName
        if status == "absent" || name.contains("旷课") || name.contains("缺勤") { return "red" }
        if status == "late" || name.contains("迟到") { return "orange" }
        if status == "early_leave" || name.contains("早退") { return "orange" }
        if name.contains("病假") { return "purple" }
        if name.contains("生理") { return "pink" }
        return "blue"
    }

    func displayText(scope: String) -> String {
        if scope == "today" { return label }
        let cleanDate = SCDateFormatter.normalizeDateKey(date)
        guard cleanDate.count >= 10 else { return label }
        let md = String(cleanDate.dropFirst(5))
        return "\(md) \(label)"
    }
}

struct PresentDetailStudent: Decodable, Identifiable {
    let id: Int
    let studentNo: String?
    let name: String
    let className: String?
    let departmentName: String?
    let presentDays: FlexibleInt?
    let absentDays: FlexibleInt?
    let totalDays: FlexibleInt?
    let attendanceRate: FlexibleDouble?
    let isPresent: FlexibleBool?
    let hasRecords: FlexibleBool?
    let hasNonAbsentRecords: FlexibleBool?
    let recordCount: FlexibleInt?
    let detailSummary: String?
    let recordItems: [PresentDetailRecordItem]?

    enum CodingKeys: String, CodingKey {
        case id, name
        case studentNo = "student_no"
        case className = "class_name"
        case departmentName = "department_name"
        case presentDays = "present_days"
        case absentDays = "absent_days"
        case totalDays = "total_days"
        case attendanceRate = "attendance_rate"
        case isPresent = "is_present"
        case hasRecords = "has_records"
        case hasNonAbsentRecords = "has_non_absent_records"
        case recordCount = "record_count"
        case detailSummary = "detail_summary"
        case recordItems = "record_items"
    }

    init(
        id: Int,
        studentNo: String?,
        name: String,
        className: String?,
        departmentName: String?,
        presentDays: FlexibleInt?,
        absentDays: FlexibleInt? = nil,
        totalDays: FlexibleInt?,
        attendanceRate: FlexibleDouble?,
        isPresent: FlexibleBool?,
        hasRecords: FlexibleBool?,
        hasNonAbsentRecords: FlexibleBool? = nil,
        recordCount: FlexibleInt? = nil,
        detailSummary: String? = nil,
        recordItems: [PresentDetailRecordItem]? = nil
    ) {
        self.id = id
        self.studentNo = studentNo
        self.name = name
        self.className = className
        self.departmentName = departmentName
        self.presentDays = presentDays
        self.absentDays = absentDays
        self.totalDays = totalDays
        self.attendanceRate = attendanceRate
        self.isPresent = isPresent
        self.hasRecords = hasRecords
        self.hasNonAbsentRecords = hasNonAbsentRecords
        self.recordCount = recordCount
        self.detailSummary = detailSummary
        self.recordItems = recordItems
    }

    func withDetail(
        isPresent: Bool? = nil,
        hasRecords: Bool? = nil,
        detailSummary: String?,
        recordItems: [PresentDetailRecordItem]?
    ) -> PresentDetailStudent {
        let resolvedPresent = isPresent ?? (self.isPresent?.value ?? ((attendanceRate?.value ?? 100) >= 100))
        let resolvedHasRecords = hasRecords ?? ((self.hasRecords?.value == true) || !(recordItems ?? []).isEmpty || !(detailSummary ?? "").isEmpty)
        return PresentDetailStudent(
            id: id,
            studentNo: studentNo,
            name: name,
            className: className,
            departmentName: departmentName,
            presentDays: presentDays,
            absentDays: absentDays,
            totalDays: totalDays,
            attendanceRate: attendanceRate,
            isPresent: FlexibleBool(resolvedPresent),
            hasRecords: FlexibleBool(resolvedHasRecords),
            hasNonAbsentRecords: FlexibleBool(resolvedPresent && resolvedHasRecords),
            recordCount: FlexibleInt(recordItems?.count ?? self.recordCount?.value ?? 0),
            detailSummary: detailSummary,
            recordItems: recordItems
        )
    }
}

struct PresentDetailsResponse: Decodable {
    let students: [PresentDetailStudent]
    let totalDays: FlexibleInt?
    let absentThreshold: FlexibleInt?

    enum CodingKeys: String, CodingKey {
        case students
        case totalDays = "total_days"
        case absentThreshold = "absent_threshold"
    }
}

/// 班主任与班级考勤员共享的出勤明细本地聚合器（用于在老后端未返回 record_items 或返回 403 时，基于今日 overview 精确构建缺勤/有记录详细内容）
enum PresentDetailLocalBuilder {
    static func buildRecordItems(
        from records: [AttendanceRecord],
        dateKey: String,
        classPeriods: [ClassPeriod],
        timeSlots: [TimeSlot],
        leaveTypes: [LeaveType]
    ) -> [PresentDetailRecordItem] {
        let regularPeriods = classPeriods.filter { $0.isActiveFlag && !$0.isEveningStudy }
        let usablePeriods = regularPeriods.isEmpty ? classPeriods : regularPeriods
        let leaveTypeById = Dictionary(uniqueKeysWithValues: leaveTypes.map { ($0.id, $0) })

        let dailyValid = records.filter { rec in
            (rec.scene ?? "regular") != "evening_study"
                && !rec.isNormalPresentRecord
                && rec.status != "present"
                && rec.approvalStatus != "rejected"
        }
        guard !dailyValid.isEmpty else { return [] }

        let groups = DayRecordGroup.build(
            from: dailyValid,
            classPeriods: usablePeriods,
            timeSlots: timeSlots,
            groupByDate: false
        )

        return groups.map { group in
            let primary = group.primary
            let matchedType = primary.leaveType ?? primary.leaveTypeId.flatMap { leaveTypeById[$0] }
            let rawTypeName = matchedType?.name.trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
            let typeName: String = {
                if !rawTypeName.isEmpty { return rawTypeName }
                switch primary.status {
                case "absent": return "旷课"
                case "late": return "迟到"
                case "early_leave": return "早退"
                case "leave", "excused": return "请假"
                default: return primary.titleText
                }
            }()

            let periodText: String = {
                // 按 4 级优先级忠实还原真实课节名：usablePeriods -> 记录自带 periodNameSnapshot / details.periodNames -> 后端 displayLabel -> 兜底 option / periodIds
                var snapshotById: [Int: String] = [:]
                var snapshotNames: [String] = []
                var detailNames: [String] = []
                for r in group.records {
                    if let snap = r.periodNameSnapshot?.trimmingCharacters(in: .whitespacesAndNewlines), !snap.isEmpty {
                        if let pid = r.periodId { snapshotById[pid] = snap }
                        if !snapshotNames.contains(snap) { snapshotNames.append(snap) }
                    }
                    if let pNames = r.details?.value?.periodNames {
                        for n in pNames {
                            let clean = n.trimmingCharacters(in: .whitespacesAndNewlines)
                            if !clean.isEmpty && !detailNames.contains(clean) { detailNames.append(clean) }
                        }
                    }
                }

                // 1. 从 classPeriods 按自然顺序精确映射
                if !group.periodIds.isEmpty {
                    let idSet = Set(group.periodIds)
                    let matchedFromConfig = usablePeriods.filter { idSet.contains($0.id) }.map(\.name).filter { !$0.isEmpty }
                    if !matchedFromConfig.isEmpty {
                        let merged = PeriodFormatter.mergePeriodNames(matchedFromConfig, separator: "/")
                        if !merged.isEmpty { return merged }
                    }
                }

                // 2. 从记录快照或 details.period_names 还原真实课节名
                if !group.periodIds.isEmpty {
                    let fromSnap = group.periodIds.compactMap { snapshotById[$0] }
                    if !fromSnap.isEmpty {
                        let merged = PeriodFormatter.mergePeriodNames(fromSnap, separator: "/")
                        if !merged.isEmpty { return merged }
                    }
                }
                if !detailNames.isEmpty {
                    let merged = PeriodFormatter.mergePeriodNames(detailNames, separator: "/")
                    if !merged.isEmpty { return merged }
                }
                if !snapshotNames.isEmpty {
                    let merged = PeriodFormatter.mergePeriodNames(snapshotNames, separator: "/")
                    if !merged.isEmpty { return merged }
                }

                // 3. 从后端 overview 已生成的 displayLabel / periodNamesDisplay / optionLabel 忠实提取并转为 "/" 格式
                let labelCandidates: [String?] = [
                    primary.displayLabel,
                    primary.periodNamesDisplay,
                    primary.detailLabel,
                    primary.details?.value?.displayLabel,
                    primary.details?.value?.optionLabel,
                    primary.details?.value?.timeSlotName,
                    primary.details?.value?.rollCallType,
                    group.periodDetailText
                ]
                for candidate in labelCandidates {
                    let cleaned = Self.normalizePeriodSlashText(candidate, typeName: typeName)
                    if !cleaned.isEmpty { return cleaned }
                }

                // 4. 兜底 option 或 periodIds
                if let opt = primary.details?.value?.option {
                    switch opt {
                    case "full_day", "all_day": return "全天"
                    case "morning_half", "am": return "上午"
                    case "afternoon_half", "pm": return "下午"
                    case "morning_exercise": return "早操"
                    case "evening_exercise": return "晚操"
                    default: break
                    }
                }
                if !group.periodIds.isEmpty {
                    let merged = PeriodFormatter.mergePeriodNames(group.periodIds.map { "第\($0)节" }, separator: "/")
                    if !merged.isEmpty { return merged }
                }
                return "全天"
            }()

            let isPending = (primary.isSelfApplied?.value == true) && primary.approvalStatus == "pending"
            let label = "\(isPending ? "待审·" : "")\(typeName)（\(periodText)）"

            let colorKey: String = {
                if let c = matchedType?.resolvedColorKey, !c.isEmpty { return c }
                let neutral: Set<String> = ["", "gray", "grey", "slate", "zinc", "neutral", "default"]
                if !neutral.contains(primary.badgeColorKey.lowercased()) {
                    return primary.badgeColorKey
                }
                if primary.status == "absent" || typeName.contains("旷课") || typeName.contains("缺勤") { return "red" }
                if primary.status == "late" || typeName.contains("迟到") || primary.status == "early_leave" || typeName.contains("早退") { return "orange" }
                if typeName.contains("病假") { return "purple" }
                if typeName.contains("生理") { return "pink" }
                return "blue"
            }()

            let countsAsAbsence = ["absent", "leave", "excused"].contains(primary.status)
                && (matchedType?.countsAsAbsence?.value ?? true)

            let cleanNote: String? = {
                guard let r = group.remark?.trimmingCharacters(in: .whitespacesAndNewlines),
                      !r.isEmpty, r != periodText, r != typeName else { return nil }
                return r
            }()

            return PresentDetailRecordItem(
                date: dateKey,
                typeName: typeName,
                periodText: periodText,
                label: label,
                color: colorKey,
                status: primary.status,
                approvalStatus: primary.approvalStatus,
                note: cleanNote,
                countsAsAbsence: FlexibleBool(countsAsAbsence)
            )
        }
    }

    /// 规整后端/快照课节文案：剥离重复假类前缀与冗余 "(9节)"/"（9节）" 后缀，并将顿号统一为 "/"（如「早读/早操/第1-6节/晚操」）
    static func normalizePeriodSlashText(_ raw: String?, typeName: String) -> String {
        var text = raw?.trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
        guard !text.isEmpty else { return "" }

        // 去掉如 "病假(早读/早操)" 外层重复的类型前缀
        for (open, close) in [("(", ")"), ("（", "）")] {
            let prefix = "\(typeName)\(open)"
            if text.hasPrefix(prefix) && text.hasSuffix(close) {
                text = String(text.dropFirst(prefix.count).dropLast(close.count))
                    .trimmingCharacters(in: .whitespacesAndNewlines)
            }
        }
        // 去掉尾部 " · 备注"
        if let dotRange = text.range(of: " · ") {
            let left = String(text[..<dotRange.lowerBound]).trimmingCharacters(in: .whitespacesAndNewlines)
            if !left.isEmpty { text = left }
        }
        // 去掉冗余的 "(9节)" 或 "（9节）"
        if let regex = try? NSRegularExpression(pattern: "\\s*[\\(（]\\d+节[\\)）]$") {
            let range = NSRange(text.startIndex..., in: text)
            text = regex.stringByReplacingMatches(in: text, range: range, withTemplate: "")
                .trimmingCharacters(in: .whitespacesAndNewlines)
        }
        // 压缩并统一用 "/" 分隔
        let compacted = PeriodFormatter.compactCalendarOption(text).option
        if !compacted.isEmpty {
            var cleaned = compacted
            if let regex = try? NSRegularExpression(pattern: "\\s*[\\(（]\\d+节[\\)）]$") {
                let range = NSRange(cleaned.startIndex..., in: cleaned)
                cleaned = regex.stringByReplacingMatches(in: cleaned, range: range, withTemplate: "")
                    .trimmingCharacters(in: .whitespacesAndNewlines)
            }
            return cleaned.replacingOccurrences(of: "、", with: "/")
        }
        return text.replacingOccurrences(of: "、", with: "/")
    }

    static func evaluateIsAbsentToday(
        records: [AttendanceRecord],
        leaveTypes: [LeaveType],
        absentThreshold: Int = 6
    ) -> Bool {
        let leaveTypeById = Dictionary(uniqueKeysWithValues: leaveTypes.map { ($0.id, $0) })
        let fullDayOptions: Set<String> = ["full_day", "all_day", "morning_half", "afternoon_half"]

        var countablePeriodCount = 0
        for rec in records {
            guard (rec.scene ?? "regular") != "evening_study",
                  rec.approvalStatus != "rejected",
                  ["absent", "leave", "excused"].contains(rec.status) else {
                continue
            }
            let matchedType = rec.leaveType ?? rec.leaveTypeId.flatMap { leaveTypeById[$0] }
            if matchedType?.countsAsAbsence?.value == false {
                continue
            }

            if rec.periodId != nil {
                countablePeriodCount += 1
            } else {
                let pIds = rec.details?.value?.periodIds ?? []
                let opt = rec.details?.value?.option ?? ""
                let isFullDay = fullDayOptions.contains(opt)
                if !pIds.isEmpty && !isFullDay {
                    countablePeriodCount += pIds.count
                } else {
                    return true
                }
            }
        }
        return countablePeriodCount >= max(1, absentThreshold)
    }

    /// 当老后端 /attendance/details 返回的学生未携带 record_items / detail_summary 时，用今日 overview 补全详细内容
    static func enrichTodayStudents(
        _ students: [PresentDetailStudent],
        withOverview departments: [AttendanceOverviewDepartment],
        dateKey: String,
        classPeriods: [ClassPeriod],
        timeSlots: [TimeSlot],
        leaveTypes: [LeaveType]
    ) -> [PresentDetailStudent] {
        var recordsByStudentId: [Int: [AttendanceRecord]] = [:]
        for dept in departments {
            for cls in dept.classes ?? [] {
                for st in cls.students ?? [] {
                    recordsByStudentId[st.id] = st.attendance ?? []
                }
            }
        }

        return students.map { s in
            if let existing = s.recordItems, !existing.isEmpty {
                return s
            }
            if let summary = s.detailSummary?.trimmingCharacters(in: .whitespacesAndNewlines), !summary.isEmpty {
                return s
            }
            guard let rawRecs = recordsByStudentId[s.id], !rawRecs.isEmpty else {
                return s
            }
            let items = buildRecordItems(
                from: rawRecs,
                dateKey: dateKey,
                classPeriods: classPeriods,
                timeSlots: timeSlots,
                leaveTypes: leaveTypes
            )
            guard !items.isEmpty else { return s }
            let summary = items.map(\.label).joined(separator: " · ")
            return s.withDetail(
                hasRecords: true,
                detailSummary: summary,
                recordItems: items
            )
        }
    }

    /// 当班级考勤员访问老后端 /attendance/details 返回 403 时，完全基于今日 overview 构建本班今日出勤明细
    static func buildTodayStudentsFromOverview(
        _ departments: [AttendanceOverviewDepartment],
        dateKey: String,
        classPeriods: [ClassPeriod],
        timeSlots: [TimeSlot],
        leaveTypes: [LeaveType],
        absentThreshold: Int = 6
    ) -> [PresentDetailStudent] {
        var result: [PresentDetailStudent] = []
        for dept in departments {
            for cls in dept.classes ?? [] {
                for st in cls.students ?? [] {
                    let rawRecs = st.attendance ?? []
                    let items = buildRecordItems(
                        from: rawRecs,
                        dateKey: dateKey,
                        classPeriods: classPeriods,
                        timeSlots: timeSlots,
                        leaveTypes: leaveTypes
                    )
                    let isAbsent = evaluateIsAbsentToday(
                        records: rawRecs,
                        leaveTypes: leaveTypes,
                        absentThreshold: absentThreshold
                    )
                    let isPresent = !isAbsent
                    let hasRecords = !items.isEmpty
                    let summary = items.map(\.label).joined(separator: " · ")

                    result.append(PresentDetailStudent(
                        id: st.id,
                        studentNo: st.studentNo,
                        name: st.displayName,
                        className: cls.name,
                        departmentName: dept.name,
                        presentDays: FlexibleInt(isPresent ? 1 : 0),
                        absentDays: FlexibleInt(isAbsent ? 1 : 0),
                        totalDays: FlexibleInt(1),
                        attendanceRate: FlexibleDouble(isPresent ? 100.0 : 0.0),
                        isPresent: FlexibleBool(isPresent),
                        hasRecords: FlexibleBool(hasRecords),
                        hasNonAbsentRecords: FlexibleBool(isPresent && hasRecords),
                        recordCount: FlexibleInt(items.count),
                        detailSummary: summary,
                        recordItems: items
                    ))
                }
            }
        }
        return result.sorted { ($0.studentNo ?? "") < ($1.studentNo ?? "") }
    }
}

struct NonPresentDetailStudent: Decodable, Identifiable {
    let id: Int
    let studentNo: String?
    let name: String
    let department: String?
    let className: String?
    let detail: String?
    let records: [AttendanceRecord]?

    enum CodingKeys: String, CodingKey {
        case id, name, department, detail, records
        case studentNo = "student_no"
        case className = "class"
    }
}

struct ExportClassOption: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let department: String?
}

struct ExportLeaveTypeOption: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
    let slug: String?
}

struct ExportRollCallTypeOption: Decodable, Identifiable, Hashable {
    let id: Int
    let name: String
}

struct ExportOptionsResponse: Decodable {
    let classes: [ExportClassOption]?
    let leaveTypes: [ExportLeaveTypeOption]?
    let rollCallTypes: [ExportRollCallTypeOption]?
    let semesters: [Semester]?

    enum CodingKeys: String, CodingKey {
        case classes, semesters
        case leaveTypes = "leave_types"
        case rollCallTypes = "roll_call_types"
    }
}
